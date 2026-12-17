<?php
/**
 * sofamq_lag_trigger.php — SOFAMQ 积压数据读取与定时/手动采集触发接口
 *
 * 功能：
 *   1. 接入 MIDAS 全局鉴权（auth.php，支持浏览器 Session 与 HTTP Basic Auth）
 *   2. GET ?action=data：读取 /data/deskecc/sofamq/laginfo/sofamq_lag.json 并返回（携带 Last-Modified）
 *   3. POST（默认）：触发 mid/rms_backlog.py 使用 laginfo/rms_envs.conf.json 拉取最新积压并写入 laginfo/sofamq_lag.json
 *   4. 文件互斥锁（flock）+ 冷却防抖，防止多浏览器并发压垮网关
 */

require_once __DIR__ . '/auth.php';
checkAuth();

// 鉴权完成后立即释放 PHP Session 文件锁，避免长耗时采集阻塞同用户访问其他页面（防止 Nginx 499）
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

date_default_timezone_set('Asia/Shanghai');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

chdir(__DIR__);

// 解析数据目录：容器/生产环境使用 /data/deskecc/sofamq/laginfo，本地非容器调试自动回退到仓库内 ../data/deskecc/sofamq/laginfo
function resolve_laginfo_dir() {
    $primary = '/data/deskecc/sofamq/laginfo';
    if (is_dir($primary) || is_dir('/data/deskecc')) {
        return $primary;
    }
    $localFallback = dirname(__DIR__) . '/data/deskecc/sofamq/laginfo';
    if (is_dir($localFallback) || is_dir(dirname(__DIR__) . '/data/deskecc')) {
        return $localFallback;
    }
    return $primary;
}

$LAGINFO_DIR = resolve_laginfo_dir();

function env_raw($name) {
    $v = getenv($name);
    if ($v !== false && $v !== '') {
        return $v;
    }
    if (isset($_ENV[$name]) && $_ENV[$name] !== '') {
        return $_ENV[$name];
    }
    if (isset($_SERVER[$name]) && $_SERVER[$name] !== '') {
        return $_SERVER[$name];
    }
    return null;
}

function env_int($name, $default, $min = 0) {
    $v = env_raw($name);
    if ($v === null || !is_numeric(trim((string) $v))) {
        return $default;
    }
    $n = (int) trim((string) $v);
    return $n < $min ? $min : $n;
}

function env_bool($name, $default) {
    $v = env_raw($name);
    if ($v === null) {
        return $default;
    }
    $s = strtolower(trim((string) $v));
    if (in_array($s, array('1', 'true', 'yes', 'on'), true)) {
        return true;
    }
    if (in_array($s, array('0', 'false', 'no', 'off'), true)) {
        return false;
    }
    return $default;
}

$DEFAULT_CONFIG = array(
    'script_abs'            => __DIR__ . '/rms_backlog.py',
    'data_dir'              => $LAGINFO_DIR,
    'json_filename'         => 'sofamq_lag.json',
    'conf_filename'         => 'rms_envs.conf.json',
    'python_bin'            => '',
    'auto_refresh_interval' => env_int('SOFAMQ_LAG_AUTO_REFRESH_INTERVAL', 300, 0),
    'trigger_on_load'       => env_bool('SOFAMQ_LAG_TRIGGER_ON_LOAD', true),
    'allow_trigger'         => env_bool('SOFAMQ_LAG_ALLOW_TRIGGER', true),
    'cooldown_seconds'      => env_int('SOFAMQ_LAG_COOLDOWN_SECONDS', 15, 0),
    'rms_timeout'           => env_int('SOFAMQ_LAG_RMS_TIMEOUT', 6, 1),
    'exec_timeout'          => env_int('SOFAMQ_LAG_EXEC_TIMEOUT', 30, 5),
);

// 将服务端刷新策略通过响应头透传给前端页面（无需额外请求）
header('X-Sofamq-Refresh-Interval: ' . $DEFAULT_CONFIG['auto_refresh_interval']);
header('X-Sofamq-Trigger-On-Load: ' . ($DEFAULT_CONFIG['trigger_on_load'] ? '1' : '0'));
header('X-Sofamq-Allow-Trigger: ' . ($DEFAULT_CONFIG['allow_trigger'] ? '1' : '0'));

function respond($payload, $httpStatus = 200) {
    if ($httpStatus !== 200) {
        http_response_code($httpStatus);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function safe_truncate($str, $maxLen) {
    $str = (string) $str;
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($str, 'UTF-8') > $maxLen) {
            return mb_substr($str, 0, $maxLen, 'UTF-8') . '...';
        }
        return $str;
    }
    if (strlen($str) > $maxLen * 3) {
        return substr($str, 0, $maxLen * 3) . '...';
    }
    return $str;
}

function is_safe_json_filename($name) {
    $name = trim((string) $name);
    if ($name === '' || strpos($name, '/') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
        return false;
    }
    return (bool) preg_match('/^[A-Za-z0-9._-]+\.json$/i', $name);
}

function detect_python($configured) {
    $configured = trim((string) $configured);
    if ($configured !== '') {
        return $configured;
    }
    $candidates = array('/usr/bin/python3', '/usr/local/bin/python3', '/opt/homebrew/bin/python3', 'python3');
    foreach ($candidates as $bin) {
        if ($bin === 'python3' || (@is_file($bin) && @is_executable($bin))) {
            return $bin;
        }
    }
    return 'python3';
}

// ==================== 分支 0：返回当前刷新策略配置 ====================
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'])) : '';
if ($action === 'config') {
    respond(array(
        'ok'                    => true,
        'auto_refresh_interval' => $DEFAULT_CONFIG['auto_refresh_interval'],
        'trigger_on_load'       => $DEFAULT_CONFIG['trigger_on_load'],
        'allow_trigger'         => $DEFAULT_CONFIG['allow_trigger'],
        'cooldown_seconds'      => $DEFAULT_CONFIG['cooldown_seconds'],
        'rms_timeout'           => $DEFAULT_CONFIG['rms_timeout'],
        'exec_timeout'          => $DEFAULT_CONFIG['exec_timeout'],
    ));
}

// ==================== 分支 1：读取积压 JSON 数据 ====================
if ($action === 'data' || $action === 'read') {
    $jsonFile = $DEFAULT_CONFIG['json_filename'];
    if (!empty($_GET['file']) && is_string($_GET['file'])) {
        $cand = basename(trim($_GET['file']));
        if (!is_safe_json_filename($cand) || in_array(strtolower($cand), array('rms_envs.conf.json', 'rms_ws_cache.json'), true)) {
            respond(array('ok' => false, 'error' => '非法的 JSON 文件名'), 400);
        }
        $jsonFile = $cand;
    }

    $jsonAbs = rtrim($DEFAULT_CONFIG['data_dir'], '/\\') . '/' . $jsonFile;
    if (!is_file($jsonAbs) || !is_readable($jsonAbs)) {
        respond(array('ok' => false, 'error' => "积压数据文件不存在: {$jsonFile}"), 404);
    }

    $mtime = (int) @filemtime($jsonAbs);
    if ($mtime > 0) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    }
    readfile($jsonAbs);
    exit;
}

// ==================== 分支 2：触发 rms_backlog.py 采集更新 ====================
if (!$DEFAULT_CONFIG['allow_trigger']) {
    respond(array(
        'ok'    => false,
        'error' => '当前环境已通过 SOFAMQ_LAG_ALLOW_TRIGGER=false 关闭在线拉取，仅展示已有 JSON 数据',
    ));
}

@ignore_user_abort(true);
@set_time_limit($DEFAULT_CONFIG['exec_timeout']);

// 读取请求参数（兼容 GET / POST 表单 / POST JSON）
$reqParams = array_merge($_GET, $_POST);
$rawBody = @file_get_contents('php://input');
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = @json_decode($rawBody, true);
    if (is_array($decoded)) {
        $reqParams = array_merge($reqParams, $decoded);
    }
}
$force = !empty($reqParams['force']) && $reqParams['force'] !== '0' && $reqParams['force'] !== 'false';

// 1. 校验 rms_backlog.py
$scriptAbs = @realpath($DEFAULT_CONFIG['script_abs']);
if ($scriptAbs === false || !is_file($scriptAbs)) {
    respond(array('ok' => false, 'error' => '未找到采集脚本 rms_backlog.py'));
}

// 2. 校验数据目录与输出 JSON 路径
$dataDirRaw = $DEFAULT_CONFIG['data_dir'];
if (!is_dir($dataDirRaw)) {
    @mkdir($dataDirRaw, 0775, true);
}
$dataDirAbs = @realpath($dataDirRaw);
if ($dataDirAbs === false || !is_dir($dataDirAbs)) {
    respond(array('ok' => false, 'error' => "数据目录不存在且无法创建: {$dataDirRaw}"));
}

$jsonBase = $DEFAULT_CONFIG['json_filename'];
$jsonAbs = $dataDirAbs . '/' . $jsonBase;
if ((file_exists($jsonAbs) && !is_writable($jsonAbs)) || (!file_exists($jsonAbs) && !is_writable($dataDirAbs))) {
    respond(array(
        'ok'    => false,
        'error' => "PHP 进程对目标路径无写入权限，请在服务器上授权写权限: {$jsonAbs}",
    ));
}

// 3. 校验环境配置文件 rms_envs.conf.json
$confAbs = @realpath($dataDirAbs . '/' . $DEFAULT_CONFIG['conf_filename']);
if ($confAbs === false || !is_file($confAbs)) {
    respond(array('ok' => false, 'error' => "未找到环境配置文件: {$dataDirAbs}/{$DEFAULT_CONFIG['conf_filename']}"));
}

// 4. 加文件互斥锁，防止多客户端并发拉取
$reqEnterTime = time();
$lockPath = rtrim(sys_get_temp_dir(), '/\\') . '/sofamq_lag_' . md5($jsonAbs) . '.lock';
$lockFp = @fopen($lockPath, 'c+');
if ($lockFp) {
    @flock($lockFp, LOCK_EX);
}

clearstatcache(true, $jsonAbs);
if (is_file($jsonAbs)) {
    $mtime = (int) @filemtime($jsonAbs);
    // 若等待锁期间已有其他请求刚刚完成了更新，或处于自动轮询冷却窗口内，直接复用
    if ($mtime >= $reqEnterTime || (!$force && (time() - $mtime) < $DEFAULT_CONFIG['cooldown_seconds'])) {
        if ($lockFp) {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
        respond(array(
            'ok'          => true,
            'skipped'     => true,
            'updated_at'  => date('Y-m-d H:i:s', $mtime),
            'mtime'       => $mtime,
            'output_path' => $jsonAbs,
            'message'     => '复用近期已更新的 JSON 数据',
        ));
    }
}

// 5. 组装并执行 Python 命令（继承完整系统环境变量并强制 UTF-8 编码）
$pythonBin = detect_python($DEFAULT_CONFIG['python_bin']);
$curPath = getenv('PATH');
@putenv('PYTHONIOENCODING=utf-8');
@putenv('PATH=' . ($curPath ? $curPath : '/usr/bin:/bin') . ':/usr/local/bin:/usr/bin:/bin');

$cmdParts = array(
    escapeshellarg($pythonBin),
    escapeshellarg($scriptAbs),
    '-c', escapeshellarg($confAbs),
    '-o', escapeshellarg($jsonAbs),
    '--timeout', escapeshellarg((string) $DEFAULT_CONFIG['rms_timeout']),
);
$cmdLine = implode(' ', $cmdParts);
$envPrefix = 'PYTHONIOENCODING=utf-8 ';

$t0 = microtime(true);
$exitCode = -1;
$stdout = '';
$stderr = '';

$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

if (function_exists('proc_open') && !in_array('proc_open', $disabled, true)) {
    $descriptors = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $proc = @proc_open($cmdLine, $descriptors, $pipes, $dataDirAbs);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
    } else {
        $stderr = 'proc_open 启动失败';
    }
} elseif (function_exists('exec') && !in_array('exec', $disabled, true)) {
    $outLines = array();
    @exec($envPrefix . $cmdLine . ' 2>&1', $outLines, $exitCode);
    $stdout = implode("\n", $outLines);
} elseif (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
    $marker = '__EXIT_CODE__:';
    $rawOut = (string) @shell_exec($envPrefix . $cmdLine . ' 2>&1; echo "' . $marker . '$?"');
    if (preg_match('/' . preg_quote($marker, '/') . '(\d+)\s*$/', $rawOut, $m)) {
        $exitCode = (int) $m[1];
        $stdout = substr($rawOut, 0, -strlen($m[0]));
    } else {
        $stdout = $rawOut;
    }
} else {
    if ($lockFp) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    respond(array(
        'ok'    => false,
        'error' => 'PHP 禁用了 proc_open / exec / shell_exec 函数，请在服务器 php.ini 的 disable_functions 中放行其一',
    ));
}

$durationMs = (int) round((microtime(true) - $t0) * 1000);

if ($lockFp) {
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
}

clearstatcache(true, $jsonAbs);
if ($exitCode !== 0) {
    $errSummary = safe_truncate(trim($stderr !== '' ? $stderr : $stdout), 600);
    respond(array(
        'ok'          => false,
        'exit_code'   => $exitCode,
        'duration_ms' => $durationMs,
        'error'       => $errSummary !== '' ? $errSummary : "rms_backlog.py 执行异常退出 (code={$exitCode})",
    ));
}

$mtime = is_file($jsonAbs) ? (int) @filemtime($jsonAbs) : time();
$warnMsg = trim($stderr);

respond(array(
    'ok'          => true,
    'skipped'     => false,
    'updated_at'  => date('Y-m-d H:i:s', $mtime),
    'mtime'       => $mtime,
    'duration_ms' => $durationMs,
    'output_path' => $jsonAbs,
    'warning'     => $warnMsg !== '' ? safe_truncate($warnMsg, 400) : null,
    'message'     => '拉取成功',
));
