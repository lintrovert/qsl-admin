# 站点地址、手机和 HTTPS

## 本机访问

默认监听 `127.0.0.1:8093`。指定监听可用 `-addr 127.0.0.1:8097`，只改端口也可用 `QSL_ADMIN_PORT`。首次管理员初始化和初始数据库选择只允许服务器本机直接访问。请先完成初始化，再公布域名。程序只提供内嵌前端与 API，禁止将仓库或数据目录作为静态站点根目录。

管理员打开「系统设置 → 站点与 HTTPS」，选择 `http://` 或 `https://`，填写域名或 IP，可带端口与部署目录。「使用当前地址」读取浏览器当前协议、Host、端口和目录，保存后才生效。

| 状态 | 安装二维码和 HOTA 接收地址 |
| --- | --- |
| 内置 SSL 已通过 HTTPS 自检 | 强制 HTTPS 和实际 TLS 端口，协议和地址同时锁定。先关闭才能修改 |
| 未启用内置 SSL，已填写地址 | 优先使用保存的配置。即使用户从其他 Host 访问也不改写 |
| 地址留空 | 跟随当前浏览器访问来源和目录，不持久化临时 Host |

地址设置只影响链接与证书管理，不会修改 DNS、开放防火墙或自动切换后端监听。多个实例请分别指定数据目录、端口和 `DESK_SESSION_NAME`。

## 外部反代

已用 Nginx、1Panel 等配置证书时，选择 `https://` 并输入外部可达网址即可，保持内置 SSL 关闭。以下为同主机子目录示例，保留 `proxy_pass` 末尾斜线以去掉外部前缀。根目录使用 `location /`。

```nginx
location /desk/ {
    proxy_pass http://127.0.0.1:8093/;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $remote_addr;
    client_max_body_size 32m;
    proxy_read_timeout 150s;
}
```

代理应覆盖转发头。程序默认只信任回环代理，如代理在其他主机，设置 `QSL_ADMIN_TRUSTED_PROXIES`，用逗号列出明确的代理 IP。要保留 API 请求方法和原始 JSON 正文，包括 `/desk/api/hota/push`。反代负责外部证书的跳转、签发和续期。

## 内置 SSL

Go 版无需 PHP 或 Caddy。请先保存明确站点地址，然后在本机或可信 HTTPS 入口配置。启用时对本机 HTTPS 端口执行握手和健康检查，成功后锁定 HTTPS。配置失败保留原访问地址，停止后恢复之前保存的 HTTP 或外部 HTTPS。不要在同一端口同时启动内置 SSL 和反向代理。

- **上传证书**　选择 PEM 完整链，站点证书在前，另选匹配的无口令私钥，单文件最多 128 KB。需要 SAN 覆盖站点 IP 或域名。选择未被占用的独立 HTTPS 端口。自建 CA 还须由访问设备信任。手动证书到期前请关闭内置 SSL 后上传新证书。
- **自动申请与续期**　只适用于已有正确 DNS 的公网域名。保持公网 TCP 80 和 443 可达，确保服务账号能绑定端口。勾选同意服务条款后 Go ACME 管理器申请和维护证书。请持续运行并备份 `certificates/go/`。本机回环或局域网 IP 请使用上传方式。
- 启用内置 HTTPS 并不会自动将原 HTTP 后端暴露给外网。建议始终将 HTTP 监听保留在回环地址。

## iPhone 与 iPad

用手机 Safari 打开站点或扫描「手机安装地址」二维码。在共享菜单点「添加到主屏幕」，如果有「作为网页 App 打开」请启用。登录页和侧栏都提供操作说明。电脑回环地址不能在手机上直接访问，因此不生成对应手机二维码。

主屏幕图标从安装来源启动。已保存站点地址时请先在 Safari 打开该网址再添加。切换域名、端口或部署前缀后建议重新添加。主屏幕为在线网页应用，没有离线台账和后台重发。

## 服务变量

| 名称 | 说明 |
| --- | --- |
| `DESK_DATA_DIR` | 新版独立数据目录，命令行 `-data` 优先。旧版数据请使用 `-migrate-from` 显式迁移 |
| `DESK_SESSION_NAME` | 区分同一浏览器下的不同站点，默认按发行版区分 |
| `QSL_ADMIN_PORT` | 本机默认端口，命令行 `-addr` 优先 |
| `QSL_ADMIN_TRUSTED_PROXIES` | 附加可信代理 IP 列表 |
| `QSL_ADMIN_HOTA_PUBLIC_KEY` | 此程序的 RSA 公钥绝对路径，见 [HOTA](hota.md) |
| `QSL_ADMIN_QRZ_USER`、`QSL_ADMIN_QRZ_PASSWORD` | 成对设置时覆盖 QRZ 后台账号。认证资料只用于主动查询 |
| `QSL_ADMIN_SCAN_ENABLED`、`QSL_ADMIN_SCAN_API_KEY` | 尚无后台设置时，值为 `1` 且密钥齐全才启用原百炼环境配置 |
| `QSL_ADMIN_SCAN_ENDPOINT`、`QSL_ADMIN_SCAN_MODEL` | 自定义识卡接口和模型。填写完整 Chat Completions URL，独立提供环境密钥。自定义接口不会获得后台保存的密钥 |
| `QSL_ADMIN_SCAN_TIMEOUT` | 请求超时秒数，允许 5 至 120，默认 45 |

程序不会读取项目根目录的 `.env` 文件。变更环境变量后重启服务。生产不应使用演示实例，演示模式只允许回环地址。
