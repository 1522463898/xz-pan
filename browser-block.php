<?php
/**
 * browser-block.php —— 通用「App 内置浏览器拦截」单文件
 * ------------------------------------------------------------------
 * 微信 / QQ / 钉钉 / 支付宝 / 微博 / 百度 / 抖音 / 快手 等内置浏览器访问时，
 * 自动显示「请在浏览器中打开」引导页；普通浏览器直接放行，什么都不影响。
 *
 * ✔ 自动识别域名 / 协议 / 路径（放到任何网站都能用，无需改配置）
 * ✔ 服务端判断，普通访客零额外请求、零闪烁
 * ✔ 手机端：右上角菜单引导 + 尝试自动跳转
 * ✔ PC 端：一键复制链接 + 复制步骤引导
 * ✔ 不拦截 API / 静态资源 / AJAX（可配置）
 *
 * 用法（三选一）：
 *   1) 全站自动拦截（推荐）：在网站根目录建 .user.ini，内容一行
 *        auto_prepend_file = browser-block.php
 *      （把本文件放到同一目录；宝塔/Nginx+FPM 一般都支持，改完等 1~2 分钟生效）
 *   2) 某个页面拦截：在该 PHP 最顶部加
 *        require_once __DIR__ . '/browser-block.php';
 *   3) 当作「默认文档」：把默认文档设为本文件（放在站点根目录）。
 *      非拦截时会自动把控制权交给同目录的 index.php / index.html，
 *      所以普通访客看到的仍是真正的站点首页，不会白屏、不会重定向循环。
 *   调试/临时放行：在地址后加 ?__bb=1
 *
 * 兼容 PHP 7.0+，无任何外部依赖。
 */

/* ======================= 可配置区（可在 include 前用 define 覆盖） ======================= */
if (!defined('BB_ENABLED'))  define('BB_ENABLED', true);   // 总开关
if (!defined('BB_TITLE'))    define('BB_TITLE', '请在浏览器中打开');
if (!defined('BB_SITE_NAME'))define('BB_SITE_NAME', '');   // 留空自动用域名

/** 需要拦截的 App 内置浏览器（正则片段，不区分大小写） */
if (!defined('BB_APPS')) {
    define('BB_APPS', json_encode([
        '微信'   => 'MicroMessenger',
        'QQ'     => '\bQQ/[\d\.]+|\bMQQBrowser/|\bQQBrowser/|TencentTraveler',
        '钉钉'   => 'DingTalk',
        '支付宝' => 'AlipayClient',
        '微博'   => '\bWeibo\b',
        '百度'   => 'baiduboxapp|BaiduApp',
        '抖音'   => '\baweme\b',
        '快手'   => '\bksapp\b',
    ]));
}
/** 这些路径一律放行（API、静态资源、安装包等） */
if (!defined('BB_SKIP')) {
    define('BB_SKIP', json_encode([
        '#/api/#i',
        '#\.php\?act=#i',          // 本项目风格的 JSON API
        '#\.(png|jpe?g|gif|svg|ico|css|js|mjs|map|woff2?|ttf|eot|apk|ipa|zip|rar|7z|gz|mp4|mp3|webm)(\?|$)#i',
    ]));
}
/** 开发者放行参数名 */
if (!defined('BB_BYPASS_KEY')) define('BB_BYPASS_KEY', '__bb');
/** 是否允许在命令行(CLI)环境下也生效。默认否；自动化测试时设为 true */
if (!defined('BB_ALLOW_CLI')) define('BB_ALLOW_CLI', false);
/** PC QQ 的兜底判断：UA 里有 QQ、不是微信、且是桌面系统 */
if (!defined('BB_PC_QQ_FALLBACK')) define('BB_PC_QQ_FALLBACK', true);
/** 「默认文档」模式下真正的站点入口；留空自动找 index.php / index.html / index.htm */
if (!defined('BB_ENTRY')) define('BB_ENTRY', '');
/* ======================================================================================= */

if (!function_exists('bb_current_url')) {
    /** 当前完整 URL（自动识别协议/域名/路径，兼容反代） */
    function bb_current_url() {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
              || (($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '') === 'on')
              || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
        $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
        $uri  = $_SERVER['REQUEST_URI'] ?? '/';
        return ($https ? 'https' : 'http') . '://' . $host . $uri;
    }

    /** 当前站点根（用于显示站点名） */
    function bb_site_name() {
        if (BB_SITE_NAME !== '') return BB_SITE_NAME;
        $h = $_SERVER['HTTP_HOST'] ?? '';
        return $h !== '' ? $h : '本站';
    }

    /** 是否需要拦截 */
    function bb_should_block() {
        if (!empty($GLOBALS['BB_BLOCKED'])) return false;   // 本次请求已拦截过（auto_prepend + 手动 include 时防重复）
        if (!BB_ENABLED || (PHP_SAPI === 'cli' && !BB_ALLOW_CLI)) return false;
        // 开发者放行
        if (isset($_GET[BB_BYPASS_KEY])) return false;
        // AJAX 请求不拦。
        // ⚠️ 注意：安卓手机的微信/QQ 内置浏览器会自动带
        //    X-Requested-With: com.tencent.mm / com.tencent.mobileqq（应用包名），
        //    那不是 AJAX 标记！如果只要"有这个头就放行"，手机上就永远拦不住。
        //    所以这里只放行真正的 XHR（值为 XMLHttpRequest）。
        $xrw = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        if ($xrw !== '' && stripos($xrw, 'xmlhttprequest') !== false) return false;
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (stripos($accept, 'application/json') !== false) return false;
        // 指定路径不拦
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        foreach ((array)json_decode(BB_SKIP, true) as $pat) {
            if ($pat && @preg_match($pat, $uri)) return false;
        }
        // UA 匹配
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if ($ua === '') return false;
        foreach ((array)json_decode(BB_APPS, true) as $name => $pat) {
            if ($pat && @preg_match('#' . $pat . '#i', $ua)) {
                $GLOBALS['BB_APP_NAME'] = $name;
                return true;
            }
        }
        if (BB_PC_QQ_FALLBACK) {
            $isWeChat = stripos($ua, 'MicroMessenger') !== false;
            if (!$isWeChat && stripos($ua, 'QQ') !== false
                && preg_match('/Windows NT|Macintosh|Linux x86_64/i', $ua)
                && !preg_match('/Mobile|Android|iPhone|iPad/i', $ua)) {
                $GLOBALS['BB_APP_NAME'] = 'QQ';
                return true;
            }
        }
        return false;
    }

    /** 是否 PC 端 */
    function bb_is_pc() {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return preg_match('/Windows NT|Macintosh|Linux x86_64/i', $ua)
            && !preg_match('/Mobile|Android|iPhone|iPad/i', $ua);
    }

    /** 渲染引导页并终止 */
    function bb_render() {
        $GLOBALS['BB_BLOCKED'] = true;
        $app     = $GLOBALS['BB_APP_NAME'] ?? '内置浏览器';
        $url     = htmlspecialchars(bb_current_url(), ENT_QUOTES, 'UTF-8');
        $site    = htmlspecialchars(bb_site_name(), ENT_QUOTES, 'UTF-8');
        $title   = htmlspecialchars(BB_TITLE, ENT_QUOTES, 'UTF-8');
        $isPc    = bb_is_pc() ? '1' : '0';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>{$title} · {$site}</title>
<style>
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
body{margin:0;min-height:100vh;font-family:system-ui,-apple-system,"Segoe UI","Microsoft YaHei",sans-serif;
  background:radial-gradient(60% 55% at 15% 8%,#dbe7ff,transparent 60%),radial-gradient(55% 55% at 88% 92%,#ece4ff,transparent 62%),#f2f5fa;
  color:#1b2432;display:flex;align-items:center;justify-content:center;padding:22px}
.card{width:100%;max-width:420px;background:#fff;border-radius:22px;padding:30px 24px;
  box-shadow:0 26px 60px -30px rgba(20,40,90,.45);text-align:center}
.badge{width:64px;height:64px;margin:0 auto 16px;border-radius:20px;display:flex;align-items:center;justify-content:center;
  background:linear-gradient(135deg,#3b6cff,#6d5cff);box-shadow:0 12px 26px -12px rgba(59,108,255,.95)}
.badge svg{width:34px;height:34px;fill:#fff}
h1{font-size:19px;margin:0 0 8px}
.desc{font-size:13.5px;color:#7a8496;margin:0 0 20px;line-height:1.6}
.desc b{color:#3b6cff}
.steps{text-align:left;margin:0 0 18px}
.step{display:flex;gap:12px;align-items:flex-start;padding:11px 0}
.sn{flex-shrink:0;width:24px;height:24px;border-radius:50%;background:#eef4ff;color:#3b6cff;
  font-size:13px;font-weight:700;display:flex;align-items:center;justify-content:center}
.sc h3{font-size:14px;margin:0 0 3px}
.sc p{font-size:12.5px;color:#8a94a6;margin:0;line-height:1.5}
.copy{background:#f6f8fc;border:1px solid #e2e8f3;border-radius:12px;padding:12px;text-align:left;margin-bottom:16px}
.copy .cl{font-size:12px;color:#7a8496;margin-bottom:7px}
.url{font-size:12.5px;color:#33415c;word-break:break-all;background:#fff;border:1px dashed #cbd5e6;
  border-radius:9px;padding:9px 10px;max-height:76px;overflow:auto}
.btn{display:block;width:100%;border:0;cursor:pointer;font-size:15px;font-weight:700;color:#fff;
  background:linear-gradient(135deg,#3b6cff,#6d5cff);border-radius:14px;padding:14px;margin-top:14px;
  box-shadow:0 12px 26px -12px rgba(59,108,255,.95)}
.btn:active{opacity:.85}
.btn2{background:#fff;color:#3b6cff;border:1px solid #c7d7ff;box-shadow:none;font-size:13.5px;padding:11px;margin-top:10px}
.tip{font-size:12px;color:#a9b2c1;margin-top:12px;line-height:1.6}
.ok{color:#16a34a}
.hide{display:none}
</style>
</head>
<body>
<div class="card">
  <div class="badge">
    <svg viewBox="0 0 24 24"><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2zm0 18c-4.4 0-8-3.6-8-8s3.6-8 8-8 8 3.6 8 8-3.6 8-8 8zm-1-13h2v6h-2zm0 8h2v2h-2z"/></svg>
  </div>
  <h1 id="t">{$title}</h1>
  <p class="desc" id="d">检测到您正在使用 <b id="app"></b> 内置浏览器访问 {$site}</p>
  <div class="copy" id="copyBox">
    <div class="cl">📋 复制下方链接，到浏览器打开：</div>
    <div class="url" id="u">{$url}</div>
    <button class="btn btn2" id="copyBtn">📋 复制链接</button>
  </div>
  <div class="steps" id="steps"></div>
  <button class="btn" id="tryBtn">尝试自动打开浏览器</button>
  <button class="btn btn2" id="reloadBtn">我已在浏览器打开，刷新页面</button>
  <div class="tip" id="tip">提示：微信 / QQ 内置浏览器无法正常下载安装包与部分功能，请务必用系统浏览器访问。</div>
</div>
<script>
(function(){
  'use strict';
  var ua = navigator.userAgent || '';
  var isPc = {$isPc} === '1';
  var app  = document.getElementById('app');
  app.textContent = '{$app}';

  var steps;
  if (isPc) {
    steps = [
      ['选中并复制链接','点击上方「复制链接」，或按 Ctrl+L（Mac: Cmd+L）选中地址栏链接后 Ctrl+C'],
      ['打开系统浏览器','Chrome / Edge / Safari 等任意浏览器'],
      ['粘贴并访问','在地址栏 Ctrl+V（Mac: Cmd+V）后回车']
    ];
  } else {
    steps = [
      ['点击右上角菜单','在 {$app} 里点右上角的「···」或「更多」'],
      ['选择「在浏览器打开」','在弹出的菜单里选「在浏览器打开」或「用浏览器打开」'],
      ['完成访问','系统浏览器中可获得完整功能与下载能力']
    ];
  }
  document.getElementById('steps').innerHTML = steps.map(function(s, i){
    return '<div class="step"><div class="sn">' + (i+1) + '</div>' +
           '<div class="sc"><h3>' + s[0] + '</h3><p>' + s[1] + '</p></div></div>';
  }).join('');

  // PC：突出复制区域；手机：默认收起，点击「复制链接」再显示
  var copyBox = document.getElementById('copyBox');
  if (isPc) copyBox.classList.remove('hide');

  document.getElementById('copyBtn').onclick = function () {
    var txt = document.getElementById('u').innerText;
    var btn = this, old = btn.textContent;
    function done(){ btn.textContent = '✅ 已复制！'; setTimeout(function(){ btn.textContent = old; }, 2000); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(txt).then(done).catch(function(){ fb(txt); done(); });
    } else { fb(txt); done(); }
  };
  function fb(t){
    var ta = document.createElement('textarea');
    ta.value = t; ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
  }

  // 尝试自动跳到系统浏览器（安卓 Chrome 的 intent 协议；微信/QQ 可能拦截，失败就用引导）
  document.getElementById('tryBtn').onclick = function () {
    var target = document.getElementById('u').innerText;
    var fallback = encodeURIComponent(target);
    if (/Android/i.test(ua)) {
      location.href = 'intent://' + target.replace(/^https?:\\/\\//,'') +
        '#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=' + fallback + ';end';
      setTimeout(function(){ location.href = 'googlechrome://' + target.replace(/^https?:\\/\\//,''); }, 1200);
    } else if (/iPhone|iPad|iPod/i.test(ua)) {
      location.href = 'safari-' + target.replace(/^https?:\\/\\//,'');
    }
    document.getElementById('tip').innerHTML =
      '<span class="ok">如果手机弹出选择浏览器的提示，请选 Chrome / 系统浏览器。</span><br>没反应也没关系，按上面的步骤手动打开即可。';
  };

  document.getElementById('reloadBtn').onclick = function () {
    var sep = target().indexOf('?') >= 0 ? '&' : '?';
    location.replace(target() + sep + '__bb=1');
  };
  function target(){
    var m = new RegExp('[?&]from=([^&]*)').exec(location.search);
    return m ? decodeURIComponent(m[1]) : location.origin + location.pathname + location.search;
  }

  // PC 显示复制框，手机默认隐藏（避免干扰「右上角」引导）
  if (!isPc) {
    copyBox.classList.add('hide');
    document.getElementById('reloadBtn').classList.add('hide');
  }
})();
</script>
</body>
</html>
HTML;
    }
}

/* ============================ 执行 ============================ */
// 不要缓存：否则「先访问过、后部署拦截」的用户会一直看到缓存的旧页面，
// 而且内置浏览器/CDN 的旧缓存会让「部署了却不生效」的排查变得极其困难。
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

if (bb_should_block()) {
    bb_render();
    exit;
}

/* ---------- 非拦截场景 ----------
 * A) URL 里直接写了本文件名（如 /browser-block.php）→ 302 回所在目录，避免白屏。
 * B) 本文件被设置为站点「默认文档」（访问 / 时 SCRIPT_NAME 就是本文件）
 *    → 把控制权交给同目录真正的站点入口（index.php / index.html / index.htm）。
 *    ⚠️ 这里绝不能用 302 跳回 "/" —— 默认文档还是本文件，会造成重定向循环
 *       （ERR_TOO_MANY_REDIRECTS）。
 * C) 以上都不满足 → 输出一句使用说明，绝不白屏。
 */
$self = basename(__FILE__);
$uri  = $_SERVER['REQUEST_URI'] ?? '';

if (strpos($uri, $self) !== false) {
    // A) 用户直接访问了本文件的 URL
    $base = preg_replace('#/[^/]*$#', '/', $_SERVER['SCRIPT_NAME'] ?? '/');
    header('Location: ' . $base, true, 302);
    exit;
}

if (isset($_SERVER['SCRIPT_NAME']) && basename($_SERVER['SCRIPT_NAME']) === $self) {
    // B) 被当作默认文档运行：转交给真正的站点入口
    $candidates = BB_ENTRY !== '' ? [BB_ENTRY] : ['index.php', 'index.html', 'index.htm'];
    foreach ($candidates as $entry) {
        if (is_file(__DIR__ . '/' . $entry)) {
            // 让入口脚本认为自己是当前脚本（它内部用 SCRIPT_NAME 算路径才不会错）
            $_SERVER['SCRIPT_NAME'] = '/' . $entry;
            $_SERVER['PHP_SELF']    = '/' . $entry;
            require __DIR__ . '/' . $entry;
            exit;
        }
    }
    // C) 同目录连 index 都没有 → 给一句说明（好过白屏）
    header('Content-Type: text/html; charset=utf-8');
    echo '<p style="font-family:system-ui,\'Microsoft YaHei\',sans-serif;padding:26px;line-height:1.9">'
        . 'browser-block.php 是「App 内置浏览器拦截」组件，不能单独作为网站首页使用。<br>'
        . '请把真正的站点首页（index.php / index.html）放到同目录，'
        . '或在需要拦截的页面顶部 <code>require_once __DIR__ . \'/browser-block.php\';</code>。</p>';
    exit;
}
/* 普通浏览器 / API / 静态资源：什么都不做，继续原页面 */
