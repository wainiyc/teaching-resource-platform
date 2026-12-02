# AI 接管文档

> 适用对象：零上下文的 AI 或新维护者。目标：30 分钟内定位入口、构建、运行、测试。
> 本文档基于 2026-12-02 对旧项目 `D:\Workbuddy\教学资源系统 PHP 版` 的实际勘察生成；运行时相关结论本机无法验证，已标注「待确认」。

## 0. 30 秒速览

- **项目**：林西县第二小学教学资源平台 PHP 版 — 自托管教学资源展示与管理系统。
- **技术栈**：原生 PHP 8.x（`pdo_mysql`/`fileinfo`/`mbstring`）、MySQL 5.7/8.0、Nginx + PHP-FPM、frp 内网穿透；无 Composer、无构建步骤。
- **Web 根**：`src/`。部署时把 `src/` 下全部内容放到站点根目录（或子目录）。
- **入口**：前台 `src/index.html`；后台 `src/admin.html`；初始化 `src/init.html`；API 单入口 `src/api/index.php`。
- **初始化**：访问 `init.html` 填 9 项配置 → 测试连接 → 开始初始化；生成 `config.json` 与 5 张表。
- **构建**：无构建系统；部署包为 `src/` 内容的 zip。
- **运行**：Web 根 + Nginx 防护规则 + 初始化向导（本机未验证，待确认）。
- **测试**：`python tests/selfcheck.py`（六场景静态自检）。
- **当前版本**：`2.0.0`（构建 2026-11-10），接口 `api/version` 与响应头 `X-App-Version`。
- **硬约束**：**U0 写代码前须明确同意**；`config.json` 与 `storage/` 禁止 Web 访问；版本只增不改。

## 1. 文档来源与差异说明

| 文档 | 判定 | 处理 |
| --- | --- | --- |
| `部署/部署说明.md`（旧，150 行） | **部分可用** | 迁移为 `docs/使用说明.md` 并保留原文；已覆盖版本基线、交付物、环境、宝塔部署、Nginx 配置、初始化、接口清单、功能对照、升级排障、更新记录 |
| 缺口：项目目标/技术栈概览、目录地图、模块职责、命令与预期结果、版本策略与发布流程、决策记录、结构化已知坑、AI 接管入口、U0 约束显化 | — | 由本文档与 `docs/开发文档.md`、`docs/版本总览.md` 补齐 |
| README / CONTRIBUTING / AGENTS.md / CLAUDE.md | **完全缺失** | 旧项目不存在，已新生成 |

差异：原说明面向「部署操作」，本文档面向「AI 接管与开发」，两者互为补充，不重复。

## 2. 业务硬约束（不能改 / 改前必须确认）

1. **U0：写代码前须取得用户明确同意**。这是项目自带的升级需求之一，也是本次迁移的既定规则；任何代码改动先确认再动手。
2. **Nginx 防护必须配置**：`location ~ ^/(config\.json|storage/) { deny all; return 403; }`。否则数据库密码与 `secret_key` 可被直接下载。这是安全红线。
3. **版本单一来源**：`src/api/bootstrap.php` 中 `APP_VERSION = '2.0.0'`。响应头、接口、后台页脚均由它派生；改版本须同步文档与归档目录。
4. **路径体系**：全站同级相对路径，无前导斜杠，不写死域名/IP/端口。前端与接口必须同级；子目录部署只改 Nginx rewrite 前缀，不改代码。
5. **配置安全**：`config.json` 运行时生成，含数据库口令与 `secret_key`，权限 `0600`，禁止入库；不要写死连接信息到 PHP 代码。
6. **鉴权**：Session `LX2SESS`（httponly + SameSite=Lax）；后台接口先 `require_login()`。初始密码 `admin123` 仅为首次默认，登录后必须修改。
7. **上传链路**：4MB 分片、单文件 10G；`upload_id` 必须匹配 `^[A-Za-z0-9_-]{8,64}$`（防目录穿越）；FNV-1a 快速指纹 + SHA-256 完整校验；失败重试 2 次；12 小时清理残留分片。不要放宽这些限制。
8. **文件命名**：实际文件以唯一 ID 命名；资源唯一 ID 命名不可改为原始文件名。下载计数仅下载接口 +1，预览不计数。
9. **建表幂等**：`CREATE TABLE IF NOT EXISTS`；演示数据检测已有资源则跳过，重复初始化安全。
10. **Nginx/PHP 参数**：`client_max_body_size 64m`、`fastcgi_request_buffering off`、`fastcgi_buffering off`、`fastcgi_read_timeout 3600`；PHP `upload_max_filesize=32M`、`post_max_size=64M`、`max_execution_time=3600`、`memory_limit=512M`。分片固定 4MB，不需要把上传上限设成 10G。
11. **版本只增不改**：禁止覆盖 `releases/vX.Y.Z/`；归档脚本同版本已存在时报错退出。
12. **旧项目零改动**：`D:\Workbuddy\教学资源系统 PHP 版` 保持原样作为回退源。

## 3. 代码地图

```
teaching-resource-platform/
├── README.md / CHANGELOG.md / .gitignore
├── src/                         Web 根（= 旧「源码/」，12 文件逐字节一致）
│   ├── index.html               前台：资源展示/搜索/筛选/分页/播放/预览
│   ├── admin.html               后台：登录/字典 CRUD/资源/分片上传/改密码
│   ├── init.html                初始化向导：9 项配置 + 测试连接 + 分步弹窗
│   ├── api/
│   │   ├── index.php            单入口路由（__path），404/405 带版本 JSON
│   │   ├── bootstrap.php        版本常量、配置读写、PDO、Session、响应头、公共函数
│   │   ├── init.php             初始化状态/测试/分步/一次性执行
│   │   ├── portal.php           前台 meta/resources
│   │   ├── admin.php            后台鉴权、字典 CRUD、分片上传、资源管理、改密码
│   │   └── stream.php           Range 流式播放、非视频预览、下载计数
│   └── storage/                 files/（实际文件）、chunks/（4MB 分片），仅 .gitkeep 入库
├── docs/
│   ├── 使用说明.md              迁移自旧「部署/部署说明.md」
│   ├── 开发文档.md / AI_HANDOFF.md / 版本总览.md
│   └── design/                  3 个 HTML 风格原型（旧「风格预览/」）
├── tests/selfcheck.py           六场景静态自检
└── releases/v2.0.0/             源码快照 + 文档快照 + SHA256SUMS + 功能说明 + zip（不入库）
```

### 调用链

页面 fetch → `api/<模块>/<动作>`（同级相对）→ Nginx rewrite → `api/index.php` → `bootstrap.php`（配置/PDO/Session）→ 模块函数 → MySQL / `storage/`。

## 4. 完整规则（构建 / 运行 / 测试）

### 4.1 构建

- **无构建系统**。部署包 = `src/` 目录内容的 zip（`releases/v2.0.0/teaching-resource-platform-v2.0.0.zip`，与旧包逐字节一致）。
- 归档脚本：`python tests/selfcheck.py --archive X.Y.Z`，幂等（同版本快照已存在则拒绝覆盖）。

### 4.2 运行（待确认：本机无 PHP/MySQL，以下命令未在真实环境复跑）

```bash
# 1. 将 src/ 全部内容放到 Web 站点根目录（或子目录）
# 2. Nginx：按 docs/使用说明.md 第四节配置，务必包含：
#    location ~ ^/(config\.json|storage/) { deny all; return 403; }
#    location /api/ { rewrite ^/api/(.*)$ /api/index.php?__path=$1&$args last; }
#    fastcgi_request_buffering off; fastcgi_buffering off;
# 3. PHP 8.x 扩展：pdo_mysql / fileinfo / mbstring / json
# 4. 站点根目录可写；storage/ 属主 www、权限 755
# 5. 浏览器访问 init.html → 填 9 项 → 测试连接 → 开始初始化
# 6. 访问 admin.html，初始密码 admin123，立即修改
```

预期：`api/version` 返回 JSON 含 `version=2.0.0`；响应头含 `X-App-Version: 2.0.0`；初始化 6 步全通过；前后台可用。

### 4.3 测试

```bash
python tests/selfcheck.py
```

六场景：① PHP 结构完整性 ② 路径引用可达性 ③ 部署包与源码一致性 ④ 敏感文件排除 ⑤ 版本号一致性 ⑥ 文档与归档完整性。预期 `6/6 PASS`。本机无 PHP 时 `php -l` 类检查标注「待确认」。

## 5. 决策记录

| # | 决策 | 依据 | 默认值 | 风险 |
| --- | --- | --- | --- | --- |
| 1 | 项目名/仓库名 `teaching-resource-platform` | 项目实质「教学资源平台」，英文小写连字符 | 同上 | 与现有 5 个仓库无同名（已确认） |
| 2 | 归档版本沿用 `2.0.0` | 代码 `APP_VERSION` 与部署说明基线一致 | `2.0.0` | 若后续有更高版本需更正 |
| 3 | `src/` 作为 Web 根，零路径适配 | 全站同级相对路径，`BASE_DIR` 自动推导 | 原样复制 | 低 |
| 4 | `部署/` zip 与源码一致，仅归档 zip | `diff_count=0`（12 项逐字节一致） | 仅归档 zip | 低 |
| 5 | 风格原型归入 `docs/design/` | 消费者是开发者/AI，非运行时 | `docs/design/` | 低 |
| 6 | 文档计划：部分可用 → 迁移 + 补齐 | 旧说明覆盖部署但缺开发/AI 接管信息 | 新生成 `AI_HANDOFF.md` | 低 |
| 7 | 运行时验证降级为静态自检 | 本机无 PHP/MySQL | 静态 6 场景 + 标注待确认 | 中：需在有 PHP 环境复跑 |
| 8 | 仓库私有、中文描述、个人账号 `wainiyc` | 用户确认稿；github-pat 连接器 | 私有 / 个人 | 低 |
| 9 | 自检脚本复用 nav-site 框架适配 | 用户确认 | 6 场景，版本 2.0.0 | 低 |

## 6. 已知坑

1. **未配 Nginx 防护**：`config.json` 与 `storage/` 可被直接下载，泄露数据库密码。必须先配规则再上线。
2. **默认密码**：后台初始密码 `admin123` 硬编码为首次默认值，初始化后必须在后台修改。
3. **大文件上传失败**：检查 `client_max_body_size=64m`、`fastcgi_request_buffering off`、`max_execution_time=3600`、`storage/chunks` 写权限；分片固定 4MB，不要把 `upload_max_filesize` 设成 10G。
4. **`pdo_mysql` 缺失**：测试连接弹窗会提示；宝塔 PHP 设置安装扩展后重试。
5. **目标库不存在**：初始化第 2 步先直连、失败再 `CREATE DATABASE`；无建库权限时需先在宝塔手动建库并授权（`utf8mb4`）。
6. **子目录部署样式/接口异常**：前端与接口一律同级相对路径，不要加前导斜杠；只改 Nginx rewrite 前缀。
7. **演示资源**：30 条含 8 条 MDN 外链视频，其余为自动生成的占位文件；正式使用前在后台删除并上传真实文件。
8. **升级顺序**：覆盖代码 → 重启 PHP-FPM → 浏览器 Ctrl+F5；只覆盖单文件无需重启 PHP-FPM。
9. **本机验证缺口**：无 PHP/MySQL，`php -l` 与 Web 启动未完成，标注待确认。

## 7. 常见任务 Recipe

| 任务 | 步骤 |
| --- | --- |
| 新增教学资源 | 后台 `admin.html` → 登录 → 资源管理 → 上传（4MB 分片自动处理） |
| 新增学科/年级/分类 | 后台 → 字典管理 → 对应项新增；有资源关联的项不能删除 |
| 修改后台密码 | 后台 → 修改密码 → 原密码 + 新密码（≥6 位） |
| 改平台名称/页脚/电话 | 重新初始化不可行时，直接改 `config.json` 中站点配置（注意权限 600） |
| 新增资源预览类型 | `bootstrap.php::mime_of()` 与 `preview_type_of()` 同步增加映射 |
| 发布新版本 | 先取得用户明确同意（U0）→ 改 `APP_VERSION` → 更新 CHANGELOG/版本总览/本文档 → `python tests/selfcheck.py --archive X.Y.Z` → 跑自检 → 提交推送 |
| 接手检查 | 读本文件 0–2 节 → 跑 `python tests/selfcheck.py` → 核对 `docs/使用说明.md` 部署步骤 |

## 8. 验收清单

- [x] `src/` 与旧 `源码/` 逐字节一致（12 文件）
- [x] 部署包与源码一致（12 项逐字节）
- [x] `docs/AI_HANDOFF.md` 存在且覆盖 9 个必备章节
- [x] 旧说明文档迁移为 `docs/使用说明.md` 并给出可用性判定与缺口
- [x] 六场景静态自检可执行（结果见执行报告）
- [ ] PHP 语法与 Web 启动验证（待确认：本机无 PHP/MySQL）
- [x] 版本号 `2.0.0` 在 README/CHANGELOG/版本总览/归档/脚本中一致
- [x] `config.json`、`storage` 实际文件、`*.zip` 已由 `.gitignore` 排除
- [x] 归档目录 `releases/v2.0.0/` 已生成且含校验和
- [x] 旧项目基线校验和未变

## 9. 交接清单

- [x] 项目目标、技术栈、目录地图、模块职责已记录
- [x] 构建/运行/测试命令及预期结果已记录（运行时待确认）
- [x] U0 写代码前须同意的约束已显化
- [x] 业务硬约束、已知坑、不能改的地方已记录
- [x] 版本策略与发布流程已记录
- [x] 决策记录（依据/默认值/风险）已记录
- [ ] 接手人需在具备 PHP 8.x 与 MySQL 的环境复跑 §4.2 与 §4.3，回填验证结果
