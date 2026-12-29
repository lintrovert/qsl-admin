# 73Desk 站点访问与 HTTPS

## 地址的优先顺序

管理员打开「账号管理 → 站点设置」。协议选择框与域名/IP 输入框在同一行，端口和部署目录可一起填写。点击「使用当前地址」可带入浏览器地址栏中的协议、Host、端口和目录。检查后点「保存地址」。

| 条件 | 手机安装、二维码和图标启动采用的地址 |
| --- | --- |
| 内置 SSL 已通过网关握手和站点资源检查 | 自动使用 HTTPS 和实际 TLS 端口。协议和地址锁定，后台同样拒绝改写 |
| 未启用内置 SSL，已填写地址 | 使用保存的协议、域名/IP、端口和目录。选择 `https://` 即表示由外部服务提供 SSL |
| 地址留空 | 浏览器沿用访问时的协议、域名、端口及部署目录。不会把当前 Host 自动写入数据库 |

启用内置 SSL 前先保存明确的站点地址。启动或签发期间暂时锁定表单，验证成功前始终保留原访问方式。证书不匹配会拒绝保存。端口冲突、证书过期、进程异常或长时间失去心跳时，安装链接回到原地址。点击「关闭内置 SSL」，网关停止后即可重新编辑。原来保存的 HTTP 或外部 HTTPS 地址不会被内置网关覆盖。

只有手机实际能打开的地址才能用来添加图标。保存域名不会设置 DNS 或防火墙，也不会把 PHP 后端改成公网监听。电脑的回环地址会显示提示，不生成供手机扫描的二维码。安装页和二维码使用本站的 `index.php?view=install`，不带呼号、记录编号、登录凭据等信息。主屏幕启动时通过 `index.php?view=launch` 进入站点首页。跨域名或协议迁移后请从新地址重新添加图标。

## 已有 Nginx、1Panel 或其他 HTTPS 代理

在后台选择 `https://` 并填写外部可访问的地址。证书、跳转及续期交给外部服务，保持内置 SSL 关闭。若地址留空也可以跟随外部网址。下面以同一台服务器的本地 HTTP 后端为例，实际部署时替换为自己的端口和目录。

```nginx
location /desk/ {
    proxy_pass http://127.0.0.1:8093/;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Host $http_host;
    client_max_body_size 32m;
}
```

根目录部署用 `location /`。部署在子目录时保留 `proxy_pass` 末尾的斜线。由 PHP-FPM 直接提供网页时只将 `public/` 设为文档根目录，确保 `/api/hota/push` 转发至 `index.php` 并保留原始请求 URI。Apache 可使用随附的 `.htaccess`。静态文件须包含 `manifest.webmanifest`、`apple-touch-icon.png` 和 `icons/`，清单的媒体类型为 `application/manifest+json`。

服务端只接受回环或 `QSL_ADMIN_TRUSTED_PROXIES` 所列 IP 转发的单一 `X-Forwarded-Proto: https`，用来标记 Secure 会话 Cookie。代理须覆盖客户端传入的同名标头。不要信任任意来源的转发标头。内置 SSL 的私钥上传仅接受直接回环或已识别的 HTTPS 连接。

## 内置 SSL

Windows 的 `start-73desk.cmd` 会调用 `php bin/gateway.php --serve`，同时管理本机 HTTP 和后台任务。可在启动前用 `QSL_ADMIN_PORT` 指定本地回环端口，默认 8093。已有独立 HTTP 后端时，可只运行 `php bin/gateway.php`，后端须在同机的回环端口。变更环境配置后重启网关。在相同数据目录下运行 `php bin/gateway.php --stop` 可停止该网关以及由它启动的子进程。仅运行 `php -S` 不会启动网关或升级任务。

使用内置 SSL 时，准备 [Caddy 2](https://caddyserver.com/download) 并将 `QSL_ADMIN_CADDY` 设为可执行文件的绝对路径。也可将 Windows 版放在项目的 `var/bin/caddy.exe`，Linux 版放在 `var/bin/caddy` 或 `/usr/bin/caddy`。程序仓库不附带第三方二进制。命令行 PHP 需要 OpenSSL、PDO SQLite 和 proc_open。正式服务应由系统服务管理器保持进程运行，并授权绑定所需端口。

- **上传证书。** 选择以站点证书开头的 PEM 完整链及其无口令私钥，每个文件最多 128 KB。站点检查有效期、域名/IP 的 SAN、证书链顺序和密钥匹配。选独立的 HTTPS 端口。自签或自建 CA 证书还须由手机信任。手工证书到期前，关闭内置 SSL 再上传新证书。
- **免费自动签发和续期。** 选用 Let’s Encrypt，需要可公开验证的域名，DNS 正确指向此服务器，公网 TCP 80 和 443 可达，端口未被其他程序占用。确认后 Caddy 执行域名验证和签发，保持运行时自动维护证书。不要同时在同一端口启用 Nginx 与内置网关。参见 [Caddy 自动 HTTPS](https://caddyserver.com/docs/automatic-https/) 和 [Let’s Encrypt 域名验证方式](https://letsencrypt.org/docs/challenge-types/)。

内置 SSL 配置通过加密存储传递给网关，手动私钥经标准输入送入 Caddy。网关关闭管理端口和明文配置持久化。自动证书与账户由 Caddy 在数据目录下的 `certificates/` 维护。备份时请保护完整数据目录及 `site_tls.key`，勿将这些文件放进更新包或 Web 公开目录。
