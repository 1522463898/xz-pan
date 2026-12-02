<?php
/**
 * 安装器：首次访问创建数据库表、写入默认配置、创建管理员账号。
 * 完成后会生成 .installed 标记，再次访问将被拦截（防重装）。
 * 部署步骤：把本目录放到支持 PHP+MySQL 的网站根目录，浏览器打开 install.php。
 */
require_once __DIR__ . '/config.php';

$installedFlag = __DIR__ . '/.installed';
if (file_exists($installedFlag)) {
    die('<p style="font-family:sans-serif">网盘已安装。如需重装，请先删除目录下的 <code>.installed</code> 文件。</p>');
}

$error = '';
$done = false;

// 建表语句
$schema = [
    "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL UNIQUE,
        name VARCHAR(64) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        pass VARCHAR(255) NOT NULL,
        is_admin TINYINT(1) NOT NULL DEFAULT 0,
        member_until DATETIME NULL,
        package_id INT NULL,
        storage_id INT NOT NULL DEFAULT 0 COMMENT '当前存储（新文件写入目标）',
        storages_used TEXT NULL COMMENT '数据分布过的存储 id（JSON 数组）',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS storages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(64) NOT NULL DEFAULT '',
        root VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'OpenList 挂载名',
        url VARCHAR(512) NOT NULL DEFAULT '' COMMENT '留空=用全局 WebDAV 地址',
        user VARCHAR(190) NOT NULL DEFAULT '' COMMENT '留空=用全局账号',
        pass VARCHAR(190) NOT NULL DEFAULT '' COMMENT '留空=用全局密码',
        capacity_bytes BIGINT NOT NULL DEFAULT 0 COMMENT '容量，0=不限',
        used_bytes BIGINT NOT NULL DEFAULT 0 COMMENT '本站累计写入量（近似）',
        priority INT NOT NULL DEFAULT 1 COMMENT '越小越优先',
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS email_codes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL,
        code VARCHAR(12) NOT NULL,
        scene VARCHAR(20) NOT NULL DEFAULT 'reg',
        used TINYINT(1) NOT NULL DEFAULT 0,
        expire DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS packages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(64) NOT NULL,
        days INT NOT NULL DEFAULT 30,
        quota_mb INT NOT NULL DEFAULT 10240,
        price DECIMAL(10,2) NOT NULL DEFAULT 0,
        description VARCHAR(255) NOT NULL DEFAULT '',
        sort INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS cards (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(64) NOT NULL,
        package_id INT NOT NULL,
        status TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0未使用 1已用',
        used_by INT NULL,
        used_at DATETIME NULL,
        batch VARCHAR(32) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_code (code),
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS config (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v TEXT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    "CREATE TABLE IF NOT EXISTS shares (
        id INT AUTO_INCREMENT PRIMARY KEY,
        token VARCHAR(64) NOT NULL,
        user_id INT NOT NULL,
        path VARCHAR(1024) NOT NULL COMMENT '相对用户根的路径',
        is_dir TINYINT(1) NOT NULL DEFAULT 0,
        password VARCHAR(64) NULL,
        expire DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_token (token),
        KEY idx_token (token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminUser = preg_replace('/[^\w\-]/', '', $_POST['user'] ?? 'admin') ?: 'admin';
    $adminPass = $_POST['pass'] ?? 'admin123';
    if (strlen($adminPass) < 6) $error = '管理员密码至少 6 位';
    else {
        if (function_exists('mysqli_report')) @mysqli_report(MYSQLI_REPORT_OFF);
        $conn = null;
        try { $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT); }
        catch (Throwable $e) { $conn = null; }
        if (!$conn || !empty($conn->connect_error)) {
            $error = '数据库连不上：' . ($conn ? $conn->connect_error : '服务器拒绝连接，请检查 config.php 里的 DB_HOST / DB_PORT / DB_USER / DB_PASS');
        } else {
            $conn->set_charset('utf8mb4');
            if (!$conn->select_db(DB_NAME)) {
                $conn->query("CREATE DATABASE " . DB_NAME . " CHARACTER SET utf8mb4");
                $conn->select_db(DB_NAME);
            }
            foreach ($schema as $s) {
                if (!$conn->query($s)) { $error = '建表失败：' . $conn->error; break; }
            }
            if (!$error) {
                // 默认配置
                $def = [
                    'site_name' => SITE_NAME,
                    'ol_url' => OL_URL,
                    'ol_user' => OL_USER,
                    'ol_pass' => OL_PASS,
                    'ol_folder' => OL_FOLDER,
                    'free_quota_mb' => (string)FREE_QUOTA_MB,
                    'register_open' => (string)REGISTER_OPEN,
                    'mail_host' => MAIL_HOST,
                    'mail_port' => (string)MAIL_PORT,
                    'mail_secure' => MAIL_SECURE,
                    'mail_user' => MAIL_USER,
                    'mail_pass' => MAIL_PASS,
                    'mail_from_name' => MAIL_FROM_NAME,
                    'mail_verify' => (string)MAIL_VERIFY,
                    'schema_ver' => '2',
                ];
                $ins = $conn->prepare("INSERT IGNORE INTO config(k,v) VALUES(?,?)");
                foreach ($def as $k => $v) { $ins->bind_param('ss', $k, $v); $ins->execute(); }

                // 默认套餐（仅在没有套餐时插入）
                $cnt = $conn->query("SELECT COUNT(*) c FROM packages")->fetch_assoc()['c'];
                if ($cnt == 0) {
                    $conn->query("INSERT INTO packages(name,days,quota_mb,price,description,sort) VALUES
                        ('月度会员',30,10240,15.00,'基础会员，10GB 空间',1),
                        ('季度会员',90,30720,40.00,'季度会员，30GB 空间',2),
                        ('年度会员',365,102400,138.00,'年度会员，100GB 空间',3)");
                }

                // 管理员账号（不存在则创建），并记录为「超级管理员」（身份不可被取消）
                $sid = 0;
                $chk = $conn->prepare("SELECT id FROM users WHERE username=?");
                $chk->bind_param('s', $adminUser);
                $chk->execute();
                $existRow = $chk->get_result()->fetch_assoc();
                if (!$existRow) {
                    $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                    $adminName = '管理员';
                    $ins2 = $conn->prepare("INSERT INTO users(username,name,pass,is_admin) VALUES(?,?,?,1)");
                    $ins2->bind_param('sss', $adminUser, $adminName, $hash);
                    $ins2->execute();
                    $sid = (int)$ins2->insert_id;
                } else {
                    $sid = (int)$existRow['id'];
                    $mkadm = $conn->prepare("UPDATE users SET is_admin=1 WHERE id=?");
                    $mkadm->bind_param('i', $sid);
                    $mkadm->execute();
                }
                if ($sid > 0) {
                    $sidStr = (string)$sid;
                    $setSid = $conn->prepare("INSERT INTO config(k,v) VALUES('super_admin_id',?) ON DUPLICATE KEY UPDATE v=?");
                    $setSid->bind_param('ss', $sidStr, $sidStr);
                    $setSid->execute();
                }
                @file_put_contents($installedFlag, date('c'));
                $done = true;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>网盘安装</title>
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="stylesheet" href="assets/vendor/tailwind.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
</head>
<body class="font-sans bg-slate-100 text-slate-800 antialiased">
<div class="min-h-screen flex items-center justify-center p-5"
     style="background:radial-gradient(60% 60% at 15% 10%,#dbe7ff,transparent 60%),radial-gradient(55% 55% at 88% 88%,#ece4ff,transparent 60%),#f2f5fa">
  <div class="w-[392px] max-w-[94vw] bg-white rounded-3xl px-8 py-7 shadow-[0_24px_60px_-28px_rgba(20,40,90,.45)] ring-1 ring-slate-100">
    <img src="assets/logo.png" alt="" class="w-13  rounded-2xl mb-3.5 shadow-[0_10px_24px_-10px_rgba(59,108,255,.9)]"
         style="width:52px;height:52px">
    <h1 class="m-0 mb-1.5 text-xl font-bold flex items-center gap-2">
      <i class="fa-solid fa-cloud-arrow-up text-brand-500"></i>网盘安装向导</h1>
    <p class="m-0 mb-4 text-[13px] text-slate-400">
      数据库：<?= DB_NAME ?> ｜ 账号：<?= DB_USER ?>（密码见 config.php）</p>

    <?php if ($done): ?>
      <div class="flex items-center gap-2 px-4 py-3 rounded-xl bg-green-50 text-green-700 text-sm font-semibold">
        <i class="fa-solid fa-circle-check"></i>安装完成！</div>
      <div class="flex gap-2.5 mt-4">
        <a href="index.php" class="flex-1 text-center px-4 py-2.5 rounded-xl border-0 text-white text-sm font-bold no-underline
           bg-gradient-to-br from-brand-500 to-accent-500 hover:brightness-105 transition">
          <i class="fa-solid fa-hard-drive mr-1"></i>进入网盘</a>
        <a href="admin/" class="flex-1 text-center px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-700
           text-sm font-bold no-underline hover:bg-slate-50 transition">
          <i class="fa-solid fa-gear mr-1"></i>进入后台</a>
      </div>
    <?php else: ?>
      <?php if ($error): ?>
        <div class="flex items-start gap-2 px-4 py-3 rounded-xl bg-red-50 text-red-600 text-[13px] mb-3">
          <i class="fa-solid fa-triangle-exclamation mt-0.5"></i><span><?= htmlspecialchars($error) ?></span></div>
      <?php endif; ?>
      <form method="post">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5 mt-3">管理员用户名</label>
        <input name="user" value="admin" required
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5 mt-3">管理员密码（≥6 位）</label>
        <input name="pass" type="text" value="admin123" required
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
        <button type="submit" class="w-full mt-5 py-3 rounded-xl border-0 text-white text-[15px] font-bold cursor-pointer
                bg-gradient-to-br from-brand-500 to-accent-500 shadow-[0_12px_26px_-10px_rgba(59,108,255,.85)]
                hover:brightness-105 transition">
          <i class="fa-solid fa-wand-magic-sparkles mr-1.5"></i>安装并创建管理员</button>
      </form>
      <p class="m-0 mt-4 text-[12px] text-slate-400 leading-relaxed">
        提示：OpenList 连接、网盘根文件夹（<b><?= htmlspecialchars(OL_FOLDER) ?></b>）、发信邮箱均已在 config.php 预设，
        安装后可在后台「系统设置 / 邮件设置」修改。<br>
        <span class="text-amber-600"><i class="fa-solid fa-shield-halved"></i>
        这里创建的管理员是<b>超级管理员</b>，其管理员身份之后不可被取消。</span></p>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
