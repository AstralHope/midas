<?php
require_once __DIR__ . '/auth.php';
checkAuth();

/**
 * 自动读取 Git 信息，格式化为：{最新tag}_{短commitID}({最后一次commit日期YYYYMMDD})
 * 优先使用 git CLI；容器内无 git 命令时直接通过纯 PHP 解析 .git 目录（只读）
 */
function getAppGitVersion($fallback = 'v1.7.2(20261210)') {
    $repoDir = dirname(__DIR__);
    $gitDir = $repoDir . '/.git';
    if (!is_dir($gitDir)) {
        return $fallback;
    }

    $tag = '';
    $commit = '';
    $commitDate = '';

    // 1. 优先尝试 git 命令（若宿主机/容器安装了 git）
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
        $safeRepo = escapeshellarg($repoDir);
        $logOut = trim((string) @shell_exec("git -C {$safeRepo} log -1 --format=\"%h %cd\" --date=format:\"%Y%m%d\" 2>/dev/null"));
        if ($logOut !== '' && preg_match('/^([0-9a-f]{7,12})\s+(\d{8})$/i', $logOut, $m)) {
            $commit = $m[1];
            $commitDate = $m[2];
        }
        $tagOut = trim((string) @shell_exec("git -C {$safeRepo} describe --tags --abbrev=0 2>/dev/null"));
        if ($tagOut === '') {
            $tagOut = trim((string) @shell_exec("git -C {$safeRepo} tag --sort=-v:refname 2>/dev/null | head -n 1"));
        }
        if ($tagOut !== '') {
            $tag = $tagOut;
        }
    }

    // 2. 纯 PHP 解析 .git（兼容 Alpine PHP 容器无 git 命令的场景）
    if ($commit === '' || $commitDate === '' || $tag === '') {
        // 2.1 解析 HEAD 指向的完整 commit SHA
        $fullSha = '';
        $headFile = $gitDir . '/HEAD';
        if (is_file($headFile)) {
            $headContent = trim((string) @file_get_contents($headFile));
            if (strpos($headContent, 'ref: ') === 0) {
                $refRel = trim(substr($headContent, 5));
                $refFile = $gitDir . '/' . $refRel;
                if (is_file($refFile)) {
                    $fullSha = trim((string) @file_get_contents($refFile));
                } elseif (is_file($gitDir . '/packed-refs')) {
                    $lines = @file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                    if (is_array($lines)) {
                        foreach ($lines as $line) {
                            if ($line[0] === '#' || $line[0] === '^') continue;
                            $parts = preg_split('/\s+/', trim($line), 2);
                            if (count($parts) === 2 && $parts[1] === $refRel) {
                                $fullSha = $parts[0];
                                break;
                            }
                        }
                    }
                }
            } elseif (preg_match('/^[0-9a-f]{40}$/i', $headContent)) {
                $fullSha = $headContent;
            }
        }

        if ($commit === '' && preg_match('/^[0-9a-f]{7,40}$/i', $fullSha)) {
            $commit = substr($fullSha, 0, 7);
        }

        // 2.2 解析最后一次 commit 日期（优先解压缩松散 commit 对象，回退读取 logs/HEAD）
        if ($commitDate === '' && strlen($fullSha) === 40 && function_exists('gzuncompress')) {
            $objFile = $gitDir . '/objects/' . substr($fullSha, 0, 2) . '/' . substr($fullSha, 2);
            if (is_file($objFile)) {
                $rawObj = @gzuncompress((string) @file_get_contents($objFile));
                if (is_string($rawObj) && preg_match('/^committer .+ (\d{9,12}) [+-]\d{4}$/m', $rawObj, $m)) {
                    $commitDate = date('Ymd', (int) $m[1]);
                }
            }
        }
        if ($commitDate === '' && is_file($gitDir . '/logs/HEAD')) {
            $logLines = @file($gitDir . '/logs/HEAD', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($logLines) && !empty($logLines)) {
                $lastLine = end($logLines);
                if (preg_match('/(\d{9,12})\s+[+-]\d{4}\t/', $lastLine, $m)) {
                    $commitDate = date('Ymd', (int) $m[1]);
                }
            }
        }

        // 2.3 解析最新 tag（合并 refs/tags 与 packed-refs，按版本号降序取最新）
        if ($tag === '') {
            $tags = array();
            $tagsDir = $gitDir . '/refs/tags';
            if (is_dir($tagsDir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tagsDir, FilesystemIterator::SKIP_DOTS));
                $prefixLen = strlen($tagsDir) + 1;
                foreach ($it as $fileInfo) {
                    if ($fileInfo->isFile()) {
                        $tags[] = str_replace('\\', '/', substr($fileInfo->getPathname(), $prefixLen));
                    }
                }
            }
            if (is_file($gitDir . '/packed-refs')) {
                $lines = @file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        if ($line[0] === '#' || $line[0] === '^') continue;
                        $parts = preg_split('/\s+/', trim($line), 2);
                        if (count($parts) === 2 && strpos($parts[1], 'refs/tags/') === 0) {
                            $tags[] = substr($parts[1], 10);
                        }
                    }
                }
            }
            if (!empty($tags)) {
                $tags = array_values(array_unique($tags));
                usort($tags, function ($a, $b) {
                    return version_compare(ltrim($b, 'vV'), ltrim($a, 'vV'));
                });
                $tag = $tags[0];
            }
        }
    }

    if ($tag === '' && $commit === '') {
        return $fallback;
    }
    $verPart = ($tag !== '' && $commit !== '') ? "{$tag}_{$commit}" : ($tag !== '' ? $tag : $commit);
    return $commitDate !== '' ? "{$verPart}({$commitDate})" : $verPart;
}

$appVersion = getAppGitVersion();

/**
 * 获取头像路径：优先 images/avatar.gif，不存在时依次降级为 avatar.png、avatar.jpg，最后兜底 3.jpg
 */
function getAvatarSrc() {
    $candidates = array(
        'images/avatar.gif',
        'images/avatar.png',
        'images/avatar.jpg',
        'images/3.jpg',
    );
    foreach ($candidates as $path) {
        if (is_file(__DIR__ . '/' . $path)) {
            return $path;
        }
    }
    return 'images/avatar.gif';
}

$avatarSrc = getAvatarSrc();
?>
<!DOCTYPE html>
<html lang="zh-CN">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Cache-Control" content="max-age=3600">
    <title>MIDAS--Middleware Integrated Diagnostic Analysis System</title>
    <link rel="icon" href="images/favicon.ico" type="image/x-icon">
    <link rel="shortcut icon" href="images/favicon.ico" type="image/x-icon">
    <link rel="stylesheet" href="js/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="css/reset.css">
    <link rel="stylesheet" href="css/iconfont.css">
    <link rel="stylesheet" href="css/main.css">
    <script src="js/jquery-1.12.4.min.js"></script>
</head>

<body>
    <div class="sider">
        <a href="#" class="logo"><img src="images/logo04.png" alt="logo"></a>
        <div class="user_info">
            <img src="<?php echo htmlspecialchars($avatarSrc); ?>" alt="person">
            <span>欢迎&nbsp;&nbsp;<?php echo htmlspecialchars($_SESSION['auth_user'] ?? '中间件'); ?></span>
            <b>管理员</b>
        </div>
        <div class="menu">
            <div class="level01 active"><a href="欢迎使用MIDAS beta.html" target="main_frame"><i class="iconfont icon-yidiandiantubiao04"></i><span>首页</span></a></div>
            <div class="level01"><a href="#"><i><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z"/></svg></i><span>云上信息</span><b
                        class="iconfont icon-arrowdownl"></b></a></div>
            <ul class="level02">
                <li>
                    <form action="findMatchingFilesfornode.php" method="POST" target="main_frame">
                        <input type="hidden" name="directory" value="/data/deskecc/ack/index/">
                        <input type="hidden" name="pattern" value="/.*nodes_info\.csv$/">
                        <button type="submit" style="background:none; border:none; cursor:pointer;">
                            <i class="iconfont icon-previewright"></i><span>节点pod信息</span>
                        </button>
                    </form>
                </li>
                <li>
                    <form action="findMatchingFiles.php" method="POST" target="main_frame">
                        <input type="hidden" name="directory" value="/data/deskecc/ack/index/">
                        <input type="hidden" name="pattern" value="/.*cluster_info\.csv$/">
                        <button type="submit" style="background:none; border:none; cursor:pointer;">
                            <i class="iconfont icon-previewright"></i><span>ACK集群信息</span>
                        </button>
                    </form>
                </li>
                <li><a href="sofamq_lag.html" target="main_frame"><i class="iconfont icon-previewright"></i><span>SOFAMQ积压信息</span></a></li>
                <li>
                    <form action="findMatchingFilesforsofamq.php" method="POST" target="main_frame">
                        <input type="hidden" name="directory" value="/data/deskecc/sofamq/clusterinfo">
                        <!-- <input type="hidden" name="pattern" value="\\.\\.sofamqinfo\\.\\."> -->
                        <button type="submit" style="background:none; border:none; cursor:pointer;">
                            <i class="iconfont icon-previewright"></i><span>SOFAMQ集群信息</span>
                        </button>
                    </form>
                </li>
                <!-- <li><a  href="开发中，敬请期待....html" target="main_frame"><i class="iconfont icon-previewright"></i><span>SOFAMQ信息</span></a></li> -->
            </ul>
            <div class="level01"><a href="#"><i><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><circle cx="7" cy="7" r="1" fill="currentColor" stroke="none"/><circle cx="7" cy="17" r="1" fill="currentColor" stroke="none"/></svg></i><span>云下信息</span><b
                        class="iconfont icon-arrowdownl"></b></a></div>
            <ul class="level02">
                <li>
                    <form action="display_csv_new.php" method="POST" target="main_frame">
                        <input type="hidden" name="file" value="/data/deskecc/nginx/Nginx.csv">
                        <input type="hidden" name="function" value="makeLinkforNginx">
                        <input type="hidden" name="columnIndex" value="3">
                        <button type="submit" style="background:none; border:none; cursor:pointer;">
                            <i class="iconfont icon-previewright"></i><span>Nginx信息</span>
                        </button>
                    </form>
                </li>
                <li>
                    <form action="display_csv_new.php" method="POST" target="main_frame">
                        <button type="submit" style="background:none; border:none; cursor:pointer;">
                        <input type="hidden" name="file" value="/data/deskecc/tomcat/Tomcat.csv">
                            <i class="iconfont icon-previewright"></i><span>Tomcat信息</span>
                        </button>
                    </form>
                </li>
            </ul>

            <div class="level01"><a href="#"><i><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 12l-8.5 8.5a2.12 2.12 0 1 1-3-3L12 9"/><path d="M17.64 15L22 10.64"/><path d="M20.91 11.7l-1.25-1.25c-.6-.6-.93-1.4-.93-2.25v-.86L16.01 4.6a5.56 5.56 0 0 0-3.94-1.64H9l.92.82A6.18 6.18 0 0 1 12 8.4v1.56l2 2h2.47l2.26 1.91"/></svg></i><span>小工具</span><b
                        class="iconfont icon-arrowdownl"></b></a></div>
            <ul class="level02">
                <!-- <li><a href="vpcinfo.php" target="main_frame"><i class="iconfont icon-search"></i><span>网段搜索</span></a></li> -->
                <li><a href="searchVSW.php" target="main_frame"><i class="iconfont icon-search"></i><span>VSW网段匹配</span></a></li>
                <li><a href="view_repository.php" target="main_frame"><i class="iconfont icon-search"></i><span>介质源速览</span></a></li>
                <li><a href="./jstack-review/index.html" target="_blank"><i class="iconfont icon-system1"></i><span>JavaCore(线程栈)</span></a></li>
                <li><a href="./jifa/" target="_blank"><i class="iconfont icon-system1"></i><span>Jifa(堆内存分析)</span></a></li>
            </ul>

            <!-- <div class="level01"><a href="searchIP.html" target="main_frame"><i class="iconfont icon-comment"></i><span>小工具</span></a></div> -->
            <div class="level01"><a  href="user.html" target="main_frame"><i class="iconfont icon-user"></i><span>用户中心</span></a></div>
        </div>
        <div class="version"><?php echo htmlspecialchars($appVersion); ?></div>
    </div>

    <div class="header_bar">        
        <!-- <form class="search_form">
            <input type="text" placeholder="早期版本，侧边和顶部按钮用不了，别点了">
            <i class="iconfont icon-search"></i>
        </form> -->
        <div class="user_center_link">
            <!-- <a href="http://53.192.92.79:8088/status" onclick="setMenu(3,0)" target="_blank">Nginx-vts</a> -->
            <a id="vtsStatusLink" href="#" onclick="setMenu(3,0)" target="_blank">Nginx-vts</a>
            <a href="user.html" onclick="setMenu(3,0)" target="main_frame">个人中心</a>
            <img src="<?php echo htmlspecialchars($avatarSrc); ?>" alt="person">
            <a href="logout.php"><i class="iconfont icon-tuichu"></i> 退出</a>
        </div>
    </div>

    <div class="main" id="main_body">
        <iframe src="欢迎使用MIDAS beta.html" frameborder="0" id="main_frame" name="main_frame" scrolling="auto"></iframe>
    </div>
    <div>
        加载中...
    </div>

    <script>
        var $level01 = $('.level01');
        var $subli = $('.level02 li')
        $level01.click(function(){
            $level01.not($(this)).removeClass('active');
            $(this).addClass('active');

            if($(this).next().hasClass('level02')){
                $(this).next().slideToggle();
                $(this).find('b').toggleClass('rotate0');
            }else{
                $subli.removeClass('active'); 
            }
        })

        $subli.click(function(){
            $subli.not($(this)).removeClass('active');
            $(this).addClass('active');

            if(!$(this).parent().prev().hasClass('active')){
                $level01.removeClass('active');
                $(this).parent().prev().addClass('active');
            }
        })

        function resizeFrame(){
            var frame_w = $('#main_body').outerWidth();
			var frame_h = $('#main_body').outerHeight();
			$('#main_frame').css({'width':frame_w,'height':frame_h});
        }

        resizeFrame();

        $(window).resize(function(){
            resizeFrame();
        })

        function setMenu(m,n){
           $level01.eq(m).addClass('active').siblings().not('.level02').removeClass('active');
           if(m!=1){              
              $('.level02').slideUp(); 
           }else{
              $('.level02').slideDown();
              $('.level02').children().eq(n).addClass('active').siblings().removeClass('active');
           }
        }

        function setDynamicPortLink(elementId, targetPort, targetPath) {
            const linkElement = document.getElementById(elementId);

            if (!linkElement) {
                console.error(`Error: Element with ID "${elementId}" not found.`);
                return;
            }

            // 1. 获取当前页面的协议 (http: 或 https:)
            const protocol = window.location.protocol; 
    
            // 2. 获取当前页面的主机名 (例如: example.com, localhost, 192.168.1.1)
            const hostname = window.location.hostname; 

            // 3. 构造完整的目标 URL
            const targetUrl = `${protocol}//${hostname}:${targetPort}${targetPath}`;

            // 4. 设置链接的 href 属性
            linkElement.href = targetUrl;
        }

        // 确保在 DOM 完全加载后再调用函数
        document.addEventListener('DOMContentLoaded', function() {
            setDynamicPortLink('vtsStatusLink', 19913, '/nginx_status');
        });

    </script>

</body>
</html>
