<?php
/**
 * 公共引导文件：会话、数据库、配置加载、鉴权与路径助手
 * 被 index.php / admin.php / api.php / share.php / install.php 包含。
 */
require_once __DIR__ . '/../config.php';

session_name(SESSION_NAME);
if (session_status() === PHP_SESSION_NONE) session_start();

if (!defined('CORE_LOADED')) {
    define('CORE_LOADED', 1);
    require_once __DIR__ . '/webdav.php';

    $GLOBALS['DB_OK'] = false;
    $GLOBALS['DB_ERR'] = '';
    $conn = null;
    if (function_exists('mysqli_report')) @mysqli_report(MYSQLI_REPORT_OFF);
    try {
        $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        if ($conn && empty($conn->connect_error)) {
            $conn->set_charset('utf8mb4');
            $GLOBALS['DB_OK'] = true;
        } else {
            $GLOBALS['DB_ERR'] = $conn ? (string)$conn->connect_error : '无法创建数据库连接';
        }
    } catch (Throwable $e) {
        $conn = null;
        $GLOBALS['DB_ERR'] = $e->getMessage();
    }
    $GLOBALS['conn'] = $conn;

    // 加载后台配置表
    $CFG = [];
    if ($GLOBALS['DB_OK']) {
        $r = @$conn->query("SELECT k,v FROM config");
        if ($r) while ($row = $r->fetch_assoc()) $CFG[$row['k']] = $row['v'];
    }
    $GLOBALS['CFG'] = $CFG;

    function db() { return $GLOBALS['conn']; }
    function cfg($k, $def = null) {
        $v = $GLOBALS['CFG'][$k] ?? null;
        return ($v === null || $v === '') ? $def : $v;
    }

    function http_json($code, $data) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($code);
        $out = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($out === false) {
            // 常见原因：数据库里存了非 UTF-8 的内容（例如乱码文件名）
            $out = json_encode([
                'error' => '数据编码异常，无法输出 JSON：' . json_last_error_msg(),
            ], JSON_UNESCAPED_UNICODE);
        }
        echo $out;
        exit;
    }

    function cur_user() {
        if (empty($_SESSION['uid'])) return null;
        $s = db()->prepare("SELECT * FROM users WHERE id=?");
        $s->bind_param('i', $_SESSION['uid']);
        $s->execute();
        return $s->get_result()->fetch_assoc();
    }

    function require_login() {
        $u = cur_user();
        if (!$u) http_json(401, ['error' => '请先登录']);
        return $u;
    }

    function require_admin($u) {
        if (empty($u['is_admin'])) http_json(403, ['error' => '需要管理员权限']);
    }

    function is_member($u) {
        return !empty($u['member_until']) && strtotime($u['member_until']) > time();
    }

    function member_label($u) {
        return is_member($u)
            ? '会员（至 ' . date('Y-m-d', strtotime($u['member_until'])) . '）'
            : '普通用户';
    }

    /**
     * 网盘根文件夹（OpenList 挂载名）。
     * 优先用后台配置；为空则回退到 config.php 的 OL_FOLDER 常量。
     * 【重要】不能返回空字符串——/dav 根不可写，内核会因此建不了用户目录。
     */
    function ol_folder() {
        $f = trim((string)($GLOBALS['CFG']['ol_folder'] ?? ''));
        if ($f === '') $f = trim((string)OL_FOLDER);
        return trim($f, '/');
    }

    /** 全局默认 WebDAV（后台「系统设置」的地址/账号；存储条目留空时也用它） */
    function global_dav() {
        return new WebDAV(cfg('ol_url', OL_URL), cfg('ol_user', OL_USER), cfg('ol_pass', OL_PASS));
    }

    // ---------------- 多网盘存储池 ----------------
    /**
     * 一个「存储」= OpenList 里的一个挂载（root），可整体覆盖 WebDAV 地址/账号。
     * 按优先级从小到大使用；capacity_bytes=0 表示不限容量；
     * used_bytes 是本站累计写入量（近似值：上传/复制累加、删文件扣减，删文件夹不扣，可后台手动校正）。
     *
     * 分配与切换规则：
     *   - 新注册用户 → 分配到第一个「未满」的存储；
     *   - 上传时当前存储已满 → 自动切换到下一个有空间的存储（老文件仍在原存储，
     *     列表会把用户所有用过的存储合并展示，所以旧文件不会丢、照样可见）。
     */

    function storage_get($id) {
        $id = (int)$id;
        if ($id <= 0 || empty($GLOBALS['DB_OK'])) return null;
        $s = db()->prepare("SELECT * FROM storages WHERE id=?");
        if (!$s) return null;
        $s->bind_param('i', $id);
        $s->execute();
        return $s->get_result()->fetch_assoc();
    }

    /** 全部存储（按优先级从小到大） */
    function storages_all($onlyEnabled = false) {
        if (empty($GLOBALS['DB_OK'])) return [];
        $r = @db()->query("SELECT * FROM storages" . ($onlyEnabled ? " WHERE enabled=1" : "") . " ORDER BY priority ASC, id ASC");
        $out = [];
        if ($r) while ($row = $r->fetch_assoc()) $out[] = $row;
        return $out;
    }

    /** 是否已满（容量为 0 = 不限，永远不满） */
    function storage_full($s) {
        $cap = (int)($s['capacity_bytes'] ?? 0);
        return $cap > 0 && (int)($s['used_bytes'] ?? 0) >= $cap;
    }

    /** 某存储的 WebDAV 实例（url/user/pass 留空时用全局默认） */
    function storage_dav($s) {
        $url  = trim((string)($s['url'] ?? ''));
        $user = trim((string)($s['user'] ?? ''));
        $pass = (string)($s['pass'] ?? '');
        return new WebDAV(
            $url  !== '' ? $url  : cfg('ol_url', OL_URL),
            $user !== '' ? $user : cfg('ol_user', OL_USER),
            $pass !== '' ? $pass : cfg('ol_pass', OL_PASS)
        );
    }

    /** 存储中某用户的根目录（一个用户名=一个文件夹） */
    function storage_user_root($s, $username) {
        $r = trim((string)($s['root'] ?? ''), '/');
        return ($r !== '' ? $r . '/' : '') . $username . '/';
    }

    /** 用户的数据分布在哪些存储（当前存储排最前，其余按开始使用顺序） */
    function user_storages($u) {
        $ids = [];
        $cid = (int)($u['storage_id'] ?? 0);
        if ($cid > 0) $ids[] = $cid;
        $j = json_decode((string)($u['storages_used'] ?? ''), true);
        if (is_array($j)) foreach ($j as $x) {
            $x = (int)$x;
            if ($x > 0 && !in_array($x, $ids, true)) $ids[] = $x;
        }
        $out = [];
        foreach ($ids as $id) {
            $s = storage_get($id);
            if ($s) $out[] = $s;   // 存储被删除时安静跳过，不影响其它存储的文件
        }
        return $out;
    }

    /** 用户当前存储（新文件写入目标）；未设置时按优先级现分配 */
    function user_current_storage($u) {
        $s = storage_get((int)($u['storage_id'] ?? 0));
        if ($s) return $s;
        $p = pick_storage_with_space();
        if ($p) user_set_storage((int)$u['id'], (int)$p['id']);
        return $p;
    }

    /** 设置用户当前存储，并把该存储并入 storages_used（合并展示用） */
    function user_set_storage($uid, $sid) {
        $uid = (int)$uid;
        $sid = (int)$sid;
        if ($uid <= 0 || $sid <= 0) return;
        $g = db()->prepare("SELECT storages_used FROM users WHERE id=?");
        $g->bind_param('i', $uid);
        $g->execute();
        $row = $g->get_result()->fetch_assoc();
        $ids = [];
        $j = json_decode((string)($row['storages_used'] ?? ''), true);
        if (is_array($j)) foreach ($j as $x) { $x = (int)$x; if ($x > 0) $ids[] = $x; }
        if (!in_array($sid, $ids, true)) $ids[] = $sid;
        $json = json_encode(array_values($ids));
        $up = db()->prepare("UPDATE users SET storage_id=?, storages_used=? WHERE id=?");
        $up->bind_param('isi', $sid, $json, $uid);
        $up->execute();
    }

    /** 按优先级找一个「未满且启用」的存储；找不到返回 null（= 全满了） */
    function pick_storage_with_space() {
        foreach (storages_all(true) as $s) {
            if (!storage_full($s) && trim((string)$s['root']) !== '') return $s;
        }
        return null;
    }

    /**
     * 定位某个相对路径在用户的哪个存储上。
     * 逐个 stat 用户用过的存储，命中即返回 ['storage'=>行, 'dav'=>WebDAV, 'root'=>用户根, 'stat'=>元信息]。
     */
    function resolve_user_path($u, $rel) {
        $rel = trim(str_replace('\\', '/', (string)$rel), '/');
        foreach (user_storages($u) as $s) {
            $dav = storage_dav($s);
            $root = storage_user_root($s, $u['username']);
            $st = $dav->stat(rtrim($root . $rel, '/'));
            if ($st) return ['storage' => $s, 'dav' => $dav, 'root' => $root, 'stat' => $st];
        }
        return null;
    }

    /** 存储用量增减（字节，可为负；不会减成负数） */
    function storage_used_add($sid, $delta) {
        $sid = (int)$sid;
        $delta = (int)$delta;
        if ($sid <= 0 || $delta === 0) return;
        $s = db()->prepare("UPDATE storages SET used_bytes = GREATEST(0, used_bytes + ?) WHERE id=?");
        $s->bind_param('ii', $delta, $sid);
        $s->execute();
    }

    /** 校验相对路径，禁止 .. 穿越；返回净化后的路径或 false */
    function safe_rel($rel) {
        $rel = str_replace('\\', '/', (string)$rel);
        $rel = ltrim($rel, '/');
        if (strpos($rel, '..') !== false) return false;
        return $rel;
    }

    /** 文件名净化：去掉非法字符，保留 Unicode 文件名 */
    function safe_name($name) {
        $name = trim((string)$name);
        $name = str_replace(["/", "\\", "\0", "\x1A"], '', $name);
        $name = preg_replace('/^\.+/', '', $name); // 不允许以 . 开头（隐藏/特殊）
        return $name === '' ? false : $name;
    }

    /** 用户配额（字节）：会员用套餐配额，否则用免费配额 */
    function user_quota_bytes($u) {
        if (is_member($u) && !empty($u['package_id'])) {
            $s = db()->prepare("SELECT quota_mb FROM packages WHERE id=?");
            $s->bind_param('i', $u['package_id']);
            $s->execute();
            $row = $s->get_result()->fetch_assoc();
            if ($row) return (int)$row['quota_mb'] * 1024 * 1024;
        }
        return (int)cfg('free_quota_mb', FREE_QUOTA_MB) * 1024 * 1024;
    }

    /** 生成随机令牌/卡密 */
    function rand_token($len = 24) {
        return bin2hex(random_bytes((int)ceil($len / 2)));
    }

    // ---------------- 邮件 ----------------
    /** 读取邮件配置（后台可覆盖） */
    function mail_cfg() {
        return [
            'host'   => cfg('mail_host', MAIL_HOST),
            'port'   => (int)cfg('mail_port', MAIL_PORT),
            'secure' => cfg('mail_secure', MAIL_SECURE),
            'user'   => cfg('mail_user', MAIL_USER),
            'pass'   => cfg('mail_pass', MAIL_PASS),
            'from'   => cfg('mail_from_name', MAIL_FROM_NAME),
            'verify' => (int)cfg('mail_verify', MAIL_VERIFY),
        ];
    }

    /** 发信；失败原因写入 $GLOBALS['_MAIL_ERR'] */
    function send_mail($to, $subject, $html, $toName = '') {
        require_once __DIR__ . '/mailer.php';
        $m = mail_cfg();
        $mailer = new Mailer($m['host'], $m['port'], $m['secure'], $m['user'], $m['pass'], $m['from']);
        $ok = $mailer->send($to, $subject, $html, $toName);
        $GLOBALS['_MAIL_ERR'] = $mailer->lastError;
        return $ok;
    }

    // ---------------- 超级管理员 ----------------
    /**
     * 超级管理员 ID：安装时创建的首个管理员，其管理员身份不可被取消。
     * 老库没有这条记录时，自动取「最早创建的管理员」并写入 config，之后固定不变。
     */
    function super_admin_id() {
        $id = (int)($GLOBALS['CFG']['super_admin_id'] ?? 0);
        if ($id > 0) return $id;
        if (empty($GLOBALS['DB_OK'])) return 0;
        $r = @db()->query("SELECT id FROM users WHERE is_admin=1 ORDER BY id ASC LIMIT 1");
        if ($r && ($row = $r->fetch_assoc())) {
            $id = (int)$row['id'];
            $vs = (string)$id;
            $set = @db()->prepare("INSERT INTO config(k,v) VALUES('super_admin_id',?) ON DUPLICATE KEY UPDATE v=?");
            if ($set) { $set->bind_param('ss', $vs, $vs); @$set->execute(); }
            $GLOBALS['CFG']['super_admin_id'] = $vs;
            return $id;
        }
        return 0;
    }

    /** 是否超级管理员 */
    function is_super_admin($id) {
        $sid = super_admin_id();
        return $sid > 0 && (int)$id === $sid;
    }

    // ---------------- 轻量迁移 ----------------
    /** 老库自动补齐（靠 config.schema_ver 记录，只往前跑） */
    function db_migrate() {
        if (empty($GLOBALS['DB_OK'])) return;
        $conn = db();
        $ver = (int)($GLOBALS['CFG']['schema_ver'] ?? 0);
        if ($ver >= 5) return;

        if ($ver < 2) {
            @$conn->query("CREATE TABLE IF NOT EXISTS email_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL,
                code VARCHAR(12) NOT NULL,
                scene VARCHAR(20) NOT NULL DEFAULT 'reg',
                used TINYINT(1) NOT NULL DEFAULT 0,
                expire DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $has = @$conn->query("SHOW COLUMNS FROM users LIKE 'email'");
            if ($has && $has->num_rows === 0) {
                @$conn->query("ALTER TABLE users ADD COLUMN email VARCHAR(190) NOT NULL DEFAULT '' AFTER name");
            }
        }
        if ($ver < 3) super_admin_id();   // 补齐超级管理员记录

        if ($ver < 5) {
            // ===== 多网盘存储池 =====
            @$conn->query("CREATE TABLE IF NOT EXISTS storages (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $h1 = @$conn->query("SHOW COLUMNS FROM users LIKE 'storage_id'");
            if ($h1 && $h1->num_rows === 0) {
                @$conn->query("ALTER TABLE users ADD COLUMN storage_id INT NOT NULL DEFAULT 0 AFTER package_id");
            }
            $h2 = @$conn->query("SHOW COLUMNS FROM users LIKE 'storages_used'");
            if ($h2 && $h2->num_rows === 0) {
                @$conn->query("ALTER TABLE users ADD COLUMN storages_used TEXT NULL AFTER storage_id");
            }
            // 用现有 OpenList 配置种入「默认存储」
            $hasSto = @$conn->query("SELECT id FROM storages LIMIT 1");
            if ($hasSto && $hasSto->num_rows === 0) {
                $name = '默认网盘';
                $root = ol_folder();
                $url  = (string)cfg('ol_url', OL_URL);
                $user = (string)cfg('ol_user', OL_USER);
                $pass = (string)cfg('ol_pass', OL_PASS);
                $ins = @$conn->prepare("INSERT INTO storages(name,root,url,user,pass,capacity_bytes,used_bytes,priority,enabled) VALUES(?,?,?,?,?,0,0,1,1)");
                if ($ins) {
                    $ins->bind_param('sssss', $name, $root, $url, $user, $pass);
                    $ins->execute();
                }
            }
            // 所有还没分配存储的用户（含老用户）→ 指到第一个存储
            $first = @$conn->query("SELECT id FROM storages ORDER BY priority ASC, id ASC LIMIT 1");
            if ($first && ($fr = $first->fetch_assoc())) {
                $sid = (int)$fr['id'];
                $json = json_encode([$sid]);
                $up = @$conn->prepare("UPDATE users SET storage_id=?, storages_used=? WHERE storage_id=0");
                if ($up) { $up->bind_param('is', $sid, $json); $up->execute(); }
            }
            // 已放弃 APP：相关表直接清理
            @$conn->query("DROP TABLE IF EXISTS app_versions");
            @$conn->query("DROP TABLE IF EXISTS app_notices");
        }

        super_admin_id();   // 保底补齐
        @$conn->query("INSERT INTO config(k,v) VALUES('schema_ver','5') ON DUPLICATE KEY UPDATE v='5'");
        $GLOBALS['CFG']['schema_ver'] = '5';
    }
    db_migrate();
}
