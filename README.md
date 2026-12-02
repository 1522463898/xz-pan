# 网盘系统（PHP + MySQL + OpenList WebDAV）

文件全部存储在你的 **OpenList** 上（WebDAV 代理转发），**本机不落地**。
前端为单页应用，带流体玻璃（WebGL2 反应扩散 + 玻璃折射）登录/注册背景；后台为独立管理页。

---

## 一、目录结构

```
pan/
├── config.php              数据库 / OpenList / 邮件 的默认配置（部署前先改这里）
├── install.php             安装向导：建表 + 建管理员 + 写默认配置（跑完生成 .installed）
├── index.php               用户端（登录/注册 + 文件管理）
├── admin.php               后台管理（独立页面）
├── admin/index.php         让 /admin 与 /admin/ 都能打开后台
├── share.php               公开分享页（支持密码、有效期、文件夹多级浏览）
├── api.php                 统一接口入口（?act=xxx）
├── assets/
│   ├── fluidglass.js       登录页流体玻璃背景（从 fluidglass-main 提取的免构建版）
│   ├── logo.png            站点 Logo 192px（由 图标.png 缩放生成）
│   ├── favicon.png         浏览器标签图标 64px
│   ├── apple-touch-icon.png  iOS 主屏图标 180px
│   └── vendor/             TailwindCSS + Font Awesome（**已本地自托管**，不依赖外网 CDN）
│       ├── tailwind.js
│       └── fontawesome/{css,webfonts}
└── inc/
    ├── core.php            会话 / 数据库 / 配置 / 鉴权 / 路径助手 / 轻量迁移
    ├── webdav.php          WebDAV 客户端（PROPFIND / MKCOL / PUT / MOVE / COPY / DELETE / 流式下载）
    └── mailer.php          纯 PHP socket SMTP 发信（不依赖 composer）
```

---

## 二、部署步骤

1. **上传**：把 `pan/` 整个目录放到网站目录。
2. **改配置**：编辑 `config.php`
   - 数据库：`DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS`
   - OpenList：`OL_URL` / `OL_USER` / `OL_PASS` / **`OL_FOLDER`**
   - 邮件：`MAIL_USER`（发件邮箱）/ `MAIL_PASS`（**授权码**，不是登录密码）
3. **建库**（也可由安装器自动建）：`CREATE DATABASE pan CHARACTER SET utf8mb4;`
4. **打开安装**：`https://你的域名/pan/install.php` → 填管理员账号密码 → 提交。
5. **进入**：
   - 网盘：`https://你的域名/pan/index.php`
   - 后台：`https://你的域名/pan/admin/`（或 `/pan/admin.php`）

> 若网站根目录直接就是 `pan/` 的内容，则地址为 `/index.php`、`/admin/`。

---

## 三、⚠️ 最关键的一点：`OL_FOLDER` 不能留空

OpenList 的 WebDAV 根 `/dav/` **只是各存储挂载的虚拟列表，不可写**：

| 操作 | 结果 |
|---|---|
| `MKCOL /dav/新建文件夹/` | ❌ 405 Method Not Allowed |
| `MKCOL /dav/quark/新建文件夹/` | ✅ 201 Created |
| `MKCOL /dav/a/b/c/`（父目录不存在） | ❌ 409 Conflict |

所以网盘根文件夹**必须是真实挂载名**（`quark` / `baidu` / `UC` / `weiyun` / `123`）。
留空会导致 `user_root()` 变成 `用户名/`，用户目录建不出来，列表接口报
**「读取目录失败 (404)」**。

- 本系统已在 `config.php` 默认设为 `quark`；
- `ol_folder()` 逻辑：**后台配置非空则用后台的，为空自动回退到 `config.php` 的常量**，所以即使旧数据库里存的是空字符串也能正常工作；
- 后台「系统设置」里会列出所有可用挂载供选择，保存时会校验挂载是否真实存在。

---

## 四、用户与文件模型

- 用户有 **用户名（注册后不可改）** 和 **名称（可随时改）**；登录支持「用户名或邮箱」。
- **一个用户名 = 一个文件夹**：`{OL_FOLDER}/{用户名}/`，注册时自动创建。
  例如根文件夹设为 `quark`、用户名为 `xiaozhou`，则在 OpenList 里就是 `quark/xiaozhou/`。
- 后端会逐级 `MKCOL` 递归创建多级目录（`ensureDir`），自动处理「已存在(405)」。

**文件操作方式**：工具栏按钮，或对文件/文件夹**点右键**唤出上下文菜单
（打开/预览、下载、重命名、移动到、复制到、创建分享、删除；多选时为批量移动/删除）。
在空白处右键可「上传 / 新建文件夹 / 全选 / 刷新」。按 `Esc` 或点击别处关闭菜单。

---

## 五、邮件（注册验证码）

- 使用 **纯 socket SMTP**（`inc/mailer.php`），支持 `ssl(465)` 与 `starttls(587)`，`AUTH LOGIN`。
- QQ 邮箱：先在「QQ邮箱 → 设置 → 账户」开启 SMTP 服务，生成 **授权码**，填到 `MAIL_PASS`。
- 后台 →「邮件设置」可修改 SMTP 参数，并有 **发送测试邮件** 按钮。
- 注册流程：填邮箱 → 点「获取验证码」→ 收 6 位验证码 → 提交注册。
  - 同一邮箱 60 秒内限发 1 次，每小时上限 8 封，验证码 10 分钟有效。
  - 关掉「注册时必须填写邮箱验证码」即退回无验证码注册。

---

## 六、邮件相关数据库表

```sql
-- users 表新增
email VARCHAR(190) NOT NULL DEFAULT ''

-- 验证码表
CREATE TABLE email_codes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  code VARCHAR(12) NOT NULL,
  scene VARCHAR(20) NOT NULL DEFAULT 'reg',
  used TINYINT(1) NOT NULL DEFAULT 0,
  expire DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

> **老版本无需重装**：`inc/core.php` 里的 `db_migrate()` 会在首次访问时自动补齐
> `users.email` 列与 `email_codes` 表，并用 `config.schema_ver=2` 记录，只跑一次。

---

## 七、后台功能

| 模块 | 说明 |
|---|---|
| 概览 | 用户数 / 会员数 / 套餐数 / 未用卡密 / 分享数 |
| 系统设置 | 站点名称、开放注册、免费配额、WebDAV 地址账号密码、**网盘根文件夹（挂载下拉）** |
| 邮件设置 | SMTP 服务器 / 端口 / 加密方式 / 发件邮箱 / 授权码 / 是否强制验证码 / 测试发信 |
| 会员套餐 | 增删改（名称、天数、配额、价格、说明、排序） |
| 卡密 | 按套餐批量生成（1-500）、查看全部卡密及使用状态 |
| 用户 | 用户列表（含邮箱）、设为管理员、改昵称。**超级管理员**（安装时创建的那个）身份不可取消，勾选框已锁定并以盾牌标识 |

---

## 八、接口一览（`api.php?act=`）

**鉴权**：`login` `register` `send_code` `logout` `me` `profile`

**文件**：`list` `mkdir` `rename` `delete` `move` `copy` `upload` `download` `preview` `search` `space`

**分享**：`share_create` `share_my` `share_del`

**卡密**：`card_redeem`

**后台**：`admin_config` `admin_config_save` `mail_test` `admin_packages` `admin_package_save`
`admin_package_del` `admin_cards_gen` `admin_cards` `admin_users` `admin_user_save` `admin_stats`

---

## 九、常见问题

**Q：列表报「读取目录失败 (404)」**
A：`OL_FOLDER` 为空或填了不存在的挂载。到后台「系统设置」选一个真实挂载（如 `quark`）。

**Q：注册收不到验证码**
A：后台「邮件设置」点「发送测试邮件」看报错。常见原因：授权码填成了登录密码、SMTP 未开启、
服务器屏蔽了 465 端口（可改 `tls` + 587）。

**Q：分享文件夹进去后是空的 / 被当成文件**
A：旧版的 depth-0 解析 bug，已修复（改用 `WebDAV::stat()` 取自身条目）。更新 `inc/webdav.php` 即可。

**Q：点了分享没反应 / 返回 500**
A：旧版 `api.php` 把 `$isDir ? 1 : 0` 这种**表达式**直接传给了 `bind_param()`，
而 `bind_param` 的所有参数必须按引用传递（只能是变量），会抛
`Argument #4 cannot be passed by reference` 致命错误 → 分享必然 500。已修复。

**Q：分享的文件夹进去后无法返回上一级**
A：旧版没有面包屑。现已加入「← 上一级」与可点击路径导航。

**Q：分享文件夹被当成文件 / 点进去直接下载**
A：旧版用 `propfind($rel, 0)` 判断类型，而该调用会跳过「自身」条目导致 `items[0]` 不存在、
`isDir` 恒为 false。现已改用 `WebDAV::stat()` **运行时判定真实类型**，
即使数据库里 `is_dir` 记错也能正常打开。

**Q：登录页背景又糊、图案又大**
A：仿真分辨率太低。原版 fluidglass 是把仿真跑到接近画布尺寸的，早期版本这里写死了
`maxSide=512`，等于把图案放大约 4 倍 → 又糊又"大"。现在 `fluidglass.js` 改为
**跟随画布尺寸**（`scale = clamp(0.4, 0.8, 1024/min(w,h)*dpr)`），并用总像素预算兜住性能
（桌面 120 万 / 移动 38 万）；若实测帧耗时偏高会自动减少迭代次数（最多两次）。
需要更清晰可以把 `simBudget` 调大（例如 `FluidGlass.init(el,{simBudget:2200000})`）。

**Q：登录页背景是纯色渐变，没有流体效果**
A：说明浏览器不支持 WebGL2 浮点渲染（或开启了「减少动态效果」），已自动降级为 CSS 动态渐变，功能不受影响。另外确认 `assets/fluidglass.js` 已上传（404 时会静默降级）。


**Q：数据库连不上时页面白屏**
A：已修复。`inc/core.php` 会捕获 mysqli 异常并设置 `DB_OK=false`，页面会给出友好提示。

**Q：界面能看到，但按钮全都点不动、背景也没有**
A：内联 JS 有语法错误（整段脚本不执行）。跑 `php 网盘自检.php` 定位，见「开发注意 5」。

**Q：打开根域名 `https://你的域名/` 什么都没有**
A：先确认网盘文件放在哪一层：
- 若网站根目录**就是**网盘目录 → 访问 `/` 即可；
- 若网盘在 `/pan/` 子目录 → 必须访问 `/pan/`，根目录是别的程序。

要么把 `pan/` 里的文件移到网站根目录，要么把网站的运行目录（Nginx 的 `root` / 宝塔的「网站目录」）改成 `pan` 这一层。

**Q：TailwindCSS 和 Font Awesome 是走 CDN 吗？**
A：不。已全部下载到 `assets/vendor/` **本地自托管**（Tailwind 的浏览器版 JIT + Font Awesome 6.5.2 含 woff2 字体），
所以不依赖外网、国内访问也稳定，离线可用。将来要换成编译版 Tailwind 只需替换 `assets/vendor/tailwind.js` 为一个 CSS 文件并改 `<link>`。

---

## 十、安全说明

- 密码使用 `password_hash()`（bcrypt）存储。
- 所有 SQL 使用预处理 + `bind_param`（参数均为变量）。
- 路径经 `safe_rel()` 过滤，拒绝 `..` 穿越；分享页额外校验目标必须在分享范围内。
- 分享目录浏览做了越权防护；验证码校验使用 `hash_equals()` 防时序攻击。
- 建议生产环境为站点启用 HTTPS。

---

## 十一、开发注意（本项目踩过的坑）

### 1. `bind_param()` 只能传「变量」，不能传表达式
这是本项目最隐蔽的一类致命错误（曾经导致分享功能一用就 500）：

```php
// ❌ Error: Argument #4 cannot be passed by reference
$st->bind_param('sisiss', $token, $uid, $rel, $isDir ? 1 : 0, $pw, $expire);
$st->bind_param('i', (int)$id);

// ✅ 先赋值给变量
$flag = $isDir ? 1 : 0;
$st->bind_param('sisiss', $token, $uid, $rel, $flag, $pw, $expire);

$id2 = (int)$id;
$st->bind_param('i', $id2);
```

> 数组元素（`$row['id']`）是可以的，变量和数组元素都能按引用传递。
> 另外 `bind_param()` 返回 `bool`，**不能链式调用**：
> `->bind_param(...)->execute()` 会报 `Call to a member function execute() on bool`。

### 2. OpenList 的 WebDAV 返回码对照

| 场景 | 返回 |
|---|---|
| MKCOL 新建成功 | `201` |
| MKCOL 目标已存在 | `405` |
| MKCOL 父目录缺失 | `409` |
| PROPFIND 成功 | `207` |
| 路径不存在 | `404` |

### 3. 更换站点图标

把新的 `图标.png` 放进 `pan/` 目录，然后重新生成三个尺寸：

```bash
php -r '$i=imagecreatefrompng("图标.png");
foreach(["favicon.png"=>64,"apple-touch-icon.png"=>180,"logo.png"=>192] as $n=>$s){
  $d=imagecreatetruecolor($s,$s);
  imagealphablending($d,false); imagesavealpha($d,true);
  imagecopyresampled($d,$i,0,0,0,0,$s,$s,imagesx($i),imagesy($i));
  imagepng($d,"assets/".$n,9);
}'
```

### 4. 分享链接的 `inline` 参数

`inline=1` → 浏览器内预览；`inline=0`、留空或任何其它值 → 作为附件下载。
判断时**不能用 `isset($_GET['inline'])`**（对 `inline=0` 也返回 true）。

### 5. ⚠️ JS 语法错误会让「整个页面全废」

`index.php` / `admin.php` 的页面逻辑全在一个内联 `<script>` 里。
只要里面**任何一处**语法非法，**整段脚本都不会执行** → 所有函数未定义 →
表现为「界面能看到、但按钮全都点不动、背景也初始化不了」，而且 PHP 侧完全看不出问题。

真实案例：对象字面量键名 `7z:'🗜️'` —— 键名以数字开头是**非法标识符**，
必须写成 `'7z':'🗜️'`。

**用项目根目录的 `网盘自检.php` 检查**（它会渲染页面、把内联 JS 抽出来交给 node 做语法校验）：

```bash
php 网盘自检.php
```

输出示例：
```
1. PHP 语法检查          → 10 个文件全 ✓
2. 渲染后内联 JS 语法    → index.php ✓ 2 段 / admin.php ✓ 2 段 ...
全部检查通过 ✅
```

### 6. 超级管理员

- 安装时创建的管理员会被写入 `config.super_admin_id`，是**超级管理员**。
- 后台「用户」里该账号显示 🛡 **超级管理员**，勾选框锁定、不可取消。
- 后端 `admin_user_save` 有三重保护：
  1. 不允许取消超级管理员的管理员身份；
  2. 不允许取消自己的管理员身份；
  3. **只有显式提交 `is_admin` 时才改管理员身份** —— 否则「只改昵称」会把对方顺带降权（旧版就有这个坑）。
- 老库无需重装：`db_migrate()`（schema_ver=3）会自动把最早创建的管理员登记为超级管理员。



---

## 十二、开源协议

本项目采用 **CC BY-NC-SA 4.0（署名—非商业性使用—相同方式共享 4.0 国际）** 许可：

- ✅ 可以复制、分发、修改（二改）
- ✅ 修改后的作品必须以相同协议开源
- ❌ 不可以用于商业目的
- ✅ 必须保留原作者署名与协议说明

完整协议见 [LICENSE](LICENSE)，或访问 <https://creativecommons.org/licenses/by-nc-sa/4.0/>。

> 说明：该许可允许学习、修改与非商业分发，但不属于 OSI 定义的开源许可；如需商业使用，请先联系作者获得授权。

Copyright (c) 2026 XZ Studio