<?php
/**
 * 统一 API 入口：?act=xxx
 * 文件相关操作全部代理到 OpenList WebDAV，文件不落本机。
 */
require_once __DIR__ . '/inc/core.php';

/* ------------------------------------------------------------------
 * 保证这个入口「永远返回 JSON」。
 * 只要有任何 PHP 警告/致命错误的文字被打印出来，响应体就不再是合法 JSON，
 * 前端只能看到一个含糊的「返回非 JSON」。所以这里：
 *   1) 关掉 display_errors —— 警告不再混进 JSON（仍然写进错误日志）
 *   2) 异常 / 致命错误统一转成 JSON 返回，前端能直接看到真实原因
 * ------------------------------------------------------------------ */
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_exception_handler(function ($e) {
    http_json(500, [
        'error' => '服务器异常：' . $e->getMessage(),
        'at'    => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
});
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
    $msg = '致命错误：' . $e['message'] . ' @ ' . basename($e['file']) . ':' . $e['line'];
    if (!headers_sent()) {
        http_json(500, ['error' => $msg]);
    } else {
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    }
});

if (!$GLOBALS['DB_OK']) http_json(500, ['error' => '数据库未连接，请先运行 install.php']);

// 若前端以 JSON 提交，合并进 $_POST
if (empty($_POST) && isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $raw = json_decode(file_get_contents('php://input'), true);
    if (is_array($raw)) $_POST = $raw;
}

// ---------- 公共助手 ----------
function fmt_size($b) {
    $b = (float)$b; $u = ['B', 'KB', 'MB', 'GB', 'TB']; $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return round($b, 2) . ' ' . $u[$i];
}
function public_user($u) {
    return [
        'id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'],
        'is_admin' => (int)$u['is_admin'],
        'member' => is_member($u), 'member_until' => $u['member_until'],
        'package_id' => $u['package_id'],
    ];
}
function search_recursive($dav, $base, $q, &$found, &$guard) {
    $guard++; if ($guard > 8000) return;
    $r = $dav->propfind($base, 1);
    if ($r['code'] != 207) return;
    $root = $GLOBALS['_search_root'];
    foreach ($r['items'] as $it) {
        $name = $it['name'];
        if (stripos($name, $q) !== false) {
            $userPath = $root !== '' ? preg_replace('#^' . preg_quote($root, '#') . '#', '', $it['rel']) : $it['rel'];
            $found[] = ['name' => $name, 'isDir' => $it['isDir'], 'size' => $it['size'], 'mtime' => $it['mtime'], 'path' => $userPath];
        }
        if ($it['isDir']) search_recursive($dav, $it['rel'], $q, $found, $guard);
    }
}

$act = $_GET['act'] ?? '';

switch ($act) {
    // ===================== 鉴权 =====================
    case 'login':
        $u = trim($_POST['username'] ?? '');
        $p = $_POST['password'] ?? '';
        $s = db()->prepare("SELECT * FROM users WHERE username=? OR (email<>'' AND email=?)");
        $s->bind_param('ss', $u, $u); $s->execute();
        $row = $s->get_result()->fetch_assoc();
        if (!$row || !password_verify($p, $row['pass'])) http_json(401, ['error' => '用户名或密码错误']);
        $_SESSION['uid'] = $row['id'];
        http_json(200, ['ok' => true, 'user' => public_user($row)]);
        break;

    // 发送注册邮箱验证码
    case 'send_code':
        if (!cfg('register_open', 1)) http_json(403, ['error' => '已关闭注册，请联系管理员']);
        $m = mail_cfg();
        if ($m['user'] === '' || $m['pass'] === '') http_json(500, ['error' => '后台尚未配置发信邮箱']);
        $email = trim($_POST['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) http_json(400, ['error' => '邮箱格式不正确']);
        $e = db()->prepare("SELECT id FROM users WHERE email=?");
        $e->bind_param('s', $email); $e->execute();
        if ($e->get_result()->num_rows > 0) http_json(400, ['error' => '该邮箱已被注册']);
        // 同一邮箱 60 秒内只能发一次
        $s = db()->prepare("SELECT created_at FROM email_codes WHERE email=? ORDER BY id DESC LIMIT 1");
        $s->bind_param('s', $email); $s->execute();
        $last = $s->get_result()->fetch_assoc();
        if ($last && time() - strtotime($last['created_at']) < 60) {
            $wait = 60 - (time() - strtotime($last['created_at']));
            http_json(429, ['error' => '验证码已发送，请 ' . $wait . ' 秒后再试']);
        }
        // 每小时上限 8 封
        $c = db()->prepare("SELECT COUNT(*) c FROM email_codes WHERE email=? AND created_at>DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $c->bind_param('s', $email); $c->execute();
        if ((int)$c->get_result()->fetch_assoc()['c'] >= 8) http_json(429, ['error' => '发送过于频繁，请稍后再试']);
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expire = date('Y-m-d H:i:s', time() + 600);
        $ins = db()->prepare("INSERT INTO email_codes(email,code,scene,expire) VALUES(?,?,'reg',?)");
        $ins->bind_param('sss', $email, $code, $expire);
        $ins->execute();
        $siteRaw = (string)cfg('site_name', SITE_NAME);
        $site = htmlspecialchars($siteRaw);
        $html = '<div style="font-family:-apple-system,\'Segoe UI\',\'Microsoft YaHei\',sans-serif;font-size:15px;color:#223">'
              . '<p>您正在注册「' . $site . '」，本次验证码为：</p>'
              . '<p style="font-size:30px;font-weight:700;letter-spacing:6px;color:#2b5cff;margin:10px 0">' . $code . '</p>'
              . '<p style="color:#8a94a6;font-size:13px">10 分钟内有效。若非本人操作，请忽略本邮件。</p></div>';
        if (!send_mail($email, '【' . $siteRaw . '】注册验证码', $html)) {
            http_json(500, ['error' => '邮件发送失败：' . ($GLOBALS['_MAIL_ERR'] ?? '未知错误')]);
        }
        http_json(200, ['ok' => true, 'msg' => '验证码已发送到 ' . $email]);
        break;

    case 'register':
        if (!cfg('register_open', 1)) http_json(403, ['error' => '已关闭注册，请联系管理员']);
        $u = trim($_POST['username'] ?? '');
        $n = trim($_POST['name'] ?? '');
        $p = $_POST['password'] ?? '';
        $email = trim($_POST['email'] ?? '');
        $code = trim($_POST['code'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_\-\x{4e00}-\x{9fff}]{2,32}$/u', $u)) http_json(400, ['error' => '用户名 2-32 位（字母/数字/下划线/中文）']);
        if (strlen($p) < 6) http_json(400, ['error' => '密码至少 6 位']);
        if ($n === '') $n = $u;
        // 邮箱验证码
        if ((int)cfg('mail_verify', MAIL_VERIFY)) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) http_json(400, ['error' => '请填写正确的邮箱']);
            if ($code === '') http_json(400, ['error' => '请填写邮箱验证码']);
            $s = db()->prepare("SELECT * FROM email_codes WHERE email=? AND scene='reg' AND used=0 AND expire>NOW() ORDER BY id DESC LIMIT 1");
            $s->bind_param('s', $email); $s->execute();
            $ec = $s->get_result()->fetch_assoc();
            if (!$ec || !hash_equals((string)$ec['code'], $code)) http_json(400, ['error' => '验证码错误或已过期']);
            $mk = db()->prepare("UPDATE email_codes SET used=1 WHERE id=?");
            $mk->bind_param('i', $ec['id']); $mk->execute();
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_json(400, ['error' => '邮箱格式不正确']);
        }
        $chk = db()->prepare("SELECT id FROM users WHERE username=?");
        $chk->bind_param('s', $u); $chk->execute();
        if ($chk->get_result()->num_rows > 0) http_json(400, ['error' => '用户名已存在']);
        if ($email !== '') {
            $ce = db()->prepare("SELECT id FROM users WHERE email=?");
            $ce->bind_param('s', $email); $ce->execute();
            if ($ce->get_result()->num_rows > 0) http_json(400, ['error' => '该邮箱已被注册']);
        }
        $hash = password_hash($p, PASSWORD_DEFAULT);
        // 先按优先级挑一个「未满」的存储；挑不到直接报错，避免出现注册成功却没地方放文件
        $sto = pick_storage_with_space();
        if (!$sto) http_json(500, ['error' => '所有网盘存储均已满或未配置，暂时无法注册，请联系管理员']);
        // 显式写入 is_admin=0：注册用户永远不可能是管理员，
        // 即使数据库列默认值被人改过也不会出问题
        $notAdmin = 0;
        $ins = db()->prepare("INSERT INTO users(username,name,email,pass,is_admin) VALUES(?,?,?,?,?)");
        $ins->bind_param('ssssi', $u, $n, $email, $hash, $notAdmin);
        if (!$ins->execute()) http_json(500, ['error' => '注册失败']);
        $_SESSION['uid'] = $ins->insert_id;
        // 绑定存储 + 自动创建用户文件夹（一个用户名=一个文件夹）
        user_set_storage((int)$ins->insert_id, (int)$sto['id']);
        if (trim((string)$sto['root']) !== '') {
            storage_dav($sto)->ensureDir(storage_user_root($sto, $u));
        }
        http_json(200, ['ok' => true, 'user' => public_user(cur_user())]);
        break;

    case 'logout':
        session_destroy();
        http_json(200, ['ok' => true]);
        break;

    case 'me':
        $u = cur_user();
        http_json(200, ['ok' => true, 'user' => $u ? public_user($u) : null]);
        break;

    case 'profile':
        $u = require_login();
        $n = safe_name($_POST['name'] ?? '');
        if ($n === false || mb_strlen($n) > 32) http_json(400, ['error' => '名称不合法']);
        $s = db()->prepare("UPDATE users SET name=? WHERE id=?");
        $s->bind_param('si', $n, $u['id']); $s->execute();
        http_json(200, ['ok' => true, 'user' => public_user(cur_user())]);
        break;

    // ===================== 文件 =====================
    case 'list':
        $u = require_login();
        $rel = safe_rel($_GET['path'] ?? '');
        if ($rel === false) http_json(400, ['error' => '非法路径']);
        $rel = trim($rel, '/');
        // 多存储合并列表：用户的数据可能分布在多个网盘上（当前盘满了会自动切换）。
        // 同名条目只保留第一个存储里的那份（按使用顺序）。
        $items = []; $seen = []; $errs = []; $got = false; $first = true;
        foreach (user_storages($u) as $s) {
            if (trim((string)$s['root']) === '') continue;   // 挂载没配置的存储跳过
            $dav = storage_dav($s);
            $root = storage_user_root($s, $u['username']);
            $target = rtrim($root . $rel, '/');
            $r = $dav->propfind($target, 1);
            if ($r['code'] == 404 && $first && (int)$s['id'] === (int)($u['storage_id'] ?? 0)) {
                // 当前存储还没有用户目录（老用户首次访问/刚切换过来）→ 自动补建
                $dav->ensureDir($root);
                $dav->ensureDir($target . '/');
                $r = $dav->propfind($target, 1);
            }
            $first = false;
            if ($r['code'] != 207) { $errs[] = $s['name'] . '（HTTP ' . $r['code'] . '）'; continue; }
            $got = true;
            $prefix = rtrim($root, '/') . '/';
            foreach ($r['items'] as $it) {
                $ipath = $prefix !== '/' ? preg_replace('#^' . preg_quote($prefix, '#') . '#', '', $it['rel']) : $it['rel'];
                if (isset($seen[$ipath])) continue;
                $seen[$ipath] = 1;
                $items[] = ['name' => $it['name'], 'isDir' => $it['isDir'], 'size' => $it['size'], 'mtime' => $it['mtime'], 'path' => $ipath];
            }
        }
        if (!$got && $errs) {
            http_json(500, ['error' => '读取目录失败：' . implode('；', $errs) . '。请在后台「存储管理」检查挂载是否正确']);
        }
        usort($items, fn($a, $b) => ($b['isDir'] <=> $a['isDir']) ?: strcmp($a['name'], $b['name']));
        http_json(200, ['ok' => true, 'path' => $rel, 'items' => $items]);
        break;

    case 'mkdir':
        $u = require_login();
        $sto = user_current_storage($u);
        if (!$sto) http_json(500, ['error' => '没有可用的网盘存储，请到后台「存储管理」配置']);
        if (storage_full($sto)) http_json(400, ['error' => '当前网盘「' . $sto['name'] . '」已满，暂不能新建文件夹']);
        $dav = storage_dav($sto);
        $root = storage_user_root($sto, $u['username']);
        $rel = safe_rel($_POST['path'] ?? '');
        if ($rel === false) http_json(400, ['error' => '非法路径']);
        $name = safe_name($_POST['name'] ?? '');
        if ($name === false) http_json(400, ['error' => '文件夹名不合法']);
        $parent = rtrim($root . $rel, '/');
        $dav->ensureDir($parent . '/');
        $code = $dav->mkcol($parent . '/' . $name . '/');
        if ($code == 201 || $code == 405) http_json(200, ['ok' => true]);
        http_json(500, ['error' => '创建失败 (' . $code . ')']);
        break;

    case 'rename':
        $u = require_login();
        $rel = safe_rel($_POST['path'] ?? '');
        if ($rel === false) http_json(400, ['error' => '非法路径']);
        $new = safe_name($_POST['name'] ?? '');
        if ($new === false) http_json(400, ['error' => '名称不合法']);
        $r = resolve_user_path($u, $rel);
        if (!$r) http_json(404, ['error' => '文件不存在（或所在的网盘暂不可访问）']);
        $dav = $r['dav'];
        $dir = dirname($rel); $dir = ($dir === '.' || $dir === '') ? '' : $dir . '/';
        $src = rtrim($r['root'] . $rel, '/');
        $dest = rtrim($r['root'] . $dir . $new, '/');
        if (strcasecmp($src, $dest) === 0) http_json(400, ['error' => '名称未变化']);
        $code = $dav->move($src, $dest);
        if ($code == 201 || $code == 204) http_json(200, ['ok' => true]);
        http_json(500, ['error' => '重命名失败 (' . $code . ')']);
        break;

    case 'delete':
        $u = require_login();
        $paths = $_POST['paths'] ?? []; if (!is_array($paths)) $paths = [$paths];
        $paths = array_values(array_filter(array_map('strval', $paths), fn($x) => $x !== ''));
        if (!$paths) http_json(400, ['error' => '没有指定要删除的项目']);
        $ok = 0; $fail = [];
        foreach ($paths as $p) {
            $rel = safe_rel($p);
            if ($rel === false || $rel === '') { $fail[] = $p . '（路径非法）'; continue; }
            $r = resolve_user_path($u, $rel);
            if (!$r) { $fail[] = $p . '（不存在或不可访问）'; continue; }
            // 文件先取大小，删除成功后从该存储的用量里扣掉；
            // 文件夹不递归统计（大目录会拖慢删除），用量可在后台手动校正
            $sz = empty($r['stat']['isDir']) ? (int)$r['stat']['size'] : 0;
            $code = $r['dav']->delete($r['root'] . $rel);
            // 204=已删除；200/201/202/207 部分服务端也用它们表示成功；404=本来就不存在
            if (in_array($code, [200, 201, 202, 204, 207, 404], true)) {
                $ok++;
                if ($sz > 0 && $code != 404) storage_used_add((int)$r['storage']['id'], -$sz);
            } else {
                $fail[] = $p . '（HTTP ' . $code . ($r['dav']->lastError !== '' ? '：' . $r['dav']->lastError : '') . '）';
            }
        }
        if ($fail) {
            http_json(200, ['ok' => $ok, 'deleted' => $ok, 'total' => count($paths), 'fail' => $fail,
                'error' => $ok . ' 项已删除，' . count($fail) . ' 项失败：'
                    . implode('；', array_slice($fail, 0, 3)) . (count($fail) > 3 ? ' 等' : '')]);
        }
        http_json(200, ['ok' => $ok, 'deleted' => $ok, 'total' => count($paths), 'fail' => []]);
        break;

    case 'move':
    case 'copy':
        $u = require_login();
        $paths = $_POST['paths'] ?? []; if (!is_array($paths)) $paths = [$paths];
        $destRel = safe_rel($_POST['dest'] ?? '');
        if ($destRel === false) http_json(400, ['error' => '非法目标']);
        $ok = 0; $fail = [];
        foreach ($paths as $p) {
            $rel = safe_rel($p);
            if ($rel === false) { $fail[] = $p; continue; }
            // 源在哪个存储就在哪个存储里完成 MOVE/COPY（WebDAV 不能跨服务器搬）
            $r = resolve_user_path($u, $rel);
            if (!$r) { $fail[] = $p; continue; }
            $dav = $r['dav'];
            $base = basename($rel);
            $destDir = rtrim($r['root'] . ($destRel ? $destRel . '/' : ''), '/');
            $dav->ensureDir($destDir . '/');
            $code = ($act === 'move')
                ? $dav->move(rtrim($r['root'] . $rel, '/'), $destDir . '/' . $base)
                : $dav->copy(rtrim($r['root'] . $rel, '/'), $destDir . '/' . $base);
            if ($code == 201 || $code == 204) {
                $ok++;
                // 复制会让存储多占一份空间，把源大小累加进用量（文件夹不递归统计）
                if ($act === 'copy' && empty($r['stat']['isDir'])) {
                    $sz = (int)$r['stat']['size'];
                    if ($sz > 0) storage_used_add((int)$r['storage']['id'], $sz);
                }
            } else $fail[] = $p;
        }
        http_json(200, ['ok' => $ok, 'fail' => $fail]);
        break;

    case 'upload':
        $u = require_login();
        $rel = safe_rel($_POST['path'] ?? '');
        if ($rel === false) http_json(400, ['error' => '非法路径']);
        if (empty($_FILES['file'])) http_json(400, ['error' => '没有文件']);
        $f = $_FILES['file'];
        if ($f['error'] !== UPLOAD_ERR_OK) http_json(400, ['error' => '上传错误码 ' . $f['error']]);
        $name = safe_name($f['name']);
        if ($name === false) http_json(400, ['error' => '文件名不合法']);
        // 用户配额：名下所有存储上的文件加起来算
        $used = 0;
        foreach (user_storages($u) as $s) {
            $used += storage_dav($s)->size(storage_user_root($s, $u['username']));
        }
        $quota = user_quota_bytes($u);
        if ($used + (int)$f['size'] > $quota) http_json(400, ['error' => '空间不足（已用 ' . fmt_size($used) . ' / 配额 ' . fmt_size($quota) . '）']);
        // 选定目标存储：当前未满用当前；已满则按优先级自动切换到下一个有空间的
        $cur = user_current_storage($u);
        if (!$cur) http_json(500, ['error' => '没有可用的网盘存储，请到后台「存储管理」配置']);
        $target = $cur;
        if (storage_full($cur)) {
            $target = null;
            foreach (user_storages($u) as $s) {           // 先看用过的存储里还有没有空间
                if (!storage_full($s) && trim((string)$s['root']) !== '') { $target = $s; break; }
            }
            if (!$target) $target = pick_storage_with_space();   // 再看全局其它存储
            if (!$target) http_json(400, ['error' => '所有网盘存储均已满，请联系管理员扩容']);
            user_set_storage((int)$u['id'], (int)$target['id']); // 切换当前存储（老文件仍在原处，列表会合并）
        }
        $dav = storage_dav($target);
        $root = storage_user_root($target, $u['username']);
        $parent = rtrim($root . $rel, '/');
        $dav->ensureDir($parent . '/');
        $dest = $parent . '/' . $name;
        $code = $dav->putFile($dest, $f['tmp_name'], (int)$f['size']);
        if ($code == 201 || $code == 204) {
            storage_used_add((int)$target['id'], (int)$f['size']);
            http_json(200, ['ok' => true, 'name' => $name, 'storage' => (string)$target['name']]);
        }
        http_json(500, ['error' => '上传失败 (' . $code . ')' . ($dav->lastError !== '' ? '：' . $dav->lastError : '')]);
        break;

    case 'download':
        $u = require_login();
        $rel = safe_rel($_GET['path'] ?? '');
        if ($rel === false || $rel === '') http_json(400, ['error' => '非法路径']);
        $r = resolve_user_path($u, $rel);
        if (!$r) http_json(404, ['error' => '文件不存在（或所在的网盘暂不可访问）']);
        $r['dav']->stream($r['root'] . $rel, false, basename($rel));
        break;

    case 'preview':
        $u = require_login();
        $rel = safe_rel($_GET['path'] ?? '');
        if ($rel === false || $rel === '') http_json(400, ['error' => '非法路径']);
        $r = resolve_user_path($u, $rel);
        if (!$r) http_json(404, ['error' => '文件不存在（或所在的网盘暂不可访问）']);
        $r['dav']->stream($r['root'] . $rel, true, basename($rel));
        break;

    case 'search':
        $u = require_login();
        $q = trim($_GET['q'] ?? '');
        if ($q === '') http_json(200, ['ok' => true, 'items' => []]);
        $found = []; $guard = 0;
        foreach (user_storages($u) as $s) {
            if (trim((string)$s['root']) === '') continue;
            $dav = storage_dav($s);
            $root = storage_user_root($s, $u['username']);
            $dav->ensureDir($root);
            $GLOBALS['_search_root'] = $root;
            search_recursive($dav, $root, $q, $found, $guard);
        }
        usort($found, fn($a, $b) => ($b['isDir'] <=> $a['isDir']) ?: strcmp($a['name'], $b['name']));
        http_json(200, ['ok' => true, 'items' => $found]);
        break;

    case 'space':
        $u = require_login();
        $used = 0; $stoInfo = [];
        foreach (user_storages($u) as $s) {
            $u2 = storage_dav($s)->size(storage_user_root($s, $u['username']));
            $used += $u2;
            $stoInfo[] = ['name' => (string)$s['name'], 'used' => $u2, 'used_fmt' => fmt_size($u2)];
        }
        $quota = user_quota_bytes($u);
        http_json(200, ['ok' => true, 'used' => $used, 'quota' => $quota,
            'used_fmt' => fmt_size($used), 'quota_fmt' => fmt_size($quota),
            'member' => is_member($u), 'member_until' => $u['member_until'],
            'storages' => $stoInfo]);
        break;

    // ===================== 分享 =====================
    case 'share_create':
        $u = require_login();
        $rel = safe_rel($_POST['path'] ?? '');
        if ($rel === false || $rel === '') http_json(400, ['error' => '非法路径']);
        $r = resolve_user_path($u, $rel);
        if (!$r) http_json(400, ['error' => '文件不存在']);
        $isDir = !empty($r['stat']['isDir']);
        $pw = trim($_POST['password'] ?? '');
        $pw = $pw !== '' ? $pw : null;
        $exp = (int)($_POST['expire_days'] ?? 0);
        $expire = $exp > 0 ? date('Y-m-d H:i:s', time() + $exp * 86400) : null;
        $token = rand_token(20);
        $isDirInt = $isDir ? 1 : 0;   // 必须先落成变量：bind_param 只接受变量（按引用）
        $ins = db()->prepare("INSERT INTO shares(token,user_id,path,is_dir,password,expire) VALUES(?,?,?,?,?,?)");
        $ins->bind_param('sisiss', $token, $u['id'], $rel, $isDirInt, $pw, $expire);
        if (!$ins->execute()) {
            http_json(500, ['error' => '分享创建失败（写入数据库出错）：' . db()->error]);
        }
        // 拼接分享链接。
        // 坑：dirname('/api.php') 返回 '/'，直接拼会得到 "域名//share.php"（部分服务器会报
        // ERR_INVALID_RESPONSE），所以这里必须把结尾的斜杠去掉再拼。
        $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
        $dir = ($dir === '/' || $dir === '.' || $dir === '\\') ? '' : rtrim($dir, '/');
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
              || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
        $url = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $dir . '/share.php?t=' . $token;
        http_json(200, ['ok' => true, 'url' => $url, 'token' => $token]);
        break;

    case 'share_my':
        $u = require_login();
        $s = db()->prepare("SELECT * FROM shares WHERE user_id=? ORDER BY id DESC");
        if (!$s) http_json(500, ['error' => '查询准备失败：' . db()->error]);
        $s->bind_param('i', $u['id']);
        if (!$s->execute()) http_json(500, ['error' => '查询失败：' . $s->error]);
        // 注意：mysqli_stmt::get_result() 只能调用一次！
        // 写成 while ($row = $s->get_result()->fetch_assoc()) 时，第二轮会拿到 false，
        // 再 ->fetch_assoc() 就是致命错误（表现为「我的分享」返回 500）。
        $res  = $s->get_result();
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        http_json(200, ['ok' => true, 'items' => $rows]);
        break;

    case 'share_del':
        $u = require_login();
        // 兼容两种调用：单个 id，或批量 ids[]
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [$ids];
        if (!$ids && isset($_POST['id'])) $ids = [$_POST['id']];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) http_json(400, ['error' => '没有指定要删除的分享']);
        $ok = 0;
        $del = db()->prepare("DELETE FROM shares WHERE id=? AND user_id=?");
        if (!$del) http_json(500, ['error' => '删除准备失败：' . db()->error]);
        foreach ($ids as $sid) {
            $del->bind_param('ii', $sid, $u['id']);
            $del->execute();
            if ($del->affected_rows > 0) $ok++;
        }
        $miss = count($ids) - $ok;
        if ($miss > 0) {
            http_json(200, ['ok' => $ok, 'deleted' => $ok, 'total' => count($ids),
                'error' => $ok . ' 条已删除，' . $miss . ' 条未找到（可能已被删除或不属于你）']);
        }
        http_json(200, ['ok' => $ok, 'deleted' => $ok, 'total' => count($ids)]);
        break;

    // ===================== 卡密 =====================
    case 'card_redeem':
        $u = require_login();
        $code = trim($_POST['code'] ?? '');
        if ($code === '') http_json(400, ['error' => '请输入卡密']);
        $s = db()->prepare("SELECT * FROM cards WHERE code=? AND status=0");
        $s->bind_param('s', $code); $s->execute();
        $card = $s->get_result()->fetch_assoc();
        if (!$card) http_json(400, ['error' => '卡密无效或已使用']);
        $p = db()->prepare("SELECT * FROM packages WHERE id=?");
        $p->bind_param('i', $card['package_id']); $p->execute();
        $pkg = $p->get_result()->fetch_assoc();
        if (!$pkg) http_json(400, ['error' => '套餐不存在']);
        $until = is_member($u) ? strtotime($u['member_until']) : time();
        $until = max($until, time()) + (int)$pkg['days'] * 86400;
        $untilStr = date('Y-m-d H:i:s', $until);
        db()->begin_transaction();
        $up = db()->prepare("UPDATE users SET member_until=?, package_id=? WHERE id=?");
        $up->bind_param('sii', $untilStr, $pkg['id'], $u['id']); $up->execute();
        $upc = db()->prepare("UPDATE cards SET status=1, used_by=?, used_at=NOW() WHERE id=?");
        $upc->bind_param('ii', $u['id'], $card['id']); $upc->execute();
        db()->commit();
        http_json(200, ['ok' => true, 'pkg' => $pkg['name'], 'until' => $untilStr, 'user' => public_user(cur_user())]);
        break;

    // ===================== 后台 =====================
    case 'admin_config':
        $u = require_login(); require_admin($u);
        $dav = global_dav();
        $r = $dav->propfind('', 1);
        $mounts = [];
        foreach ($r['items'] as $it) if ($it['isDir']) $mounts[] = $it['name'];
        $m = mail_cfg();
        http_json(200, ['ok' => true, 'config' => [
            'site_name' => cfg('site_name', SITE_NAME),
            'ol_url' => cfg('ol_url', OL_URL),
            'ol_user' => cfg('ol_user', OL_USER),
            'ol_pass' => cfg('ol_pass', OL_PASS),
            'free_quota_mb' => cfg('free_quota_mb', FREE_QUOTA_MB),
            'register_open' => (string)(int)cfg('register_open', REGISTER_OPEN),
            'mail_host' => $m['host'],
            'mail_port' => (string)$m['port'],
            'mail_secure' => $m['secure'],
            'mail_user' => $m['user'],
            'mail_pass' => $m['pass'],
            'mail_from_name' => $m['from'],
            'mail_verify' => (string)$m['verify'],
        ], 'mounts' => $mounts, 'dav_code' => $r['code']]);
        break;

    case 'mail_test':
        $u = require_login(); require_admin($u);
        $to = trim($_POST['email'] ?? '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) $to = mail_cfg()['user'];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) http_json(400, ['error' => '请填写测试收件邮箱']);
        $siteRaw = (string)cfg('site_name', SITE_NAME);
        $html = '<div style="font-family:sans-serif;font-size:15px">这是一封来自「' .
            htmlspecialchars($siteRaw) . '」的测试邮件，说明 SMTP 发信配置可用 ✅</div>';
        if (!send_mail($to, '【' . $siteRaw . '】SMTP 测试邮件', $html)) {
            http_json(500, ['error' => '发送失败：' . ($GLOBALS['_MAIL_ERR'] ?? '未知错误')]);
        }
        http_json(200, ['ok' => true, 'msg' => '测试邮件已发送到 ' . $to]);
        break;

    case 'admin_config_save':
        $u = require_login(); require_admin($u);
        // 网盘挂载已改到「存储管理」里按存储配置，这里只保存全局默认连接与站点/邮件设置
        $keys = [
            'site_name', 'ol_url', 'ol_user', 'ol_pass', 'free_quota_mb', 'register_open',
            'mail_host', 'mail_port', 'mail_secure', 'mail_user', 'mail_pass', 'mail_from_name', 'mail_verify',
        ];
        $set = db()->prepare("INSERT INTO config(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=?");
        foreach ($keys as $k) {
            if (!array_key_exists($k, $_POST)) continue;
            $v = trim((string)$_POST[$k]);
            if ($k === 'free_quota_mb' || $k === 'mail_port') $v = (string)(int)$v;
            if ($k === 'register_open' || $k === 'mail_verify') $v = $v ? '1' : '0';
            if ($k === 'ol_folder') $v = trim($v, '/');
            $set->bind_param('sss', $k, $v, $v); $set->execute();
        }
        http_json(200, ['ok' => true]);
        break;

    case 'admin_packages':
        $u = require_login(); require_admin($u);
        $rows = db()->query("SELECT * FROM packages ORDER BY sort,id")->fetch_all(MYSQLI_ASSOC);
        http_json(200, ['ok' => true, 'items' => $rows]);
        break;

    case 'admin_package_save':
        $u = require_login(); require_admin($u);
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        if ($name === '') http_json(400, ['error' => '名称必填']);
        $days = (int)($_POST['days'] ?? 30);
        $quota = (int)($_POST['quota_mb'] ?? 10240);
        $price = (float)($_POST['price'] ?? 0);
        $desc = trim($_POST['description'] ?? '');
        $sort = (int)($_POST['sort'] ?? 0);
        if ($id > 0) {
            $s = db()->prepare("UPDATE packages SET name=?,days=?,quota_mb=?,price=?,description=?,sort=? WHERE id=?");
            $s->bind_param('siidsis', $name, $days, $quota, $price, $desc, $sort, $id);
        } else {
            $s = db()->prepare("INSERT INTO packages(name,days,quota_mb,price,description,sort) VALUES(?,?,?,?,?,?)");
            $s->bind_param('siidsi', $name, $days, $quota, $price, $desc, $sort);
        }
        $s->execute();
        http_json(200, ['ok' => true, 'id' => $id > 0 ? $id : $s->insert_id]);
        break;

    case 'admin_package_del':
        $u = require_login(); require_admin($u);
        $id = (int)($_POST['id'] ?? 0);
        $del = db()->prepare("DELETE FROM packages WHERE id=?");
        $del->bind_param('i', $id);
        $del->execute();
        http_json(200, ['ok' => true]);
        break;

    case 'admin_cards_gen':
        $u = require_login(); require_admin($u);
        $cnt = (int)($_POST['count'] ?? 1);
        $pid = (int)($_POST['package_id'] ?? 0);
        $batch = trim($_POST['batch'] ?? '');
        if ($cnt < 1 || $cnt > 500) http_json(400, ['error' => '数量 1-500']);
        $p = db()->prepare("SELECT id FROM packages WHERE id=?");
        $p->bind_param('i', $pid); $p->execute();
        if (!$p->get_result()->fetch_assoc()) http_json(400, ['error' => '套餐不存在']);
        $ins = db()->prepare("INSERT INTO cards(code,package_id,batch) VALUES(?,?,?)");
        $codes = [];
        for ($i = 0; $i < $cnt;) {
            $code = strtoupper(substr(rand_token(12), 0, 12));
            $ins->bind_param('sis', $code, $pid, $batch);
            if ($ins->execute()) { $codes[] = $code; $i++; }
            elseif (db()->errno == 1062) { continue; }
            else http_json(500, ['error' => '生成失败: ' . db()->error]);
        }
        http_json(200, ['ok' => true, 'count' => count($codes), 'codes' => $codes]);
        break;

    case 'admin_cards':
        $u = require_login(); require_admin($u);
        $rows = db()->query("SELECT c.*, p.name pname FROM cards c LEFT JOIN packages p ON p.id=c.package_id ORDER BY c.id DESC LIMIT 2000")->fetch_all(MYSQLI_ASSOC);
        http_json(200, ['ok' => true, 'items' => $rows]);
        break;

    case 'admin_users':
        $u = require_login(); require_admin($u);
        $rows = db()->query("SELECT id,username,name,email,is_admin,member_until,package_id,created_at FROM users ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        $sid = super_admin_id();
        // ⚠️ mysqli 返回的整数字段是字符串（"0"/"1"），而 JS 里 "0" 是真值！
        // 不转成整数的话，后台用户列表里所有人的「管理员」勾选框都会被渲染成选中，
        // 而且取消后刷新又会变回选中（看起来就是「取消不了」）。
        foreach ($rows as &$row) {
            $row['is_admin'] = (int)$row['is_admin'];
            $row['super']    = ((int)$row['id'] === $sid) ? 1 : 0;
        }
        unset($row);
        http_json(200, ['ok' => true, 'items' => $rows, 'super_admin_id' => $sid,
            'cfg_super_admin_id' => (string)cfg('super_admin_id', '(config 表里没有这条记录)')]);
        break;

    case 'admin_user_save':
        $u = require_login(); require_admin($u);
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) http_json(400, ['error' => '参数错误']);
        // 只有显式提交 is_admin 时才改管理员身份，
        // 否则「只改昵称」会顺带把对方降成普通用户（旧版就有这个坑）
        if (array_key_exists('is_admin', $_POST)) {
            $adm = (int)$_POST['is_admin'];
            if ($adm === 0 && is_super_admin($id)) http_json(400, ['error' => '超级管理员的管理员身份不可取消']);
            if ($adm === 0 && $id === (int)$u['id']) http_json(400, ['error' => '不能取消自己的管理员身份']);
            $up = db()->prepare("UPDATE users SET is_admin=? WHERE id=?");
            $up->bind_param('ii', $adm, $id);
            $up->execute();
        }
        if (isset($_POST['name'])) {
            $n = safe_name($_POST['name']);
            if ($n) {
                $u2 = db()->prepare("UPDATE users SET name=? WHERE id=?");
                $u2->bind_param('si', $n, $id);
                $u2->execute();
            }
        }
        http_json(200, ['ok' => true]);
        break;

    case 'admin_stats':
        $u = require_login(); require_admin($u);
        $stats = [];
        foreach ([
            'users' => 'SELECT COUNT(*) c FROM users',
            'members' => "SELECT COUNT(*) c FROM users WHERE member_until>NOW()",
            'packages' => 'SELECT COUNT(*) c FROM packages',
            'cards_unused' => 'SELECT COUNT(*) c FROM cards WHERE status=0',
            'shares' => 'SELECT COUNT(*) c FROM shares',
        ] as $k => $sql) {
            $stats[$k] = db()->query($sql)->fetch_assoc()['c'];
        }
        http_json(200, ['ok' => true, 'stats' => $stats]);
        break;

    // ===================== 后台：存储管理 =====================
    case 'admin_storages':
        $u = require_login(); require_admin($u);
        $rows = db()->query("SELECT s.*, (SELECT COUNT(*) FROM users us WHERE us.storage_id=s.id) users
                             FROM storages s ORDER BY s.priority ASC, s.id ASC")->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['capacity_bytes'] = (int)$row['capacity_bytes'];
            $row['used_bytes'] = (int)$row['used_bytes'];
            $row['priority'] = (int)$row['priority'];
            $row['enabled'] = (int)$row['enabled'];
            $row['users'] = (int)$row['users'];
            $row['full'] = storage_full($row) ? 1 : 0;
        }
        unset($row);
        $dav = global_dav();
        $r = $dav->propfind('', 1);
        $mounts = [];
        foreach (($r['items'] ?? []) as $it) if ($it['isDir']) $mounts[] = $it['name'];
        http_json(200, ['ok' => true, 'items' => $rows, 'mounts' => $mounts, 'dav_code' => $r['code']]);
        break;

    case 'admin_storage_save':
        $u = require_login(); require_admin($u);
        $id     = (int)($_POST['id'] ?? 0);
        $name   = trim((string)($_POST['name'] ?? ''));
        $root   = trim((string)($_POST['root'] ?? ''), '/');
        $url    = trim((string)($_POST['url'] ?? ''));
        $suser  = trim((string)($_POST['suser'] ?? ''));
        $spass  = (string)($_POST['spass'] ?? '');
        $capGb  = (float)($_POST['capacity_gb'] ?? 0);
        $usedGb = isset($_POST['used_gb']) ? (float)$_POST['used_gb'] : -1;
        $enabled= (int)($_POST['enabled'] ?? 1) ? 1 : 0;
        if ($name === '') http_json(400, ['error' => '名称必填']);
        if ($root === '') http_json(400, ['error' => '挂载根目录必填（/dav 根不可写，必须是一个 OpenList 挂载名）']);
        if ($capGb < 0)   $capGb = 0;
        // 用该存储自己的连接（留空则用全局）确认挂载真实存在，避免填错导致整站不可用
        $dav = new WebDAV(
            $url  !== '' ? $url  : cfg('ol_url', OL_URL),
            $suser!== '' ? $suser: cfg('ol_user', OL_USER),
            $spass!== '' ? $spass: cfg('ol_pass', OL_PASS)
        );
        $st = $dav->stat($root);
        if (!$st || empty($st['isDir'])) {
            http_json(400, ['error' => '挂载「' . $root . '」不存在或不可访问，请确认 OpenList 里是否有这个挂载' .
                ($dav->lastError !== '' ? '（' . $dav->lastError . '）' : '')]);
        }
        $capBytes = (int)round($capGb * 1024 * 1024 * 1024);
        if ($id > 0) {
            if (!storage_get($id)) http_json(404, ['error' => '存储不存在']);
            if ($usedGb >= 0) {   // 手动校正用量
                $ub = (int)round(max(0, $usedGb) * 1024 * 1024 * 1024);
                $s = db()->prepare("UPDATE storages SET name=?,root=?,url=?,user=?,pass=?,capacity_bytes=?,used_bytes=?,enabled=? WHERE id=?");
                $s->bind_param('ssssssiii', $name, $root, $url, $suser, $spass, $capBytes, $ub, $enabled, $id);
            } else {
                $s = db()->prepare("UPDATE storages SET name=?,root=?,url=?,user=?,pass=?,capacity_bytes=?,enabled=? WHERE id=?");
                $s->bind_param('ssssssii', $name, $root, $url, $suser, $spass, $capBytes, $enabled, $id);
            }
            $s->execute();
        } else {
            $prio = (int)db()->query("SELECT COALESCE(MAX(priority),0)+1 p FROM storages")->fetch_assoc()['p'];
            $ub = (int)round(max(0, $usedGb) * 1024 * 1024 * 1024);
            $s = db()->prepare("INSERT INTO storages(name,root,url,user,pass,capacity_bytes,used_bytes,priority,enabled) VALUES(?,?,?,?,?,?,?,?,?)");
            $s->bind_param('sssssiiii', $name, $root, $url, $suser, $spass, $capBytes, $ub, $prio, $enabled);
            $s->execute();
            $id = (int)db()->insert_id;
        }
        http_json(200, ['ok' => true, 'id' => $id]);
        break;

    case 'admin_storage_op':
        $u = require_login(); require_admin($u);
        $id = (int)($_POST['id'] ?? 0);
        $op = trim((string)($_POST['op'] ?? ''));
        if ($id <= 0) http_json(400, ['error' => '参数错误']);
        if ($op === 'toggle') {
            $s = db()->prepare("UPDATE storages SET enabled = 1 - enabled WHERE id=?");
            $s->bind_param('i', $id); $s->execute();
        } elseif ($op === 'del') {
            $s = db()->prepare("DELETE FROM storages WHERE id=?");
            $s->bind_param('i', $id); $s->execute();
            // 引用它的用户下次访问时会自动按优先级重新分配存储（老存储上的文件不再可见）
        } elseif ($op === 'up' || $op === 'down') {
            // 与相邻存储交换位置：按当前顺序重排 priority，简单可靠
            $all = storages_all();
            $idx = null;
            foreach ($all as $i => $row) if ((int)$row['id'] === $id) { $idx = $i; break; }
            if ($idx === null) http_json(404, ['error' => '存储不存在']);
            $j = $op === 'up' ? $idx - 1 : $idx + 1;
            if ($j < 0 || $j >= count($all)) http_json(200, ['ok' => true]);   // 已在边界
            $ids = array_column($all, 'id');
            $t = $ids[$idx]; $ids[$idx] = $ids[$j]; $ids[$j] = $t;
            $up = db()->prepare("UPDATE storages SET priority=? WHERE id=?");
            foreach ($ids as $i2 => $sid2) {
                $p = $i2 + 1;
                $up->bind_param('ii', $p, $sid2);
                $up->execute();
            }
        } else {
            http_json(400, ['error' => '未知操作']);
        }
        http_json(200, ['ok' => true]);
        break;

    case 'admin_storage_test':
        $u = require_login(); require_admin($u);
        $s = storage_get((int)($_POST['id'] ?? 0));
        if (!$s) http_json(404, ['error' => '存储不存在']);
        $dav = storage_dav($s);
        $st = $dav->stat(trim((string)$s['root'], '/'));
        if ($st && !empty($st['isDir'])) {
            http_json(200, ['ok' => true, 'msg' => '连接正常，挂载「' . $s['root'] . '」可访问']);
        }
        http_json(500, ['error' => '连接失败：挂载「' . $s['root'] . '」不可访问' .
            ($dav->lastError !== '' ? '（' . $dav->lastError . '）' : '')]);
        break;

    default:
        http_json(404, ['error' => '未知操作: ' . $act]);
}
