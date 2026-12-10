<?php
// ============================================
// view_repository.php - 介质源速览小工具
// 解析并展示介质机 tree 目录结构，支持文件点击直接下载与实时检索
// ============================================

require_once __DIR__ . '/auth.php';
checkAuth();

// 文件路径（支持容器内挂载与本地相对路径）
$treeFile = '/data/deskecc/baseinfo/repository.tree';
if (!file_exists($treeFile)) {
    $altPath = __DIR__ . '/../data/deskecc/baseinfo/repository.tree';
    if (file_exists($altPath)) {
        $treeFile = $altPath;
    }
}

clearstatcache(true, $treeFile);
$dirPath = dirname($treeFile);
$dirExists = file_exists($dirPath);
$dirReadable = $dirExists && is_readable($dirPath) && is_executable($dirPath);
$fileExists = file_exists($treeFile);
$fileReadable = $fileExists && is_readable($treeFile);
$fileFound = $fileExists && $fileReadable;

$permError = '';
if (!$fileFound) {
    $phpUser = get_current_user();
    if (function_exists('posix_geteuid')) {
        $euid = posix_geteuid();
        $pw = function_exists('posix_getpwuid') ? @posix_getpwuid($euid) : false;
        $phpUser = (is_array($pw) && !empty($pw['name'])) ? $pw['name'] : ('uid:' . $euid);
    }
    
    if (!$dirExists) {
        $permError = "目录 <code>" . htmlspecialchars($dirPath) . "</code> 不存在。";
    } elseif (!$dirReadable) {
        $dirPerms = substr(sprintf('%o', fileperms($dirPath)), -4);
        $permError = "<strong>权限不足</strong>：PHP 进程用户 (<code>" . htmlspecialchars($phpUser) . "</code>) 无法访问目录 <code>" . htmlspecialchars($dirPath) . "</code> (目录当前权限: <code>" . $dirPerms . "</code>)。<br>请在终端执行以下命令开放权限：<br><pre style='margin-top:6px; background:#f8fafc; border:1px solid #cbd5e1; padding:6px 10px; border-radius:4px;'>chmod -R 755 " . htmlspecialchars($dirPath) . "</pre>";
    } elseif (!$fileExists) {
        $permError = "目录可访问，但在 <code>" . htmlspecialchars($dirPath) . "</code> 下未找到 <code>repository.tree</code> 文件。请确认文件名大小写与位置。";
    } elseif (!$fileReadable) {
        $filePerms = substr(sprintf('%o', fileperms($treeFile)), -4);
        $permError = "<strong>文件不可读</strong>：文件存在但 PHP 进程用户 (<code>" . htmlspecialchars($phpUser) . "</code>) 无读取权限 (当前权限: <code>" . $filePerms . "</code>)。<br>请执行：<br><pre style='margin-top:6px; background:#f8fafc; border:1px solid #cbd5e1; padding:6px 10px; border-radius:4px;'>chmod 644 " . htmlspecialchars($treeFile) . "</pre>";
    }
}

$fileMtime = $fileFound ? filemtime($treeFile) : 0;
$rawContent = $fileFound ? file_get_contents($treeFile) : '';

// 纯文本输出支持（curl / CLI / raw=1）
$isCurl = isset($_SERVER['HTTP_USER_AGENT']) && stripos($_SERVER['HTTP_USER_AGENT'], 'curl') !== false;
$isRaw = isset($_GET['raw']) && $_GET['raw'] == '1';
$wantsPlain = isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'text/plain') !== false;

if (($isCurl || $isRaw || $wantsPlain) && !isset($_GET['html'])) {
    header('Content-Type: text/plain; charset=utf-8');
    if ($fileFound) {
        echo $rawContent;
    } else {
        echo "Error: repository.tree not accessible. " . strip_tags($permError) . "\n";
    }
    exit;
}

// ----------------- 解析 repository.tree -----------------
$baseUrl = '';
$rootPath = '';
$summaryText = '';
$treeNodes = [];

if ($fileFound && !empty($rawContent)) {
    $lines = preg_split('/\r\n|\r|\n/', $rawContent);
    $cleanLines = [];
    foreach ($lines as $line) {
        if (trim($line) !== '') {
            $cleanLines[] = $line;
        }
    }

    if (count($cleanLines) >= 1) {
        $baseUrl = rtrim(trim($cleanLines[0]), '/');
    }
    if (count($cleanLines) >= 2) {
        $rootPath = trim($cleanLines[1]);
    }

    // 匹配树形节点正则：捕获层级缩进前缀、分支连接符与节点名称
    // 兼容 UTF-8 (├──, └──) 与 ASCII (|--, \--, +--)
    $pattern = '/^(.*?)(├──|└──|\|--|\\\\--|\+--)\s*(.*)$/u';

    $parsedItems = [];
    for ($i = 2; $i < count($cleanLines); $i++) {
        $line = $cleanLines[$i];
        if (preg_match($pattern, $line, $m)) {
            $indent = $m[1];
            $connector = $m[2];
            $nodeName = trim($m[3]);

            // 替换非换行空格 (\u00a0) 为普通空格以准确计算缩进层级
            $normIndent = preg_replace('/[\x{00a0}\x{c2}\x{a0}]/u', ' ', $indent);
            $level = (int)(mb_strlen($normIndent) / 4) + 1;

            $parsedItems[] = [
                'level'       => $level,
                'raw_prefix'  => $indent . $connector . ' ',
                'name'        => $nodeName,
                'is_dir'      => false,
                'full_path'   => '',
                'download_url'=> ''
            ];
        } else {
            // 匹配末尾统计汇总行（例如：2 directories, 3 files）
            if (stripos($line, 'director') !== false || stripos($line, 'file') !== false) {
                $summaryText = trim($line);
            }
        }
    }

    // 智能识别目录与文件：若下一节点的层级大于当前节点，或当前名称以 / 结尾，则为目录
    for ($i = 0; $i < count($parsedItems); $i++) {
        $isDir = false;
        if ($i + 1 < count($parsedItems) && $parsedItems[$i + 1]['level'] > $parsedItems[$i]['level']) {
            $isDir = true;
        } elseif (substr($parsedItems[$i]['name'], -1) === '/') {
            $isDir = true;
        }
        $parsedItems[$i]['is_dir'] = $isDir;
    }

    // 依据树状层级堆栈构建完整相对路径与下载 URL
    $pathStack = [];
    foreach ($parsedItems as &$item) {
        $lvl = $item['level'];
        $pathStack = array_slice($pathStack, 0, $lvl - 1);
        $cleanName = rtrim($item['name'], '/');
        $pathStack[] = $cleanName;
        $item['full_path'] = implode('/', $pathStack);

        if (!$item['is_dir'] && !empty($baseUrl)) {
            // URL 路径各分段进行 URL 编码
            $pathParts = explode('/', $item['full_path']);
            $encodedParts = array_map('rawurlencode', $pathParts);
            $item['download_url'] = $baseUrl . '/' . implode('/', $encodedParts);
        }
    }
    unset($item);

    $treeNodes = $parsedItems;
}

// 将扁平节点转换为嵌套树结构（供前端折叠渲染）
$nestedTree = [];
$fileTotal = 0;
$dirTotal = 0;
if (!empty($treeNodes)) {
    $stack = [];
    $root = ['c' => []];
    $stack[0] = &$root;
    foreach ($treeNodes as $node) {
        $lvl = $node['level'];
        $entry = [
            'n' => rtrim($node['name'], '/'),
            'd' => $node['is_dir'] ? 1 : 0,
            'p' => $node['full_path'],
            'u' => $node['download_url'],
            'c' => []
        ];
        if ($node['is_dir']) { $dirTotal++; } else { $fileTotal++; }
        // 找到父级（若层级跳跃，回退到最近的上级）
        $parentLvl = $lvl - 1;
        while ($parentLvl > 0 && !isset($stack[$parentLvl])) { $parentLvl--; }
        $stack[$parentLvl]['c'][] = $entry;
        $idx = count($stack[$parentLvl]['c']) - 1;
        // 清理更深层级的引用
        foreach (array_keys($stack) as $k) { if ($k >= $lvl) unset($stack[$k]); }
        $stack[$lvl] = &$stack[$parentLvl]['c'][$idx];
    }
    unset($stack);
    $nestedTree = $root['c'];
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>介质源速览 - MIDAS</title>
    <link rel="icon" href="images/favicon.ico" type="image/x-icon">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 20px 28px;
            background: #fff;
            color: #333;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif;
            font-size: 14px;
        }
        .repo-header { display: flex; align-items: baseline; gap: 14px; margin-bottom: 18px; }
        .repo-header h1 { font-size: 22px; font-weight: 700; margin: 0; color: #1f2329; }
        .repo-header .sub { color: #646a73; font-size: 15px; }
        .repo-header .sub b { color: #1f2329; font-weight: 600; }

        .toolbar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
        .search-box { position: relative; width: 360px; }
        .search-box input {
            width: 100%; height: 34px; padding: 0 36px 0 12px;
            border: 1px solid #dcdfe6; border-radius: 4px; font-size: 13px; outline: none;
            transition: border-color .2s;
        }
        .search-box input:focus { border-color: #409eff; }
        .search-box svg { position: absolute; right: 10px; top: 9px; width: 16px; height: 16px; color: #909399; }
        .btn {
            height: 34px; padding: 0 14px; border: 1px solid #dcdfe6; border-radius: 4px;
            background: #fff; color: #606266; font-size: 13px; cursor: pointer;
        }
        .btn:hover { color: #409eff; border-color: #c6e2ff; background: #ecf5ff; }

        .meta { color: #909399; font-size: 12px; margin: 4px 0 16px; display: flex; gap: 18px; flex-wrap: wrap; }
        .meta a { color: #409eff; text-decoration: none; }
        .meta a:hover { text-decoration: underline; }

        /* ============ 树 ============ */
        .tree, .tree ul { list-style: none; margin: 0; padding: 0; }
        .tree ul { margin-left: 9px; padding-left: 18px; }
        .tree li { position: relative; }
        /* 子级引导线：竖线 + 横线 */
        .tree ul > li::before {
            content: ""; position: absolute; left: -18px; top: 0; bottom: 0;
            border-left: 1px solid #dcdfe6;
        }
        .tree ul > li:last-child::before { bottom: auto; height: 17px; }
        .tree ul > li::after {
            content: ""; position: absolute; left: -18px; top: 17px; width: 14px;
            border-top: 1px solid #dcdfe6;
        }
        .row {
            display: flex; align-items: center; height: 34px; padding: 0 8px 0 2px;
            border-radius: 3px; cursor: pointer; user-select: none; white-space: nowrap;
        }
        .row:hover { background: #f5f7fa; }
        .row.active { background: #d9ecff; }
        .caret {
            width: 18px; height: 18px; flex: 0 0 18px; display: inline-flex;
            align-items: center; justify-content: center; color: #606266;
            transition: transform .15s;
        }
        .caret svg { width: 12px; height: 12px; }
        li.open > .row .caret { transform: rotate(90deg); }
        .caret.empty { visibility: hidden; }
        .icon { width: 18px; height: 18px; flex: 0 0 18px; margin: 0 8px 0 4px; color: #4e5969; }
        .name { font-size: 14px; color: #1f2329; }
        .file-link { color: #1f2329; text-decoration: none; }
        .row:hover .file-link { color: #409eff; }
        .actions { margin-left: 14px; display: none; gap: 6px; }
        .row:hover .actions { display: inline-flex; }
        .actions a, .actions span {
            font-size: 12px; color: #409eff; text-decoration: none; padding: 1px 6px;
            border: 1px solid #c6e2ff; border-radius: 3px; background: #ecf5ff; cursor: pointer;
        }
        .actions a:hover, .actions span:hover { background: #409eff; color: #fff; }
        .count { margin-left: 8px; color: #c0c4cc; font-size: 12px; }
        mark { background: #ffe58f; color: inherit; padding: 0 1px; border-radius: 2px; }
        .empty-tip { color: #909399; padding: 30px 0; text-align: center; }
        .alert {
            background: #fdf6ec; border: 1px solid #faecd8; color: #b88230; border-radius: 4px;
            padding: 12px 16px; font-size: 13px; line-height: 1.7;
        }
        .alert pre { background: #fff; border: 1px solid #ebeef5; padding: 4px 8px; border-radius: 3px; margin: 6px 0 0; }
        .toast {
            position: fixed; top: 20px; left: 50%; transform: translateX(-50%);
            background: #f0f9eb; color: #67c23a; border: 1px solid #e1f3d8;
            padding: 8px 18px; border-radius: 4px; font-size: 13px; display: none; z-index: 99;
        }
    </style>
</head>
<body>
    <div class="repo-header">
        <h1>介质源</h1>
        <span class="sub">提供 <b><?php echo (int)$fileTotal; ?></b> 个介质文件，<b><?php echo (int)$dirTotal; ?></b> 个目录</span>
    </div>

    <?php if (!$fileFound): ?>
        <div class="alert">
            <strong>⚠️ 介质树文件无法读取</strong><br>
            <?php echo $permError; ?>
        </div>
    <?php else: ?>
        <div class="toolbar">
            <div class="search-box">
                <input type="text" id="searchInput" placeholder="请输入文件名或路径关键字" autocomplete="off">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            </div>
            <button class="btn" onclick="expandAll()">全部展开</button>
            <button class="btn" onclick="collapseAll()">全部折叠</button>
        </div>
        <div class="meta">
            <span>介质源地址：<?php if ($baseUrl): ?><a href="<?php echo htmlspecialchars($baseUrl); ?>/" target="_blank"><?php echo htmlspecialchars($baseUrl); ?>/</a><?php else: ?>未配置<?php endif; ?></span>
            <span>服务器目录：<?php echo htmlspecialchars($rootPath ?: '--'); ?></span>
            <span>数据更新时间：<span id="dataFetchTime">--</span></span>
        </div>

        <ul class="tree" id="tree"></ul>
        <div class="empty-tip" id="emptyTip" style="display:none;">未找到匹配的文件或目录</div>
    <?php endif; ?>

    <div class="toast" id="toast">已复制下载链接</div>

<script>
var TREE = <?php echo json_encode($nestedTree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

// ---------- 图标 ----------
var ICONS = {
    caret: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 6l6 6-6 6"/></svg>',
    repo: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="3.5" y="3.5" width="17" height="17" rx="1.5"/><path d="M9 8.5h6"/></svg>',
    folder: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 6.5a1.5 1.5 0 0 1 1.5-1.5h4.6l2 2.2h8.4A1.5 1.5 0 0 1 21 8.7v9.8a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 18.5z"/></svg>',
    folderOpen: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 18.5V6.5A1.5 1.5 0 0 1 4.5 5h4.6l2 2.2h7.4A1.5 1.5 0 0 1 20 8.7V10"/><path d="M3 18.5l2.6-7.3A1.5 1.5 0 0 1 7 10.2h14l-2.8 8.6a1.5 1.5 0 0 1-1.4 1.2H4.5A1.5 1.5 0 0 1 3 18.5z"/></svg>',
    file: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3v5h5"/></svg>',
    zip: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3v5h5"/><text x="12" y="17.5" text-anchor="middle" font-size="6" font-weight="700" fill="currentColor" stroke="none">ZIP</text></svg>'
};
var ARCHIVE_RE = /\.(zip|tar|gz|tgz|bz2|xz|7z|rar|jar|war|ear)$/i;

function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
        return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
    });
}
function highlight(name, kw) {
    if (!kw) return esc(name);
    var i = name.toLowerCase().indexOf(kw);
    if (i < 0) return esc(name);
    return esc(name.slice(0, i)) + '<mark>' + esc(name.slice(i, i + kw.length)) + '</mark>' + esc(name.slice(i + kw.length));
}
function countFiles(node) {
    if (!node.d) return 1;
    var n = 0;
    for (var i = 0; i < node.c.length; i++) n += countFiles(node.c[i]);
    return n;
}

// ---------- 渲染 ----------
function buildNode(node, depth, kw, forceOpen) {
    var li = document.createElement('li');
    li._node = node;
    li._depth = depth;
    var hasChildren = node.d && node.c.length > 0;
    var iconHtml;
    if (node.d) {
        iconHtml = depth === 0 ? ICONS.repo : ICONS.folder;
    } else {
        iconHtml = ARCHIVE_RE.test(node.n) ? ICONS.zip : ICONS.file;
    }

    var html = '<div class="row" title="' + esc(node.p) + '">' +
        '<span class="caret' + (hasChildren ? '' : ' empty') + '">' + ICONS.caret + '</span>' +
        '<span class="icon">' + iconHtml + '</span>';
    if (node.d) {
        html += '<span class="name">' + highlight(node.n, kw) + '</span>' +
                '<span class="count">' + countFiles(node) + ' 个文件</span>';
    } else {
        html += '<a class="name file-link" href="' + esc(node.u) + '" download target="_blank">' + highlight(node.n, kw) + '</a>' +
                '<span class="actions">' +
                '<a href="' + esc(node.u) + '" download target="_blank">下载</a>' +
                '<span data-copy="' + esc(node.u) + '">复制链接</span>' +
                '</span>';
    }
    html += '</div>';
    li.innerHTML = html;

    if (forceOpen && hasChildren) {
        openNode(li, kw, true);
    }
    return li;
}

function renderChildren(li, kw, forceOpen) {
    var ul = document.createElement('ul');
    var children = li._filtered || li._node.c;
    for (var i = 0; i < children.length; i++) {
        ul.appendChild(buildNode(children[i], li._depth + 1, kw, forceOpen));
    }
    li.appendChild(ul);
}

function openNode(li, kw, forceOpen) {
    if (!li.querySelector(':scope > ul')) renderChildren(li, kw, forceOpen);
    li.classList.add('open');
    li.querySelector(':scope > ul').style.display = '';
    if (li._node.d && li._depth > 0) li.querySelector(':scope > .row .icon').innerHTML = ICONS.folderOpen;
}
function closeNode(li) {
    li.classList.remove('open');
    var ul = li.querySelector(':scope > ul');
    if (ul) ul.style.display = 'none';
    if (li._node.d && li._depth > 0) li.querySelector(':scope > .row .icon').innerHTML = ICONS.folder;
}

function renderTree(nodes, kw, forceOpen) {
    var tree = document.getElementById('tree');
    tree.innerHTML = '';
    for (var i = 0; i < nodes.length; i++) {
        tree.appendChild(buildNode(nodes[i], 0, kw, forceOpen));
    }
    document.getElementById('emptyTip').style.display = nodes.length ? 'none' : 'block';
}

// ---------- 搜索过滤：保留命中节点及其祖先 ----------
function filterTree(nodes, kw) {
    var out = [];
    for (var i = 0; i < nodes.length; i++) {
        var n = nodes[i];
        var selfHit = n.n.toLowerCase().indexOf(kw) !== -1;
        if (n.d) {
            var kids = selfHit ? n.c : filterTree(n.c, kw);
            if (selfHit || kids.length) out.push({n: n.n, d: 1, p: n.p, u: n.u, c: kids});
        } else if (selfHit || n.p.toLowerCase().indexOf(kw) !== -1) {
            out.push(n);
        }
    }
    return out;
}

// ---------- 交互 ----------
var treeEl = document.getElementById('tree');
if (treeEl) {
    treeEl.addEventListener('click', function (e) {
        var copy = e.target.closest('[data-copy]');
        if (copy) { copyLink(copy.getAttribute('data-copy')); e.stopPropagation(); return; }
        if (e.target.closest('a')) return; // 下载链接直接放行

        var row = e.target.closest('.row');
        if (!row) return;
        var li = row.parentNode;
        var prev = treeEl.querySelector('.row.active');
        if (prev) prev.classList.remove('active');
        row.classList.add('active');

        if (li._node.d && li._node.c.length) {
            if (li.classList.contains('open')) closeNode(li); else openNode(li, currentKw, false);
        }
    });

    var currentKw = '';
    var timer = null;
    document.getElementById('searchInput').addEventListener('input', function () {
        var v = this.value.trim().toLowerCase();
        clearTimeout(timer);
        timer = setTimeout(function () {
            currentKw = v;
            if (!v) renderTree(TREE, '', false);
            else renderTree(filterTree(TREE, v), v, true);
        }, 200);
    });

    renderTree(TREE, '', false);
}

function expandAll() {
    var data = currentKw ? filterTree(TREE, currentKw) : TREE;
    renderTree(data, currentKw, true);
}
function collapseAll() {
    var data = currentKw ? filterTree(TREE, currentKw) : TREE;
    renderTree(data, currentKw, false);
}

function copyLink(url) {
    var done = function () {
        var t = document.getElementById('toast');
        t.style.display = 'block';
        setTimeout(function () { t.style.display = 'none'; }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(url).then(done, function () { prompt('请手动复制下载地址：', url); });
    } else {
        // 非 HTTPS 环境兼容
        var ta = document.createElement('textarea');
        ta.value = url; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); done(); } catch (err) { prompt('请手动复制下载地址：', url); }
        document.body.removeChild(ta);
    }
}

(function () {
    var mtime = <?php echo (int)$fileMtime; ?>;
    var el = document.getElementById('dataFetchTime');
    if (mtime > 0 && el) {
        var d = new Date(mtime * 1000), p = function (x) { return String(x).padStart(2, '0'); };
        el.textContent = d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
})();
</script>
</body>
</html>
