<?php
/**
 * 网盘配置文件
 * --------------------------------------------------------------
 * 部署前请按你的服务器环境修改下面几项：
 *   - DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS
 *   - OpenList 默认连接（后台「系统设置」里也能改）
 *   - 邮件（注册验证码）默认连接（后台「邮件设置」里也能改）
 *
 * ⚠️ 安全提示：不要把真实的数据库密码、OpenList 密码、邮箱授权码提交到 Git。
 *    本文件在仓库中只保留占位值，部署时在你自己的服务器上填写。
 */

// ===== 数据库（MySQL）=====
define('DB_HOST', '127.0.0.1');   // 若数据库在远程，改成对应 IP/域名
define('DB_PORT', 3306);
define('DB_NAME', 'pan');         // 请先在 MySQL 里创建这个库：CREATE DATABASE pan CHARACTER SET utf8mb4;
define('DB_USER', 'pan');
define('DB_PASS', '');            // 填写你的数据库密码

// ===== 会话 =====
define('SESSION_NAME', 'pan_sess');

// ===== OpenList 默认连接（后台可改）=====
// WebDAV 地址（注意结尾 /dav）
define('OL_URL',  'https://your-openlist.example.com/dav');
define('OL_USER', 'share');
define('OL_PASS', '');            // 填写 OpenList / WebDAV 密码
// 网盘根文件夹：必须是 OpenList 里的一个「挂载名」（123 / UC / baidu / quark / weiyun）。
// 【重要】/dav/ 根只是各挂载的虚拟列表，不可写（MKCOL 会返回 405），所以这里不能留空，
//         否则用户目录建不出来，列表接口会报「读取目录失败 (404)」。
define('OL_FOLDER', 'quark');

// ===== 站点 =====
define('SITE_NAME', '我的网盘');
// 免费用户默认配额（MB）
define('FREE_QUOTA_MB', 1024);
// 是否开放注册（1=开放，0=仅管理员可建账号）
define('REGISTER_OPEN', 1);

// ===== 邮件（注册验证码发信）=====
define('MAIL_HOST', 'smtp.qq.com');
define('MAIL_PORT', 465);
define('MAIL_SECURE', 'ssl');             // ssl=465, tls=587
define('MAIL_USER', 'you@example.com');   // 发信邮箱
define('MAIL_PASS', '');                  // QQ 邮箱授权码（不是登录密码！）
define('MAIL_FROM_NAME', '我的网盘');
define('MAIL_VERIFY', 0);                 // 1=注册必须邮箱验证码；0=关闭验证
