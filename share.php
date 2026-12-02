<?php
require_once __DIR__ . '/browser-block.php';

/**
 * 公开分享页：share.php?t=令牌  （文件夹分享可带 &file=相对路径 进入子目录）
 * 支持访问密码与过期时间；路径严格限制在分享范围内，防止越权。
 *
 * 注意：不信任数据库里的 is_dir 字段，运行时用 WebDAV::stat() 判定真实类型，
 *       这样历史遗留（is_dir 记录错误）的分享也能正常打开。
 * 样式：TailwindCSS + Font Awesome（本地自托管）
 */
require_once __DIR__ . '/inc/core.php';

// 任何未捕获异常都不要白屏，给一段可读的信息（也便于把内容发给管理员排查）
set_exception_handler(function ($e) {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8', true, 500);
    echo '<div style="font:14px/1.7 system-ui,\'Microsoft YaHei\';padding:24px;background:#fff5f5;color:#c0392b">'
        . '<b>分享页出错</b><br>' . htmlspecialchars($e->getMessage()) . '<br><br>'
        . '<span style="color:#999">' . htmlspecialchars($e->getFile() . ':' . $e->getLine()) . '</span></div>';
    exit;
});

$siteName = htmlspecialchars((string)cfg('site_name', SITE_NAME));

// 只有 inline 为真值时才内联预览，否则一律走下载（附件）
$wantInline = isset($_GET['inline']) && !in_array((string)$_GET['inline'], ['0', '', 'false'], true);

/** 统一的提示页（缺令牌 / 不存在 / 过期 / 需要密码） */
function share_notice($title, $desc, $icon = 'fa-lock', $extra = '')
{
    $site = htmlspecialchars((string)cfg('site_name', SITE_NAME));
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<link rel="icon" type="image/png" href="assets/favicon.png">'
        . '<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">'
        . '<title>' . htmlspecialchars($title) . ' · ' . $site . '</title>'
        . ''
        . '<link rel="stylesheet" href="assets/vendor/tailwind.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">'
        . '</head><body class="font-sans bg-slate-100 text-slate-800 antialiased">'
        . '<div class="min-h-screen flex items-center justify-center p-5" style="background:'
        . 'radial-gradient(60% 60% at 15% 10%,#dbe7ff,transparent 60%),'
        . 'radial-gradient(55% 55% at 88% 88%,#ece4ff,transparent 60%),#f2f5fa">'
        . '<div class="w-[380px] max-w-[94vw] bg-white rounded-3xl px-8 py-8 text-center '
        . 'shadow-[0_24px_60px_-28px_rgba(20,40,90,.45)] ring-1 ring-slate-100">'
        . '<div class="w-14 h-14 mx-auto mb-3.5 rounded-2xl flex items-center justify-center text-2xl '
        . 'bg-gradient-to-br from-brand-50 to-purple-50 text-brand-500">'
        . '<i class="fa-solid ' . $icon . '"></i></div>'
        . '<h1 class="m-0 mb-2 text-[17px] font-bold">' . htmlspecialchars($title) . '</h1>'
        . '<p class="m-0 text-[13.5px] leading-relaxed text-slate-500">' . $desc . '</p>'
        . $extra
        . '</div></div></body></html>';
    exit;
}

$token = trim($_GET['t'] ?? '');
if ($token === '') share_notice('缺少分享令牌', '链接不完整，请向分享者索取完整链接。', 'fa-link-slash');

/* ---------------- 诊断模式 ----------------
   打开 share.php?t=你的令牌&debug=1 ，会输出一段纯文本诊断信息。
   分享打不开时把这段内容发给管理员，能直接看出卡在哪一步。 */
if (isset($_GET['debug'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "===== 网盘分享诊断 =====\n";
    echo "时间        : " . date('Y-m-d H:i:s') . "\n";
    echo "PHP 版本    : " . PHP_VERSION . "\n";
    echo "脚本路径    : " . ($_SERVER['SCRIPT_NAME'] ?? '?') . "\n";
    echo "访问域名    : " . ($_SERVER['HTTP_HOST'] ?? '?') . "\n";
    echo "curl 扩展   : " . (function_exists('curl_init') ? '可用' : '★缺失') . "\n";
    echo "mysqli 扩展 : " . (class_exists('mysqli') ? '可用' : '★缺失') . "\n";
    echo "数据库连接  : " . (empty($GLOBALS['DB_OK']) ? '★失败' : '正常') . "\n";
    echo "全局 WebDAV : " . cfg('ol_url', OL_URL) . "\n";
    echo "令牌        : {$token}\n\n";

    if (empty($GLOBALS['DB_OK'])) {
        echo "数据库没连上，后面无法继续。请检查 config.php 的 DB_* 配置。\n";
        exit;
    }

    $s = db()->prepare("SELECT * FROM shares WHERE token=?");
    $s->bind_param('s', $token);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    echo "shares 记录 : " . ($row ? '找到' : '★未找到（这条分享不在数据库里）') . "\n";
    if (!$row) exit;

    echo "  user_id   : {$row['user_id']}\n";
    echo "  path      : " . var_export($row['path'], true) . "\n";
    echo "  is_dir    : {$row['is_dir']}\n";
    echo "  expire    : " . var_export($row['expire'], true) . "\n";
    echo "  有密码    : " . (($row['password'] !== null && $row['password'] !== '') ? '是' : '否') . "\n";

    $o = db()->prepare("SELECT username, storage_id, storages_used FROM users WHERE id=?");
    $o->bind_param('i', $row['user_id']);
    $o->execute();
    $or = $o->get_result()->fetch_assoc();
    echo "  拥有者    : " . ($or ? $or['username'] : '★账号不存在') . "\n";
    if (!$or) exit;

    // 分享内容可能分布在拥有者的任一存储上，逐个尝试
    $uFake = ['id' => (int)$row['user_id'], 'username' => $or['username'],
              'storage_id' => (int)($or['storage_id'] ?? 0), 'storages_used' => (string)($or['storages_used'] ?? '')];
    $stoList = user_storages($uFake);
    echo "  存储列表  : " . (count($stoList)
        ? implode('、', array_map(fn($x) => $x['name'] . '（挂载:' . $x['root'] . '）', $stoList))
        : '★无（该用户没有可用存储）') . "\n\n";
    if (!$stoList) exit;

    $sharePath = trim((string)$row['path'], '/');
    $found = null;
    foreach ($stoList as $sto) {
        $davT = storage_dav($sto);
        $baseT = rtrim(storage_user_root($sto, $or['username']) . $sharePath, '/');
        echo "尝试存储「{$sto['name']}」\n";
        echo "  路径       : {$baseT}\n";
        echo "  WebDAV URL : " . $davT->full($baseT) . "\n";
        $stT = $davT->stat($baseT);
        if ($stT) {
            echo "  stat 结果  : 成功  isDir=" . var_export($stT['isDir'], true) . "  size={$stT['size']}\n";
            $found = ['name' => $sto['name'], 'st' => $stT];
            break;
        }
        echo "  stat 结果  : ★失败  dav错误: " . ($davT->lastError !== '' ? $davT->lastError : '(无)') . "\n";
    }
    if ($found) {
        echo "\n→ 分享可以正常打开（所在存储：{$found['name']}）。若浏览器仍打不开，问题在服务器/网络层。\n";
    } else {
        echo "\n→ 所有存储上都找不到该路径。通常是：文件已被移动/删除、挂载名配错、或 OpenList 账号密码变了。\n";
    }
    exit;
}

// 数据库可用性检查放在诊断模式之后，这样 ?debug=1 也能诊断「数据库连不上」
if (empty($GLOBALS['DB_OK'])) {
    share_notice('服务暂时不可用', '数据库未连接，请稍后再试。', 'fa-triangle-exclamation');
}

$stmt = db()->prepare("SELECT * FROM shares WHERE token=?");
$stmt->bind_param('s', $token);
$stmt->execute();
$share = $stmt->get_result()->fetch_assoc();
if (!$share) {
    share_notice('分享不存在', '该分享已被删除，或链接有误。'
        . '<br><span style="color:#b8c0cc;font-size:12px">令牌：' . htmlspecialchars($token) . '</span>'
        . '<br><span style="color:#b8c0cc;font-size:12px">在链接末尾加上 &amp;debug=1 可查看详细诊断</span>',
        'fa-circle-question');
}
if ($share['expire'] && strtotime($share['expire']) < time()) {
    share_notice('分享已过期', '分享有效期至 ' . htmlspecialchars($share['expire']) . '，如需继续访问请联系分享者。', 'fa-clock');
}

// ---------------- 密码校验 ----------------
$needPw = !empty($share['password']);
$okPw = false;
$pwErr = '';
if ($needPw) {
    if (($_SESSION['share_' . $token] ?? '') === '1') {
        $okPw = true;
    }
    if (!$okPw && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['pwd'] ?? '') === $share['password']) {
            $_SESSION['share_' . $token] = '1';
            $okPw = true;
        } else {
            $pwErr = '密码错误，请重试';
        }
    }
}
if ($needPw && !$okPw) {
    share_notice(
        '该分享需要密码',
        '请输入分享者提供的访问密码。',
        'fa-key',
        '<form method="post" class="mt-5 text-left">'
        . '<input name="pwd" type="password" placeholder="请输入访问密码" autofocus required '
        . 'class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none '
        . 'focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">'
        . '<button class="w-full mt-3 py-2.5 rounded-xl border-0 text-white text-[14.5px] font-bold cursor-pointer '
        . 'bg-gradient-to-br from-brand-500 to-accent-500 hover:brightness-105 transition">'
        . '<i class="fa-solid fa-unlock mr-1.5"></i>进入</button>'
        . ($pwErr ? '<p class="text-red-500 text-[13px] mt-2.5 mb-0">' . htmlspecialchars($pwErr) . '</p>' : '')
        . '</form>'
    );
}

// ---------------- 路径解析 ----------------
$owner = db()->prepare("SELECT username, storage_id, storages_used FROM users WHERE id=?");
$owner->bind_param('i', $share['user_id']);
$owner->execute();
$ownerRow = $owner->get_result()->fetch_assoc();
if (!$ownerRow) share_notice('分享不可用', '分享者账号已不存在。', 'fa-user-slash');

$oun = $ownerRow['username'];
$sharePath = trim((string)$share['path'], '/');
// 分享内容可能存在于分享者的任一存储上（存储满了会自动切换），逐个存储查找
$uFake = ['id' => (int)$share['user_id'], 'username' => $oun,
          'storage_id' => (int)($ownerRow['storage_id'] ?? 0), 'storages_used' => (string)($ownerRow['storages_used'] ?? '')];
$dav = null; $root = ''; $stRoot = null;
foreach (user_storages($uFake) as $sto) {
    $d2 = storage_dav($sto);
    $r2 = storage_user_root($sto, $oun);
    $st2 = $d2->stat(rtrim($r2 . $sharePath, '/'));
    if ($st2) { $dav = $d2; $root = $r2; $stRoot = $st2; break; }
}
if (!$dav) share_notice('内容已不存在', '分享的文件或文件夹可能已被移动或删除。', 'fa-box-open');

$base = rtrim($root . $sharePath, '/');

// 分享的是「文件」→ 直接输出
if (empty($stRoot['isDir'])) {
    $dav->stream($base, $wantInline, basename($base));
}

// ---------------- 分享的是「文件夹」→ 浏览 ----------------
$fileRel = safe_rel($_GET['file'] ?? '');
if ($fileRel === false) share_notice('非法路径', '访问地址不正确。', 'fa-ban');
$fileRel = trim($fileRel, '/');

$target = $fileRel === '' ? $base : $base . '/' . $fileRel;
// 越权防护：解析后必须仍位于 base 之内
if (strpos(rtrim($target, '/') . '/', rtrim($base, '/') . '/') !== 0) {
    share_notice('越权访问', '只能访问该分享范围内的内容。', 'fa-ban');
}

$stTarget = $dav->stat($target);
if (!$stTarget) share_notice('内容不存在', '该文件或文件夹可能已被移动或删除。', 'fa-box-open');

// 点到了文件 → 直接输出
if (empty($stTarget['isDir'])) {
    $dav->stream($target, $wantInline, basename($target));
}

// 列目录
$items = $dav->propfind($target, 1)['items'] ?? [];
usort($items, fn($a, $b) => ($b['isDir'] <=> $a['isDir']) ?: strcmp($a['name'], $b['name']));

// 面包屑
$segs = $fileRel === '' ? [] : array_values(array_filter(explode('/', $fileRel), 'strlen'));
$crumbs = [['name' => $sharePath !== '' ? basename($sharePath) : '分享内容', 'rel' => '']];
foreach ($segs as $i => $s) {
    $crumbs[] = ['name' => $s, 'rel' => implode('/', array_slice($segs, 0, $i + 1))];
}
$parentRel = count($segs) > 0 ? implode('/', array_slice($segs, 0, -1)) : null;

$totalDir = 0; $totalFile = 0; $totalSize = 0;
foreach ($items as $it) {
    if ($it['isDir']) $totalDir++; else { $totalFile++; $totalSize += $it['size']; }
}
function _fmt($b) {
    $b = (float)$b; $u = ['B', 'KB', 'MB', 'GB', 'TB']; $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return round($b, 2) . ' ' . $u[$i];
}
/** Font Awesome 文件类型图标 + 颜色 */
function _icon($name, $isDir) {
    if ($isDir) return ['fa-folder', 'text-amber-400'];
    $map = [
        'png'=>['fa-file-image','text-emerald-500'],'jpg'=>['fa-file-image','text-emerald-500'],
        'jpeg'=>['fa-file-image','text-emerald-500'],'gif'=>['fa-file-image','text-emerald-500'],
        'webp'=>['fa-file-image','text-emerald-500'],'bmp'=>['fa-file-image','text-emerald-500'],
        'svg'=>['fa-file-image','text-emerald-500'],
        'mp4'=>['fa-file-video','text-rose-500'],'webm'=>['fa-file-video','text-rose-500'],
        'mov'=>['fa-file-video','text-rose-500'],'mkv'=>['fa-file-video','text-rose-500'],
        'mp3'=>['fa-file-audio','text-amber-500'],'wav'=>['fa-file-audio','text-amber-500'],
        'ogg'=>['fa-file-audio','text-amber-500'],
        'pdf'=>['fa-file-pdf','text-red-500'],
        'doc'=>['fa-file-word','text-blue-500'],'docx'=>['fa-file-word','text-blue-500'],
        'xls'=>['fa-file-excel','text-green-600'],'xlsx'=>['fa-file-excel','text-green-600'],
        'csv'=>['fa-file-csv','text-green-600'],
        'ppt'=>['fa-file-powerpoint','text-orange-500'],'pptx'=>['fa-file-powerpoint','text-orange-500'],
        'zip'=>['fa-file-zipper','text-violet-500'],'rar'=>['fa-file-zipper','text-violet-500'],
        '7z'=>['fa-file-zipper','text-violet-500'],
        'js'=>['fa-file-code','text-sky-500'],'css'=>['fa-file-code','text-sky-500'],
        'html'=>['fa-file-code','text-sky-500'],'json'=>['fa-file-code','text-sky-500'],
        'txt'=>['fa-file-lines','text-slate-500'],'md'=>['fa-file-lines','text-slate-500'],
        'log'=>['fa-file-lines','text-slate-500'],
    ];
    $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return $map[$e] ?? ['fa-file', 'text-slate-400'];
}
function _canPrev($name) {
    $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return in_array($e, ['png','jpg','jpeg','gif','webp','bmp','svg','mp4','webm','mov','mkv',
        'mp3','wav','ogg','pdf','txt','md','json','js','css','html','log','csv','xml','yml','yaml'], true);
}
function _q($t, $rel) {
    return 'share.php?t=' . urlencode($t) . ($rel !== '' ? '&file=' . urlencode($rel) : '');
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<title>文件分享 · <?= $siteName ?></title>
<link rel="stylesheet" href="assets/vendor/tailwind.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
<style>
  .thin::-webkit-scrollbar{width:8px;height:8px}
  .thin::-webkit-scrollbar-thumb{background:rgba(120,135,165,.35);border-radius:8px}
</style>
</head>
<body class="font-sans text-slate-800 antialiased min-h-screen"
      style="background:radial-gradient(60% 55% at 12% 6%,#dbe7ff,transparent 62%),radial-gradient(55% 55% at 90% 92%,#ece4ff,transparent 62%),#f2f5fa">

<header class="sticky top-0 z-10 flex items-center gap-3 px-5 py-3.5 bg-white/85 backdrop-blur-md border-b border-slate-200">
  <img src="assets/logo.png" alt="" class="w-8.5  rounded-[10px] object-cover shadow-[0_8px_18px_-8px_rgba(59,108,255,.9)]"
       style="width:34px;height:34px">
  <span class="font-extrabold text-base"><?= $siteName ?></span>
  <span class="ml-1 px-2.5 py-0.5 rounded-full bg-brand-50 text-brand-500 text-[11.5px] font-semibold">
    <i class="fa-solid fa-share-nodes"></i> 文件分享</span>
  <span class="flex-1"></span>
  <span class="hidden sm:inline text-[12.5px] text-slate-400">安全分享 · 直连网盘</span>
</header>

<div class="max-w-[880px] mx-auto px-4 pt-5 pb-12">
  <div class="bg-white ring-1 ring-slate-200 rounded-2xl overflow-hidden shadow-[0_22px_55px_-34px_rgba(20,40,90,.55)]">

    <div class="px-5.5  border-b border-slate-100" style="padding:18px 22px 14px">
      <h1 class="m-0 mb-1.5 text-[17px] font-bold break-all flex items-center gap-2">
        <i class="fa-solid <?= $totalDir > 0 ? 'fa-folder-open' : 'fa-folder' ?> text-amber-400"></i>
        <?= htmlspecialchars($crumbs[count($crumbs) - 1]['name']) ?>
      </h1>
      <div class="text-[12.5px] text-slate-400">
        <i class="fa-regular fa-folder"></i> <?= $totalDir ?> 个文件夹 ·
        <i class="fa-regular fa-file"></i> <?= $totalFile ?> 个文件
        <?php if ($totalSize > 0): ?> · <?= htmlspecialchars(_fmt($totalSize)) ?><?php endif; ?>
        <?php if ($share['expire']): ?>
          · <i class="fa-regular fa-clock"></i> 有效期至 <?= htmlspecialchars(substr((string)$share['expire'], 0, 16)) ?>
        <?php else: ?>
          · <i class="fa-solid fa-infinity"></i> 永久有效
        <?php endif; ?>
      </div>
    </div>

    <?php if (count($crumbs) > 1): ?>
    <div class="flex items-center gap-2 flex-wrap  py-3 bg-slate-50 border-b border-slate-100 text-[13px]" style="padding:12px 22px">
      <?php if ($parentRel !== null): ?>
        <a href="<?= htmlspecialchars(_q($token, $parentRel)) ?>"
           class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white border border-slate-200
                  text-brand-500 no-underline hover:bg-brand-50 transition">
          <i class="fa-solid fa-arrow-left"></i>上一级</a>
        <span class="text-slate-300">|</span>
      <?php endif; ?>
      <?php foreach ($crumbs as $i => $c): ?>
        <?php if ($i > 0): ?><i class="fa-solid fa-chevron-right text-[10px] text-slate-300"></i><?php endif; ?>
        <?php if ($i === count($crumbs) - 1): ?>
          <span class="font-semibold text-slate-500"><?= htmlspecialchars($c['name']) ?></span>
        <?php else: ?>
          <a class="text-brand-500 no-underline hover:underline"
             href="<?= htmlspecialchars(_q($token, $c['rel'])) ?>"><?= htmlspecialchars($c['name']) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$items): ?>
      <div class="py-14 text-center text-slate-400">
        <i class="fa-regular fa-folder-open text-3xl block mb-3 opacity-50"></i>这个文件夹是空的
      </div>
    <?php else: ?>
      <?php foreach ($items as $it):
          $rel = ltrim(preg_replace('#^' . preg_quote(rtrim($target, '/'), '#') . '/?#', '', $it['rel']), '/');
          $link = _q($token, trim($fileRel . '/' . $rel, '/'));
          $dl   = $link . '&inline=0';
          $pv   = $link . '&inline=1';
          $ic   = _icon($it['name'], $it['isDir']);
      ?>
      <div class="flex items-center gap-3 border-b border-slate-100 last:border-b-0  hover:bg-slate-50 transition"
           style="padding:12px 22px">
        <div class="shrink-0 flex items-center justify-center rounded-xl bg-gradient-to-br from-slate-50 to-brand-50 text-[17px]"
             style="width:36px;height:36px">
          <i class="fa-solid <?= $ic[0] ?> <?= $ic[1] ?>"></i>
        </div>
        <div class="flex-1 min-w-0 break-all cursor-pointer <?= $it['isDir'] ? 'font-semibold' : '' ?>"
             onclick="location.href='<?= htmlspecialchars($it['isDir'] ? $link : $dl) ?>'">
          <?= htmlspecialchars($it['name']) ?>
        </div>
        <div class="hidden sm:block shrink-0 w-[84px] text-right text-[12.5px] text-slate-400">
          <?= $it['isDir'] ? '文件夹' : htmlspecialchars(_fmt($it['size'])) ?>
        </div>
        <div class="hidden md:block shrink-0 w-[96px] text-right text-[12.5px] text-slate-400">
          <?= $it['mtime'] ? date('Y-m-d', $it['mtime']) : '' ?>
        </div>
        <div class="shrink-0 flex gap-1.5">
          <?php if ($it['isDir']): ?>
            <a class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white
                      text-brand-500 text-[12.5px] no-underline hover:bg-brand-50 transition"
               href="<?= htmlspecialchars($link) ?>"><i class="fa-solid fa-folder-open"></i>打开</a>
          <?php else: ?>
            <a class="inline-flex items-center gap-1.5 px-3.5 py-2 sm:py-1.5 rounded-lg border-0 text-white text-[12.5px] no-underline
                      bg-gradient-to-br from-brand-500 to-accent-500 hover:brightness-105 transition"
               href="<?= htmlspecialchars($dl) ?>"><i class="fa-solid fa-download"></i>下载</a>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div class="text-center text-[12.5px] text-slate-400 mt-5">
    由 <a href="index.php" class="text-brand-500 no-underline hover:underline"><?= $siteName ?></a> 提供 · 请勿分享违规内容
  </div>
</div>

</body>
</html>
