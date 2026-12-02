# 教学资源平台 · PHP 版

面向小学教学场景的自托管资源平台。提供前台资源展示与搜索、管理后台、9 项配置初始化向导、4MB 分片上传、视频 Range 流式播放与非视频文件预览。原生 PHP 8.x + MySQL，无 Composer 依赖，适配宝塔面板与 frp 内网穿透。

## 技术栈

- PHP 8.0+（`pdo_mysql`、`fileinfo`、`mbstring`、`json`）
- MySQL 5.7 / 8.0（`utf8mb4`）
- Nginx + PHP-FPM（宝塔面板）
- frp 内网穿透（外部访问链路，保持不变）

## 快速开始

1. 将 `src/` 下全部内容上传到站点根目录（或子目录）。
2. 按 [使用说明](docs/使用说明.md) 配置 Nginx——**必须**禁止 Web 访问 `config.json` 与 `storage/`。
3. 访问 `init.html`，填写数据库 6 项 + 站点 3 项，测试连接后开始初始化。
4. 初始化完成后访问 `admin.html`，初始密码 `admin123`，**首次登录后立即修改**。

## 目录结构

| 路径 | 用途 |
| --- | --- |
| `src/` | 可部署 Web 根（三个 HTML 页面、`api/` 后端、`storage/` 运行时目录） |
| `docs/` | 使用说明、开发文档、AI 接管文档、版本总览、风格原型 |
| `tests/` | 静态自检脚本 |
| `releases/` | 版本归档（源码/文档快照、校验和、部署包） |

## 自检

```bash
python tests/selfcheck.py
```

本机如无 PHP/MySQL，运行时验证项在 `docs/AI_HANDOFF.md` 中标注为「待确认」。

## 版本

当前版本 `v2.0.0`（构建日期 2026-11-10）。详见 [CHANGELOG.md](CHANGELOG.md) 与 [版本总览](docs/版本总览.md)。
