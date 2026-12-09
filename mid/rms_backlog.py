#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
rms_backlog.py — 多环境 RMS 积压数据拉取 & 导出工具（纯 Python3 标准库，零第三方依赖）

功能：
  1. 读取 rms_envs.conf.json（网关实例 domain/ak/sk + 各环境 name/dsid，可任意增删改）
  2. 逐环境调用 RMS OpenAPI QueryRmsMetrics（阿里云 POP V1 签名，HMAC-SHA1）
  3. 取每个序列最新时间点的值作为「当前积压量」，输出 环境/topic/group/积压量
  4. 导出结果（默认过滤积压为 0 的行；文件名固定、不带时间戳，重复运行自动覆盖旧文件）：
       - Excel(.xlsx)：纯标准库手写 OOXML，Excel/WPS 直接打开
       - TXT(.txt)    ：对齐的纯文本表格（行/列清晰）
       - HTML(.html)  ：关键字【模糊搜索】+ 环境/Topic/Group 三下拉【级联联动】筛选，单文件可发人

用法示例：
  # 拉取配置中全部环境 + 导出三种格式（默认文件名固定 index，不带时间戳，重复运行自动覆盖旧文件）
  python3 rms_backlog.py --config rms_envs.conf.json --export all

  # 只拉某实例 / 某环境（子串匹配，可重复传）
  python3 rms_backlog.py -c rms_envs.conf.json --instance 理财 --env t02a

  # 只拉不导出（结果存 sofamq_lag.json，覆盖上一次的）
  python3 rms_backlog.py -c rms_envs.conf.json

  # 只把已有的 backlog JSON 重新导出（不重新拉取）
  python3 rms_backlog.py --from-json sofamq_lag.json --fmt html

  # 自定义文件名（同样不带时间戳）/ 保留零值 / 干跑检查参数
  python3 rms_backlog.py --export html --name 11月12日积压
  python3 rms_backlog.py --export excel --zero keep
  python3 rms_backlog.py --dry-run

对应接口（见《RMS 对外 OpenAPI 接入指南》）：
  Action=QueryRmsMetrics  Version=2019-08-15  GET
  业务参数: Start/End(毫秒) Plugin DsId ContentType WorkspaceName Where.N.Key/Value Fields.N
  返回: Result(JSON 字符串).data[] 每条序列取最新时间点的值
"""
import argparse
import base64
import glob
import hashlib
import hmac
import json
import os
import re
import sys
import threading
import time
import uuid
import zipfile
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import datetime
from html import escape as hesc
from urllib.error import HTTPError, URLError
from urllib.parse import quote
from urllib.request import Request, urlopen

TOPIC_ALIASES = {"topic", "topics", "主题", "主题名"}
GROUP_ALIASES = {"group", "groups", "group_id", "consumer_group", "消费组", "组名"}

HEADER_CN = [("env", "环境"), ("topic", "Topic"), ("group", "Group"), ("backlog", "积压量")]
KEYS = ["env", "topic", "group"]


# ================================================================ 配置
def load_config(path: str):
    with open(path, "r", encoding="utf-8") as f:
        cfg = json.load(f)
    if isinstance(cfg, list):  # 允许直接写纯数组
        cfg = {"default": {}, "instances": cfg}
    d = cfg.setdefault("default", {})
    d.setdefault("sys_version", "2019-08-15")
    d.setdefault("action", "QueryRmsMetrics")
    d.setdefault("plugin", "MM")
    d.setdefault("content_type", "INDEXABLE_MULTI_KEY_STAT")
    d.setdefault("query_range_minutes", 10)
    d.setdefault("workspace_name", "")
    instances = [i for i in cfg.get("instances", []) if i.get("domain")]
    if not instances:
        raise SystemExit("配置中没有有效的 instances（每项需有 domain/ak/sk/envs）")
    for i in instances:
        i.setdefault("id", i["domain"])
        i.setdefault("scheme", "http")
        if not i.get("envs"):
            raise SystemExit(f"实例 {i['id']} 没有配置 envs")
    return cfg


# ================================================================ POP V1 签名
def _pe(s: str) -> str:
    """RFC3986 百分号编码"""
    return quote(str(s), safe="~").replace("+", "%20").replace("*", "%2A").replace("%7E", "~")


def pop_sign(method: str, params: dict, secret: str) -> str:
    """阿里云 POP(RPC) V1 签名：HMAC-SHA1 + Base64"""
    canon = "&".join(f"{_pe(k)}={_pe(v)}" for k, v in sorted(params.items()))
    string_to_sign = f"{method}&%2F&{_pe(canon)}"
    digest = hmac.new((secret + "&").encode("utf-8"),
                      string_to_sign.encode("utf-8"), hashlib.sha1).digest()
    return base64.b64encode(digest).decode()


def call_api(instance: dict, action: str, biz: dict, cfg: dict, timeout: float) -> str:
    """组装 POP 公共参数 + 签名，发起 GET 请求，返回响应体文本"""
    d = cfg.get("default", {})
    params = {
        "Format": "JSON",
        "Version": d.get("sys_version", "2019-08-15"),
        "AccessKeyId": instance["ak"],
        "SignatureMethod": "HMAC-SHA1",
        "Timestamp": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "SignatureVersion": "1.0",
        "SignatureNonce": str(uuid.uuid4()),
        "Action": action,
    }
    params.update(biz)
    params["Signature"] = pop_sign("GET", params, instance["sk"])
    query = "&".join(f"{_pe(k)}={_pe(v)}" for k, v in sorted(params.items()))
    url = f"{instance['scheme']}://{instance['domain']}/?{query}"
    req = Request(url, headers={"User-Agent": "rms-backlog/1.0"})
    try:
        with urlopen(req, timeout=timeout) as r:
            return r.read().decode("utf-8", errors="replace")
    except HTTPError as e:
        raise RuntimeError(f"HTTP {e.code}: {e.read().decode('utf-8', errors='replace')[:400]}")
    except URLError as e:
        raise RuntimeError(f"连接失败 {instance['scheme']}://{instance['domain']}: {e.reason}")


def extract_inner(body: str) -> dict:
    """网关可能返回 JSON 或 XML 封装，统一抽出内层业务 JSON（含 success/data）"""
    body = body.strip()
    if not body:
        raise RuntimeError("空响应")
    if body.startswith("{"):
        data = json.loads(body)
        if isinstance(data, dict) and (data.get("Code") or data.get("code")) and "data" not in data:
            raise RuntimeError(f"网关返回错误: {json.dumps(data, ensure_ascii=False)[:400]}")
        return data
    m = re.search(r"<Result>(.*?)</Result>", body, re.S)
    if m:
        return json.loads(m.group(1))
    code = re.search(r"<Code>(.*?)</Code>", body, re.S)
    msg = re.search(r"<Message>(.*?)</Message>", body, re.S)
    raise RuntimeError(f"查询失败 code={code.group(1) if code else '?'} "
                       f"msg={msg.group(1) if msg else body[:200]}")


# ================================================================ Workspace 自动检索
_WS_CACHE_LOCK = threading.Lock()
_WS_LIST_LOCK = threading.Lock()
_WS_LIST_MEM = {}
_LOG_LOCK = threading.Lock()


def _log(msg: str, err: bool = False) -> None:
    with _LOG_LOCK:
        print(msg, file=(sys.stderr if err else sys.stdout))


_WS_CACHE_DIR = None


def ws_cache_path() -> str:
    base_dir = _WS_CACHE_DIR or os.path.dirname(os.path.abspath(__file__))
    return os.path.join(base_dir, "rms_ws_cache.json")


def _ws_cache_load_unlocked() -> dict:
    try:
        with open(ws_cache_path(), encoding="utf-8") as f:
            return json.load(f)
    except Exception:
        return {}


def _ws_cache_load() -> dict:
    with _WS_CACHE_LOCK:
        return _ws_cache_load_unlocked()


def _ws_cache_set(ck: str, name: str) -> None:
    with _WS_CACHE_LOCK:
        c = _ws_cache_load_unlocked()
        c[ck] = name
        path = ws_cache_path()
        tmp = f"{path}.tmp.{os.getpid()}.{threading.get_ident()}"
        try:
            with open(tmp, "w", encoding="utf-8") as f:
                json.dump(c, f, ensure_ascii=False, indent=1)
            os.replace(tmp, path)
        except Exception as e:
            _log(f"[warn] workspace 缓存写入失败: {e}", err=True)
        finally:
            if os.path.exists(tmp):
                try:
                    os.remove(tmp)
                except OSError:
                    pass


def list_workspaces(instance: dict, cfg: dict, timeout: float) -> list:
    """调 DescribeWorkspaces 获取工作空间名列表（XML 响应），同实例内存复用"""
    mk = (instance["domain"], instance["ak"])
    with _WS_LIST_LOCK:
        if mk in _WS_LIST_MEM:
            return _WS_LIST_MEM[mk]
    body = call_api(instance, "DescribeWorkspaces", {}, cfg, timeout)
    names = re.findall(r"<Name>(.*?)</Name>", body)
    with _WS_LIST_LOCK:
        _WS_LIST_MEM[mk] = names
    return names


def resolve_workspace(instance: dict, env: dict, cfg: dict, timeout: float) -> str:
    """确定 WorkspaceName：配置指定 > 缓存 > 自动检索（首个 success 命中的空间）"""
    d = cfg.get("default", {})
    ws = (env.get("workspace_name") or instance.get("workspace_name")
          or d.get("workspace_name") or "")
    if ws:
        return ws
    ck = f"{instance['domain']}|{instance['ak']}|{env['dsid']}"
    cache = _ws_cache_load()
    if ck in cache:
        _log(f"  [ws] 命中缓存: {cache[ck]}", err=True)
        return cache[ck]
    _log(f"  [ws] 自动检索工作空间...", err=True)
    try:
        names = list_workspaces(instance, cfg, timeout)
    except Exception as e:
        _log(f"  [ws] DescribeWorkspaces 失败: {e}", err=True)
        return ""
    end_ms = int(time.time() * 1000)
    start_ms = end_ms - 10 * 60 * 1000
    last = ""
    for name in names:
        biz = {"Start": str(start_ms), "End": str(end_ms),
               "Plugin": env.get("plugin", d.get("plugin", "MM")),
               "DsId": str(env["dsid"]), "WorkspaceName": name}
        ct = env.get("content_type", d.get("content_type"))
        if ct:
            biz["ContentType"] = ct
        ok = False
        for _ in range(3):  # 容忍 CHANNEL_API_NOT_EXIST 等瞬时错误
            try:
                inner = extract_inner(call_api(instance, "QueryRmsMetrics", biz, cfg, timeout))
                if inner.get("success") is not False and inner.get("data") is not None:
                    ok = True
                    break
                last = str(inner.get("message", ""))[:80]
            except Exception as e:
                last = str(e)[:120]
                if "CHANNEL_API_NOT_EXIST" in last:
                    time.sleep(0.3)
                    continue
                break
        if ok:
            _ws_cache_set(ck, name)
            _log(f"  [ws] 自动检索命中: {name}", err=True)
            return name
    _log(f"[warn] 自动检索失败: {len(names)} 个工作空间均未命中 (last={last})；"
         f"可在配置的 env 项中显式填 workspace_name", err=True)
    return ""


# ================================================================ 业务参数与解析
def build_biz_params(cfg: dict, instance: dict, env: dict, override_range, timeout: float,
                     dry_run: bool = False) -> dict:
    d = cfg.get("default", {})
    minutes = override_range if override_range is not None else \
        (env.get("query_range_minutes") or d.get("query_range_minutes", 10))
    end_ms = int(time.time() * 1000)
    start_ms = end_ms - int(minutes) * 60 * 1000
    p = {
        "Start": str(start_ms),
        "End": str(end_ms),
        "Plugin": env.get("plugin", d.get("plugin", "MM")),
        "DsId": str(env["dsid"]),
    }
    ct = env.get("content_type", d.get("content_type"))
    if ct:
        p["ContentType"] = ct
    if dry_run:
        ws = (env.get("workspace_name") or instance.get("workspace_name")
              or d.get("workspace_name") or "")
        p["WorkspaceName"] = ws or "(运行时自动检索)"
    else:
        ws = resolve_workspace(instance, env, cfg, timeout)
        if not ws:
            raise RuntimeError("未找到可用 WorkspaceName（配置未指定且自动检索未命中）")
        p["WorkspaceName"] = ws
    for i, w in enumerate(env.get("where", []) or [], 1):
        p[f"Where.{i}.Key"] = str(w["key"])
        p[f"Where.{i}.Value"] = str(w["value"])
    for i, f in enumerate(env.get("fields") or d.get("fields") or [], 1):
        p[f"Fields.{i}"] = str(f)
    return p


def latest_value(entry: dict):
    """序列取最新时间点的值：dataMapByTime 优先，其次 datasByTime；dict 值优先 count，其次数值求和"""
    d = entry.get("dataMapByTime") or entry.get("datasByTime") or {}
    if not d:
        return None, None
    try:
        ts = max(d, key=lambda k: int(k))
    except (TypeError, ValueError):
        return None, None
    v = d[ts]
    if isinstance(v, dict):
        c = v.get("count")
        if isinstance(c, (int, float)) and not isinstance(c, bool):
            return ts, c
        nums = [x for x in v.values() if isinstance(x, (int, float)) and not isinstance(x, bool)]
        return ts, (sum(nums) if nums else None)
    if isinstance(v, bool):
        return ts, None
    if isinstance(v, (int, float)):
        return ts, v
    if isinstance(v, list):
        nums = [x for x in v if isinstance(x, (int, float)) and not isinstance(x, bool)]
        return ts, (sum(nums) if nums else None)
    return ts, None


def parse_rows(result_body: dict, env_name: str) -> list:
    """把 QueryRmsMetrics 的 Result(JSON) 展平成 环境/topic/group/积压量 行"""
    inner = result_body.get("Result", result_body)
    if isinstance(inner, str):
        inner = json.loads(inner)
    if not isinstance(inner, dict):
        raise RuntimeError(f"Result 结构异常: {str(inner)[:300]}")
    if inner.get("success") is False:
        raise RuntimeError(f"查询失败: {inner.get('message')}")

    series_list = []
    for item in inner.get("data", []) or []:
        if isinstance(item, list):          # MM: data 为 [[series...]]
            series_list.extend(s for s in item if isinstance(s, dict))
        elif isinstance(item, dict):        # SM 等: data 为 [series...]
            series_list.append(item)

    rows = []
    for entry in series_list:
        ts, val = latest_value(entry)
        tags = entry.get("tags") or {}
        dims = entry.get("dims") or []
        row = {"env": env_name, "topic": "", "group": "",
               "backlog": int(val) if val is not None else 0}
        extra = {}
        for k, v in tags.items():
            kl = str(k).strip().lower()
            if kl in TOPIC_ALIASES:
                row["topic"] = str(v)
            elif kl in GROUP_ALIASES:
                row["group"] = str(v)
            else:
                extra[str(k)] = str(v)
        if isinstance(dims, list):
            if not row["group"] and len(dims) >= 1:
                row["group"] = str(dims[0])
            if not row["topic"] and len(dims) >= 2:
                row["topic"] = str(dims[1])
        row.update(extra)
        if val is None:
            print(f"  [warn] {env_name} 序列 tags={tags} 最新时间点 {ts} 值无法解析，积压量记 0",
                  file=sys.stderr)
        rows.append(row)
    return rows


def _fetch_one_env(cfg: dict, inst: dict, env: dict, args):
    """拉取单个环境数据，返回 (rows, error_tuple_or_None)"""
    name = env.get("name", f"dsid-{env.get('dsid')}")
    try:
        biz = build_biz_params(cfg, inst, env, args.range, args.timeout, False)
    except RuntimeError as e:
        _log(f"[ERR] {name}: {e}", err=True)
        return [], (name, str(e))
    try:
        inner, last_err = None, ""
        for attempt in range(4):
            try:
                inner = extract_inner(call_api(inst, cfg["default"].get("action", "QueryRmsMetrics"),
                                               biz, cfg, args.timeout))
                break
            except Exception as e:
                last_err = str(e)
                transient = ("CHANNEL_API_NOT_EXIST" in last_err
                             or "Api does not exist" in last_err
                             or isinstance(e, (URLError, ConnectionError, TimeoutError))
                             or re.match(r"HTTP \d", last_err) is not None
                             or last_err.startswith("连接失败"))
                if transient and attempt < 3:
                    time.sleep(0.5 * (attempt + 1))
                    continue
                raise
        rows = parse_rows(inner, name)
        _log(f"[ok] {name}: {len(rows)} 条序列, 积压合计 {sum(r['backlog'] for r in rows)}")
        return rows, None
    except Exception as e:
        _log(f"[ERR] {name}: {e}", err=True)
        return [], (name, str(e))


def fetch_all(cfg: dict, args):
    """按配置并行拉取各环境，返回 (rows, errors, n_env)；按原配置顺序汇总结果，单环境失败不影响整体"""
    tasks = []
    for inst in cfg.get("instances", []):
        if args.instance and not any(s.lower() in str(inst.get("id", "")).lower() for s in args.instance):
            continue
        for env in inst.get("envs", []):
            if args.env and not any(s.lower() in env.get("name", "").lower() for s in args.env):
                continue
            tasks.append((inst, env))

    n_env = len(tasks)
    if args.dry_run:
        for inst, env in tasks:
            name = env.get("name", f"dsid-{env.get('dsid')}")
            biz = build_biz_params(cfg, inst, env, args.range, args.timeout, True)
            print(f"== {name} ==  dsid={env['dsid']}  workspace={biz['WorkspaceName']}")
            print(f"   {inst['scheme']}://{inst['domain']}  AK={inst['ak']}")
            print(f"   {json.dumps(biz, ensure_ascii=False, indent=2)}")
        return [], [], n_env

    if n_env == 0:
        return [], [], 0

    max_workers = max(1, min(n_env, getattr(args, "workers", 8) or 8))
    results = [None] * n_env
    if max_workers == 1:
        for idx, (inst, env) in enumerate(tasks):
            results[idx] = _fetch_one_env(cfg, inst, env, args)
    else:
        with ThreadPoolExecutor(max_workers=max_workers) as pool:
            fut_map = {
                pool.submit(_fetch_one_env, cfg, inst, env, args): idx
                for idx, (inst, env) in enumerate(tasks)
            }
            for fut in as_completed(fut_map):
                idx = fut_map[fut]
                results[idx] = fut.result()

    all_rows, errors = [], []
    for rows, err in results:
        if rows:
            all_rows.extend(rows)
        if err:
            errors.append(err)
    return all_rows, errors, n_env


# ================================================================ 通用工具
def collect_columns(rows: list) -> list:
    """列顺序：env, topic, group, backlog + 其余附加列（按首次出现顺序）"""
    cols = ["env", "topic", "group", "backlog"]
    for r in rows:
        for k in r:
            if k not in cols:
                cols.append(k)
    return cols


def disp_width(s: str) -> int:
    """显示宽度：CJK 全角按 2 计（TXT 表格对齐用）"""
    w = 0
    for ch in str(s):
        o = ord(ch)
        w += 2 if (0x1100 <= o <= 0x115F or 0x2E80 <= o <= 0xA4CF or
                   0xAC00 <= o <= 0xD7A3 or 0xF900 <= o <= 0xFAFF or
                   0xFE30 <= o <= 0xFE4F or 0xFF00 <= o <= 0xFF60 or
                   0xFFE0 <= o <= 0xFFE6) else 1
    return w


def _pad(s: str, width: int) -> str:
    s = str(s)
    return s + " " * max(0, width - disp_width(s))


def fmt_num(v) -> str:
    """积压量展示：整数去掉 .0"""
    try:
        f = float(v)
    except (TypeError, ValueError):
        return str(v)
    return str(int(f)) if f == int(f) else str(f)


def now_str() -> str:
    return datetime.now().strftime("%Y-%m-%d %H:%M:%S")


# ================================================================ 旧产物清理
_STAMP_RE = re.compile(r"_\d{8}_\d{6}(\.[A-Za-z0-9]+)?$")


def cleanup_old_outputs(dirpath: str, base_name: str,
                        export_exts=("xlsx", "txt", "html")) -> None:
    """清理上一次运行的产物，目录里只保留本次生成的文件：
    - <name>.xlsx/.txt/.html：同名三种格式先删除（即使本次只导出其中一部分），随后重新写入
      （export_exts 传 () 可跳过，例如只写 JSON 时不动导出文件）
    - <name>_YYYYMMDD_HHMMSS.*：旧版本带时间戳的文件名
    - backlog_YYYYMMDD_HHMMSS.*：旧版本默认 JSON 残留
    """
    removed = []

    def rm(f: str) -> None:
        try:
            os.remove(f)
            removed.append(f)
        except OSError:
            pass

    for ext in export_exts:
        rm(os.path.join(dirpath, base_name + "." + ext))
    for f in glob.glob(os.path.join(dirpath, base_name + "_*")):
        if _STAMP_RE.search(f):
            rm(f)
    for f in glob.glob(os.path.join(dirpath, "backlog_*")):
        if _STAMP_RE.search(os.path.basename(f)):
            rm(f)
    for f in removed:
        print(f"[clean] 已删除上次运行产物: {f}")


# ================================================================ 导出 Excel（纯标准库手写 OOXML）
def _xml_escape(s: str) -> str:
    return (str(s).replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
            .replace('"', "&quot;"))


def _col_letter(idx0: int) -> str:
    s = ""
    n = idx0 + 1
    while n:
        n, r = divmod(n - 1, 26)
        s = chr(65 + r) + s
    return s


CONTENT_TYPES = (
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    '<Default Extension="xml" ContentType="application/xml"/>'
    '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
    "</Types>"
)
RELS = (
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    "</Relationships>"
)
WORKBOOK = (
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
    'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    '<sheets><sheet name="积压数据" sheetId="1" r:id="rId1"/></sheets></workbook>'
)
WORKBOOK_RELS = (
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
    "</Relationships>"
)
STYLES = (
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
    '<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
    '<fills count="2"><fill><patternFill patternType="none"/></fill>'
    '<fill><patternFill patternType="gray125"/></fill></fills>'
    '<borders count="1"><border/></borders>'
    '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
    '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
    '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
    "</styleSheet>"
)


def export_xlsx(rows: list, path: str, title: str, dropped: int) -> None:
    cols = collect_columns(rows)
    headers = [dict(HEADER_CN).get(c, c) for c in cols]

    # 列宽（按前两屏内容的显示宽度估算，12~50 之间）
    widths = []
    for i, c in enumerate(cols):
        w = disp_width(headers[i])
        for r in rows[:300]:
            w = max(w, disp_width(fmt_num(r[c]) if c == "backlog" else str(r.get(c, ""))))
        widths.append(min(max(w + 2, 10), 50))

    sheet = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
             '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">']
    sheet.append("<cols>" + "".join(
        f'<col min="{i + 1}" max="{i + 1}" width="{w:.1f}" customWidth="1"/>'
        for i, w in enumerate(widths)) + "</cols>")
    sheet.append("<sheetData>")

    def text_row(rnum: int, cells, bold: bool):
        out = [f'<row r="{rnum}">']
        for ci, val in enumerate(cells):
            style = ' s="1"' if bold else ""
            out.append(f'<c r="{_col_letter(ci)}{rnum}" t="inlineStr"{style}><is><t xml:space="preserve">{_xml_escape(val)}</t></is></c>')
        out.append("</row>")
        return "".join(out)

    sheet.append(text_row(1, [title], bold=True))
    info = (f"导出时间: {now_str()}    有效记录: {len(rows)} 条"
            f"（已过滤积压为0的数据 {dropped} 条）")
    sheet.append(text_row(2, [info], bold=False))
    sheet.append('<row r="3"/>')
    sheet.append(text_row(4, headers, bold=True))
    for ri, r in enumerate(rows, start=5):
        out = [f'<row r="{ri}">']
        for ci, c in enumerate(cols):
            ref = f"{_col_letter(ci)}{ri}"
            if c == "backlog":
                out.append(f'<c r="{ref}" t="n"><v>{fmt_num(r.get("backlog", 0))}</v></c>')
            else:
                out.append(f'<c r="{ref}" t="inlineStr"><is><t xml:space="preserve">{_xml_escape(str(r.get(c, "")))}</t></is></c>')
        out.append("</row>")
        sheet.append("".join(out))
    sheet.append("</sheetData></worksheet>")

    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", CONTENT_TYPES)
        z.writestr("_rels/.rels", RELS)
        z.writestr("xl/workbook.xml", WORKBOOK)
        z.writestr("xl/_rels/workbook.xml.rels", WORKBOOK_RELS)
        z.writestr("xl/styles.xml", STYLES)
        z.writestr("xl/worksheets/sheet1.xml", "".join(sheet))


# ================================================================ 导出 TXT（对齐表格）
def export_txt(rows: list, path: str, title: str, dropped: int) -> None:
    cols = collect_columns(rows)
    headers = [dict(HEADER_CN).get(c, c) for c in cols]
    data = [[fmt_num(r[c]) if c == "backlog" else str(r.get(c, "")) for c in cols] for r in rows]
    widths = [disp_width(h) for h in headers]
    for r in data:
        for i, cell in enumerate(r):
            widths[i] = max(widths[i], disp_width(cell))

    def line(ch="-"):
        return "+" + "+".join(ch * (w + 2) for w in widths) + "+"

    def rowline(cells):
        return "|" + "|".join(" " + _pad(c, w) + " " for c, w in zip(cells, widths)) + "|"

    with open(path, "w", encoding="utf-8") as f:
        if title:
            f.write(title + "\n")
        f.write(f"导出时间: {now_str()}    有效记录: {len(rows)} 条"
                f"（已过滤积压为0的数据 {dropped} 条）\n\n")
        f.write(line("=") + "\n")
        f.write(rowline(headers) + "\n")
        f.write(line("=") + "\n")
        for r in data:
            f.write(rowline(r) + "\n")
        f.write(line("=") + "\n")
        f.write(f"共 {len(data)} 行 x {len(cols)} 列\n")


# ================================================================ 导出 HTML（模糊搜索 + 级联联动筛选）
def export_html(rows: list, path: str, title: str, dropped: int) -> None:
    cols = collect_columns(rows)
    headers = [dict(HEADER_CN).get(c, c) for c in cols]
    # 附加列也参与表格展示（筛选仍基于 环境/topic/group 三条件）

    data = []
    for r in rows:
        data.append({c: (fmt_num(r.get("backlog", 0)) if c == "backlog" else str(r.get(c, "")))
                     for c in cols})
    options = {k: sorted({d[k] for d in data if d.get(k).strip()}) for k in KEYS}

    def opts(key):
        return "\n".join(f'<option value="{hesc(v)}">{hesc(v)}</option>' for v in options[key])

    rows_js = json.dumps(data, ensure_ascii=False)

    rows_html = []
    for d in data:
        cells = "".join(f"<td>{hesc(d[c])}</td>" for c in cols)
        rows_html.append(f'<tr data-env="{hesc(d["env"])}" data-topic="{hesc(d.get("topic",""))}" '
                         f'data-group="{hesc(d.get("group",""))}">{cells}</tr>')

    html = f"""<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>{hesc(title) or '积压数据'}</title>
<style>
  body {{ font-family: "Microsoft YaHei", "PingFang SC", Arial, sans-serif; margin: 24px; background:#f5f6f8; color:#222; }}
  h1 {{ font-size: 20px; }}
  .meta {{ color:#666; font-size:13px; margin-bottom:14px; }}
  .filters {{ background:#fff; padding:12px 16px; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.08);
              margin-bottom:16px; display:flex; gap:18px; flex-wrap:wrap; align-items:center; }}
  .filters label {{ font-size:13px; color:#444; }}
  .search-box {{ display:none; }}
  .search-box.open {{ display:inline; }}
  .search-box input[type="text"] {{ padding:5px 10px; border:1px solid #c8ccd2; border-radius:5px; font-size:13px;
              min-width:260px; max-width:420px; }}
  .search-box input[type="text"]:focus {{ outline:none; border-color:#1677ff; }}
  #search-toggle {{ display:inline-flex; align-items:center; }}
  #search-toggle svg {{ vertical-align:-3px; }}
  #search-toggle.active {{ background:#1677ff; color:#fff; border-color:#1677ff; }}
  .filters select {{ padding:5px 8px; border:1px solid #c8ccd2; border-radius:5px; font-size:13px;
              min-width:180px; max-width:340px; }}
  .filters button {{ padding:5px 14px; border:1px solid #c8ccd2; border-radius:5px; background:#fff;
              cursor:pointer; font-size:13px; }}
  .filters button:hover {{ background:#f0f3f7; }}
  .count {{ margin-left:auto; font-size:13px; color:#1677ff; font-weight:600; }}
  table {{ border-collapse:collapse; background:#fff; box-shadow:0 1px 3px rgba(0,0,0,.08); }}
  th, td {{ border:1px solid #e3e5e8; padding:7px 12px; font-size:13px; text-align:left; }}
  th {{ background:#1f2d3d; color:#fff; position:sticky; top:0; }}
  tbody tr:nth-child(even) {{ background:#fafbfc; }}
  tbody tr:hover {{ background:#eef4ff; }}
  td:nth-child(4) {{ font-weight:600; color:#d4380d; }}
  .empty {{ text-align:center; color:#999; padding:20px; }}
  .foot {{ margin-top:10px; color:#999; font-size:12px; }}
</style>
</head>
<body>
<h1>{hesc(title) or '积压数据结果'}</h1>
<div class="meta">导出时间: {now_str()} ｜ 有效记录: {len(rows)} 条（已过滤积压为0的数据 {dropped} 条）</div>
<div class="filters">
  <label><button id="search-toggle" type="button" title="模糊搜索：输入关键字即可匹配包含这几个字的行" onclick="toggleSearch()">
    <svg width="15" height="15" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="7" cy="7" r="5" stroke="currentColor" stroke-width="1.6"/><line x1="10.8" y1="10.8" x2="14.2" y2="14.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
    <span style="margin-left:5px">搜索</span>
  </button></label>
  <label class="search-box" id="search-box"><input id="f-search" type="text" placeholder="模糊搜索任意列，如：理财 / pay-settle" autocomplete="off">
  </label>
  <label>环境 <select id="f-env"><option value="">全部</option>
{opts("env")}</select></label>
  <label>Topic <select id="f-topic"><option value="">全部</option>
{opts("topic")}</select></label>
  <label>Group <select id="f-group"><option value="">全部</option>
{opts("group")}</select></label>
  <button id="reset" type="button" onclick="resetFilters()">重置</button>
  <span class="count" id="count"></span>
</div>
<table>
  <thead><tr>{"".join(f"<th>{hesc(h)}</th>" for h in headers)}</tr></thead>
  <tbody id="tbody">
{chr(10).join(rows_html)}
  </tbody>
</table>
<div class="foot">筛选提示：① 点击顶部【放大镜/搜索】按钮展开搜索框，支持【模糊搜索】——输入任意几个字，即可匹配「所有列」中包含这几个字的行（不区分大小写；多个关键字用空格分隔，需同一列同时包含；按 Esc 清空）；
② 环境/Topic/Group 三个条件【级联联动】——先选定某个条件后，其余下拉框只保留当前筛选结果中出现的选项；
③ 搜索与下拉同时生效；若当前条件组合无结果，后选条件会自动清空并还原为「全部」，避免选出空集合。</div>
<script>
var ROWS = {rows_js};
var KEYS = ["env", "topic", "group"];
var ALL_COLS = {json.dumps(cols, ensure_ascii=False)};
var SELS = {{ env: document.getElementById("f-env"),
             topic: document.getElementById("f-topic"),
             group: document.getElementById("f-group") }};
var searchEl = document.getElementById("f-search");
var searchBoxEl = document.getElementById("search-box");
var searchBtnEl = document.getElementById("search-toggle");
var tbody = document.getElementById("tbody");
var countEl = document.getElementById("count");

function esc(v) {{
  return String(v).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
}}

/* 放大镜：点击展开/收起模糊搜索输入框 */
function toggleSearch() {{
  var open = searchBoxEl.className.indexOf("open") !== -1;
  searchBoxEl.className = open ? "" : "search-box open";
  searchBtnEl.className = open ? "" : "active";
  if (!open) {{
    if (searchEl.focus) searchEl.focus();
  }} else {{
    searchEl.value = "";
    apply();
  }}
}}

/* 模糊搜索：多个关键字用 空格/、/， 分隔，同一列需同时包含（不区分大小写） */
function searchTerms() {{
  var s = (searchEl.value || "").trim();
  if (!s) return [];
  return s.split(/\\s+|、|，|,/).filter(function (t) {{ return t.length > 0; }})
    .map(function (t) {{ return t.toLowerCase(); }});
}}

/* 行 r 是否命中搜索：任一列包含全部关键字即命中 */
function matchSearch(r, terms) {{
  if (!terms.length) return true;
  for (var c = 0; c < ALL_COLS.length; c++) {{
    var cell = String(r[ALL_COLS[c]] || "").toLowerCase();
    var all = true;
    for (var t = 0; t < terms.length; t++) {{
      if (cell.indexOf(terms[t]) === -1) {{ all = false; break; }}
    }}
    if (all) return true;
  }}
  return false;
}}

/* 级联核心：按「其他已选条件」收窄当前下拉的候选值，并保证当前选中值仍有效 */
function cascade(key) {{
  var others = KEYS.filter(function (k) {{ return k !== key; }});
  var terms = searchTerms();
  var availSet = {{}};
  for (var i = 0; i < ROWS.length; i++) {{
    var r = ROWS[i], ok = matchSearch(r, terms);
    for (var j = 0; j < others.length; j++) {{
      var o = others[j];
      if (SELS[o].value && r[o] !== SELS[o].value) {{ ok = false; break; }}
    }}
    if (ok) availSet[r[key]] = true;
  }}
  var avail = [];
  for (var v in availSet) avail.push(v);
  avail.sort();
  var sel = SELS[key];
  var keep = (sel.value && availSet[sel.value]) ? sel.value : "";
  var html = '<option value="">全部</option>';
  for (var m = 0; m < avail.length; m++) {{
    html += '<option value="' + esc(avail[m]) + '">' + esc(avail[m]) + '</option>';
  }}
  sel.innerHTML = html;
  sel.value = keep;  /* 必须在 innerHTML 重置之后恢复选中项 */
}}

function apply() {{
  /* 防御：清掉任何不在全量数据中出现的脏选中值（正常 UI 选不到，防御外部改值） */
  for (var i = 0; i < KEYS.length; i++) {{
    var k = KEYS[i], found = false;
    for (var q = 0; q < ROWS.length; q++) if (ROWS[q][k] === SELS[k].value) {{ found = true; break; }}
    if (SELS[k].value && !found) SELS[k].value = "";
  }}
  for (var i = 0; i < KEYS.length; i++) cascade(KEYS[i]);
  var terms = searchTerms();
  var v = {{ env: SELS.env.value, topic: SELS.topic.value, group: SELS.group.value }};
  var trs = tbody.getElementsByTagName("tr");
  var shown = 0;
  for (var t = 0; t < trs.length; t++) {{
    var tr = trs[t];
    if (tr.id === "empty-row") continue;
    var r = ROWS[t];
    var ok = (!v.env || r.env === v.env) &&
             (!v.topic || r.topic === v.topic) &&
             (!v.group || r.group === v.group) &&
             matchSearch(r, terms);
    tr.style.display = ok ? "" : "none";
    if (ok) shown++;
  }}
  if (shown === 0) {{
    var empty = document.getElementById("empty-row");
    if (!empty) {{
      empty = document.createElement("tr");
      empty.id = "empty-row";
      tbody.appendChild(empty);
    }}
    empty.innerHTML = '<td class="empty" colspan="99">无匹配数据</td>';
  }} else {{
    var old = document.getElementById("empty-row");
    if (old) old.parentNode.removeChild(old);
  }}
  countEl.textContent = "当前显示 " + shown + " / " + ROWS.length + " 条";
}}

function resetFilters() {{
  SELS.env.value = ""; SELS.topic.value = ""; SELS.group.value = "";
  searchEl.value = "";
  if (searchBoxEl.className.indexOf("open") !== -1) {{
    searchBoxEl.className = "";
    searchBtnEl.className = "";
  }}
  apply();
}}

KEYS.forEach(function (k) {{ SELS[k].addEventListener("change", apply); }});
var _searchTimer = null;
searchEl.addEventListener("input", function () {{
  clearTimeout(_searchTimer);
  _searchTimer = setTimeout(apply, 150);  /* 轻量防抖，输入几个字即出结果 */
}});
searchEl.addEventListener("keydown", function (e) {{
  if ((e.key || e.keyCode) === "Escape") {{
    searchEl.value = "";
    apply();
    searchEl.blur();
  }}
}});
apply();
</script>
</body>
</html>"""
    with open(path, "w", encoding="utf-8") as f:
        f.write(html)


# ================================================================ 已有 JSON 再导出
def load_rows_from_file(path: str) -> list:
    """读取已拉取的 backlog JSON（对象数组），统一字段名为 env/topic/group/backlog"""
    with open(path, "r", encoding="utf-8") as f:
        raw = json.load(f)
    if isinstance(raw, dict):
        for k in ("data", "rows", "list", "items", "records"):
            if k in raw and isinstance(raw[k], list):
                raw = raw[k]
                break
    if not isinstance(raw, list) or not raw:
        raise SystemExit("输入需为对象数组（或含 data/rows 字段的对象），且不能为空")
    alias = {
        "env": ["env", "environment", "环境", "环境名", "子环境"],
        "topic": ["topic", "主题", "主题名"],
        "group": ["group", "group_id", "consumer_group", "消费组", "组名"],
        "backlog": ["backlog", "积压", "积压量", "堆积量", "lag"],
    }
    norm = []
    for item in raw:
        if not isinstance(item, dict):
            raise SystemExit(f"数据项不是对象: {str(item)[:120]}")
        row = {}
        used = set()
        for k, v in item.items():
            row[str(k).strip()] = v
            used.add(str(k).strip().lower())
        for key, names in alias.items():
            if key in row:
                continue
            for n in names:
                hit = next((k for k in used if k == n.lower()), None)
                if hit is not None:
                    row[key] = row.pop(hit) if hit != key else row[hit]
                    break
        missing = [key for key in alias if key not in row]
        if missing:
            raise SystemExit(f"数据缺少字段 {missing}；实际字段: {list(item.keys())}")
        try:
            row["backlog"] = int(float(row["backlog"]))
        except (TypeError, ValueError):
            row["backlog"] = 0
            print(f"[warn] 积压量无法解析为数字按 0 处理: {row}", file=sys.stderr)
        for key in ("env", "topic", "group"):
            row[key] = str(row.get(key) or "").strip()
        norm.append(row)
    return norm


# ================================================================ 主流程
def main():
    p = argparse.ArgumentParser(
        description="多环境 RMS 积压数据拉取 & 导出（纯 Python3 标准库，零第三方依赖）",
        formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("-c", "--config", default="rms_envs.conf.json", help="环境配置文件路径（默认 rms_envs.conf.json）")
    p.add_argument("-o", "--output", default=None, help="拉取结果 JSON 输出路径（默认 sofamq_lag.json，重复运行覆盖）")
    p.add_argument("--instance", action="append", default=[], help="只拉指定实例（id 子串匹配，可重复传）")
    p.add_argument("--env", action="append", default=[], help="只拉指定环境（name 子串匹配，可重复传）")
    p.add_argument("--range", type=float, default=None, help="查询最近 N 分钟的数据（覆盖配置）")
    p.add_argument("--timeout", type=float, default=15.0, help="单次请求超时秒数（默认 15）")
    p.add_argument("--workers", type=int, default=8, help="并行拉取线程数（默认 8；设为 1 退回串行）")
    p.add_argument("--dry-run", action="store_true", help="只打印将要发送的请求参数，不实际调用")
    p.add_argument("--export", default=None, choices=["all", "excel", "txt", "html"],
                   help="拉取完成后直接导出（all/excel/txt/html）")
    p.add_argument("--name", default="sofamq_lag", help="导出文件名（默认 sofamq_lag，最终 = 名字.扩展名，不带时间戳；重复运行覆盖旧文件）")
    p.add_argument("--title", default="多环境积压数据", help="报告标题（显示在 TXT/HTML/xlsx 顶部）")
    p.add_argument("--zero", default="drop", choices=["drop", "keep"],
                   help="积压为0的数据：drop=去掉（默认）/ keep=保留")
    p.add_argument("--output-path", default=None, help="导出文件完整路径（仅单格式导出时有效，精确控制文件名）")
    p.add_argument("--from-json", default=None, help="不拉取，直接把已拉取的 backlog JSON 重新导出")
    p.add_argument("--fmt", default=None, choices=["excel", "txt", "html", "all"],
                   help="配合 --from-json 使用：导出格式（默认 all）")
    args = p.parse_args()

    if args.from_json:
        rows = load_rows_from_file(args.from_json)
        title, export_flag = args.title, args.fmt or "all"
        print(f"[ok] 从 {args.from_json} 读入 {len(rows)} 行")
        do_export(rows, args, title, export_flag)
        return

    global _WS_CACHE_DIR
    conf_path = args.config
    if conf_path == "rms_envs.conf.json" and not os.path.exists(conf_path):
        alt_conf = os.path.join(os.path.dirname(os.path.abspath(__file__)), "rms_envs.conf.json")
        if os.path.exists(alt_conf):
            conf_path = alt_conf
    _WS_CACHE_DIR = os.path.dirname(os.path.abspath(conf_path))
    cfg = load_config(conf_path)
    rows, errors, n_env = fetch_all(cfg, args)
    if args.dry_run:
        print(f"\n[dry-run] 匹配 {n_env} 个环境，未发送任何请求")
        return

    if not rows and errors:
        raise SystemExit("全部环境拉取失败:\n" + "\n".join(f"  {n}: {e}" for n, e in errors))
    if not rows:
        raise SystemExit("未匹配到任何环境（检查配置文件与 --instance/--env 过滤条件）")

    out_json = args.output or "sofamq_lag.json"
    out_abs = os.path.abspath(out_json)
    out_dir = os.path.dirname(out_abs) or "."
    os.makedirs(out_dir, exist_ok=True)
    # 写 JSON 前清理历史 backlog_*.json 残留（不动导出文件；导出文件由 do_export 负责清理）
    cleanup_old_outputs(out_dir, os.path.basename(out_abs), export_exts=())
    tmp_json = f"{out_abs}.tmp.{os.getpid()}"
    try:
        with open(tmp_json, "w", encoding="utf-8") as f:
            json.dump(rows, f, ensure_ascii=False, indent=2)
        os.replace(tmp_json, out_abs)
    finally:
        if os.path.exists(tmp_json):
            try:
                os.remove(tmp_json)
            except OSError:
                pass
    print(f"\n[ok] 已写入 {out_json}  ({len(rows)} 行)")
    if errors:
        print(f"[warn] {len(errors)} 个环境失败（见上方 [ERR]），成功数据 {len(rows)} 行", file=sys.stderr)

    if args.export:
        do_export(rows, args, args.title, args.export)


def do_export(rows: list, args, title: str, fmt: str) -> None:
    total = len(rows)
    dropped = 0
    if args.zero == "drop":
        dropped = sum(1 for r in rows if not (r.get("backlog") or 0) > 0)
        rows = [r for r in rows if (r.get("backlog") or 0) > 0]
    if not rows:
        raise SystemExit("过滤后无数据可导出（积压全部为 0 或无数据）")
    print(f"[info] 共 {total} 条，过滤积压为0的数据 {dropped} 条，剩余 {len(rows)} 条")

    fmts = ["excel", "txt", "html"] if fmt == "all" else [fmt]
    ext_map = {"excel": "xlsx", "txt": "txt", "html": "html"}
    # 覆盖式生成：先清理上次运行的同名产物 + 旧版时间戳残留（{name}_时间戳.* / backlog_时间戳.*）
    if args.output_path and len(fmts) == 1:
        out_abs = os.path.abspath(args.output_path)
        cleanup_old_outputs(os.path.dirname(out_abs), os.path.splitext(os.path.basename(out_abs))[0])
    else:
        cleanup_old_outputs(os.path.dirname(os.path.abspath(args.name)) or ".", os.path.basename(args.name))
    for fmt1 in fmts:
        if args.output_path and len(fmts) == 1:
            out = args.output_path
        else:
            out = f"{args.name}.{ext_map[fmt1]}"
        os.makedirs(os.path.dirname(os.path.abspath(out)), exist_ok=True)
        if fmt1 == "excel":
            export_xlsx(rows, out, title, dropped)
        elif fmt1 == "txt":
            export_txt(rows, out, title, dropped)
        else:
            export_html(rows, out, title, dropped)
        cols = collect_columns(rows)
        print(f"[ok] 已导出 {out}  ({len(rows)} 行 x {len(cols)} 列)")


if __name__ == "__main__":
    main()
