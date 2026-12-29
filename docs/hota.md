# 73Desk HOTA 在线更新

## 管理员操作

从「账号管理 → 系统更新」选择 Release 正式版或 Beta 测试版。此版的本地基线版本为 `0.2.0-beta.1`，默认通道为 Release，默认仅手动检查。预留更新源为 `https://deckota.npcteam.com`。服务地址和验签公钥不能由网页或推送方临时改写。

- **检查更新。** 校验签名、程序、域名、发行版、通道、有效期及版本。管理员可查看更新日志、大小、发布时间，选择仅下载、立即安装、稍后提醒或跳过版本。稍后提醒会暂停 24 小时，跳过的版本仍可手动安装。
- **手动升级。** 选「一键下载并升级」或「确认升级」。确认后由后台进程处理，已下载的内容会重新校验。安装影响整个站点，个人用户不能改变站点版本。
- **定期提醒。** 每 6 小时检查。新版本会出现在管理员站内通知中，点击可查看完整日志。通知在站点打开时显示，不要求手机授予系统通知权限。
- **自动升级。** 选择自动并勾选授权后保存。计划检查或接收有效推送时，只安装选定通道中更高的已签名版本。失败的同一个包不会自动反复安装。切换通道不会自动降级。
- **签名推送。** 单独勾选接收后，后台显示通知地址。推送只传清单，绝不接受推送中的任意下载网址。未开启自动升级时不会因接收通知而安装。

## 部署

站点与命令行进程使用相同的私有数据目录，并需要 PDO SQLite、OpenSSL、cURL、zlib 和 mbstring。后台进程还需要 proc_open。通过 `start-73desk.cmd` 或 `php bin/gateway.php --serve` 启动时自带后台更新任务。独立 Web 服务可运行 `php bin/gateway.php`，或让服务器按分钟执行 `php bin/hota.php`，后者只处理到期或排队的任务。只运行 PHP 内置 HTTP 服务器不能处理升级队列。

1. 先在离线发布机为本程序生成专用密钥。将 **公钥** `hota-publisher.pub` 通过可信渠道放入各站点的私有数据目录，或将环境变量 `QSL_ADMIN_HOTA_PUBLIC_KEY` 指向对应文件的绝对路径。私钥只留在发布机，避免置于源码、部署目录、发布目录或网站备份中。
2. 从干净的待发布程序树打包。下例路径仅作示意，日志文件使用 UTF-8。使用新的输出目录，版本号发布后不能用不同内容覆盖。
3. 在更新源上先放置以 SHA-256 命名的程序包，最后发布相应的 `latest.json`。由发布端将同一份 `latest.json` 投递到订阅该产品的站点。命令行工具只生成文件，不会自动上传。
4. 各发行版的目录、升级记录、备份和运行版本独立。

```sh
php bin/release.php keys /offline/73desk-keys
php bin/release.php pack release 0.2.0 /offline/release.txt /offline/73desk-keys/publisher.pem /offline/output
php bin/release.php pack beta 0.3.0-beta.1 /offline/beta.txt /offline/73desk-keys/publisher.pem /offline/output
```

清单位于 `/73desk/v1/{edition}/{channel}/latest.json`，包位于同目录的 `{sha256}.73desk`。清单有效期 90 天。包为压缩的程序文件集合，最大 16 MiB。运行数据、执照、卡面、站点密钥、版本库和可执行的服务器工具不参与打包。首次接入前，不要跳过公钥核对，也不要直接在生产站点测试未知包。

## 安装与回滚

更新下载到数据目录的 `hota/{edition}/`，保留已验证的版本目录和 `backups/` 数据快照。系统在独立目录校验代码，在数据库副本上执行启动和迁移检查，然后把正式库迁移和版本指针放在同一笔 SQLite 事务内提交。校验失败、启动检查失败或事务失败时旧版本继续服务。同数据库版本下，入口无法加载时会自动切回上一版本，管理员也可以主动回退。回退不会用旧快照覆盖升级后产生的业务记录。

跨数据库结构升级后不开放无条件手动降级。如需灾难恢复，应停服，配套恢复程序、数据库、数据目录与加密密钥。保持备份目录有足够空间，定期离线归档。根目录的固定启动入口、网关和签名工具需随基础安装包维护。

## 统一 HOTA Push v1

两个程序可以共用通知分发系统。推送方应按程序、更新源主机名、发行版、通道和版本分流，每个产品单独签名。目标站点的访问地址与更新源域名是两个不同的配置。

| 程序 | app | domain | edition |
| --- | --- | --- | --- |
| 73Desk | `73desk` | `deckota.npcteam.com` | 由更新中心分配 |
| 邮迹 | `postmark-ledger` | `letterota.npcteam.com` | 由更新中心分配 |

向站点根路径下的 `POST /api/hota/push` 发送 `Content-Type: application/json`。兼容入口为 `POST /index.php?view=hota-push`。部署在子目录时需加上对应前缀。Nginx 反代到 PHP 内置服务器时保留此路径，使用 PHP-FPM 时可将该路径交给 `public/index.php` 处理。不要把推送发到登录页或管理表单。

外层对象仅包含 `payload` 和 `signature`。前者为原始 UTF-8 JSON 字节的标准 Base64，后者为对这些原始字节做 RSA-SHA256（PKCS#1 v1.5）签名后的标准 Base64。验签前不可对 JSON 排序或重新序列化。单次请求上限为 64 KiB。

| 签名内字段 | 约定 |
| --- | --- |
| `format` | 整数 1 |
| `app`、`domain`、`edition` | 与接收方固定身份匹配，domain 不带协议、端口或路径 |
| `channel`、`version` | release 或 beta，73Desk 使用 x.y.z 或 x.y.z-beta.n |
| `published`、`expires` | 发布与过期时间，Unix 秒 |
| `notes` | 纯文本更新说明 |
| `bytes`、`sha256` | 本产品安装包的字节数和小写十六进制摘要 |
| 产品专用字段 | 73Desk 使用 `schema`。邮迹可使用 `platform`、`build`、`minimum_build`，另行校验自己的程序包 |

接收成功或重复返回 204，未开启接收或未配置公钥返回 404，错误签名或身份不符返回 403。非 POST 请求返回 405，类型不符返回 415。重复投递不会撤销跳过选择。系统只向各自固定的发布源下载程序，发布端不能通过通知切换产品、通道或安装方式。
