# 73Desk HOTA 在线更新

本文说明已经实现的客户端、离线打包工具和 HOTA v1 协议。两个程序共用的网页发布后台仍在[开发待办](../TODO.md)中，接口设计见[推送管理系统](hota-management.md)和 [OpenAPI](hota-management.openapi.json)。两个更新域名均为预留地址，使用前须部署并核验对应更新源。

## 管理员操作

从「账号管理 → 系统更新」选择 Release 正式版或 Beta 测试版。此版的本地基线版本为 `0.2.0-beta.1`，默认通道为 Release，默认仅手动检查。预留更新源为 `https://deckota.npcteam.com`。服务地址和验签公钥不能由网页或推送方临时改写。

- **检查更新。** 校验签名、程序、域名、发行版、通道、有效期及版本。管理员可查看更新日志、大小、发布时间，选择仅下载、立即安装、稍后提醒或跳过版本。稍后提醒会暂停 24 小时，跳过的版本仍可手动安装。
- **手动升级。** 选「一键下载并升级」或「确认升级」。确认后由后台进程处理，已下载的内容会重新校验。安装影响整个站点，个人用户不能改变站点版本。
- **定期提醒。** 每 6 小时检查。新版本会出现在管理员站内通知中，点击可查看完整日志。通知在站点打开时显示，不要求手机授予系统通知权限。
- **自动升级。** 选择自动并勾选授权后保存。计划检查或接收有效推送时，只安装选定通道中更高的已签名版本。失败的同一个包不会自动反复安装。切换通道不会自动降级。
- **签名推送。** 单独勾选接收并保存，把后台显示的通知地址登记给发布方。此操作不自动注册站点。推送只接收签名清单，下载地址由本机计算。未开启自动升级时不会因接收通知而安装。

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

清单位于 `/73desk/v1/{edition}/{channel}/latest.json`，包位于同目录的 `{sha256}.73desk`。打包工具默认生成 90 天有效的清单。包为压缩的程序文件集合，最大 16 MiB。运行数据、执照、卡面、站点密钥、版本库和可执行的服务器工具不参与打包。首次接入前，不要跳过公钥核对，也不要直接在生产站点测试未知包。

## 安装与回滚

更新下载到数据目录的 `hota/{edition}/`，保留已验证的版本目录和 `backups/` 数据快照。系统在独立目录校验代码，在数据库副本上执行启动和迁移检查，然后把正式库迁移和版本指针放在同一笔 SQLite 事务内提交。校验失败、启动检查失败或事务失败时旧版本继续服务。同数据库版本下，入口无法加载时会自动切回上一版本，管理员也可以主动回退。回退不会用旧快照覆盖升级后产生的业务记录。

跨数据库结构升级后不开放无条件手动降级。如需灾难恢复，应停服，配套恢复程序、数据库、数据目录与加密密钥。保持备份目录有足够空间，定期离线归档。根目录的固定启动入口、网关和签名工具需随基础安装包维护。

## 统一 HOTA v1 发布与推送

73Desk 和邮迹都用一份签名文件 `latest.json`。站点主动检查时从更新源下载这份文件，发布端主动通知时将同一份文件原样 POST 到站点。两种方式均在本机验签，通过后由站点自己的策略决定是否安装。每个程序、发行版、通道和平台分别打包，不能把一个程序的签名文件转发给另一个程序。

### 发布端命令

两边使用相同的 `keys` 与 `pack` 命令形式。`keys 离线目录` 生成 RSA 3072 位的 `publisher.pem` 和 `hota-publisher.pub`。私钥留在独立的发布环境，只向对应目标分发 PEM 格式的 `PUBLIC KEY` 公钥。两个程序分别生成密钥。更换信任根需要通过受信渠道更新本机配置。

| 程序 | 打包参数 | 站点信任配置 |
| --- | --- | --- |
| 73Desk | `php bin/release.php pack 通道 版本 日志文件 私钥 输出目录` | `QSL_ADMIN_HOTA_PUBLIC_KEY` 指向公钥绝对路径，未设置时从数据目录读 `hota-publisher.pub` |
| 邮迹 | `./postmark-hota pack 通道 版本 日志文件 私钥 输出目录 发行目录 平台` | `POSTMARK_HOTA_PUBLIC_KEY` 指向独立的 RSA 公钥绝对路径。还需 `POSTMARK_HOTA_DIR` 和支持更新的运行环境。 |

邮迹发行包提供 `postmark-hota`，Windows 使用 `postmark-hota.exe`。从源码运行时，可在邮迹仓库的 `next/server` 下使用 `go run ./cmd/hota`。打包命令中的版本须与工具和已解压发行目录匹配。以下命令仅示范对应版本的 Linux 包。Windows 包使用独立发行目录和 `windows-amd64`。两款程序各自决定发行版，签发前应核对来源分支和目标。

```sh
./postmark-hota keys /offline/letter-keys
./postmark-hota pack beta 2.0.0-beta.81 /offline/notes.txt /offline/letter-keys/publisher.pem /offline/feed /build/linux linux-amd64
```

邮迹的 HOTA 包只含主程序和构建后的网页，完整安装档不能代替更新包。其更新器不负责数据库迁移。73Desk 的 HOTA 包可包含按版本执行的 SQLite 迁移，两者的安装和恢复流程各自独立。

### 更新源和站点接口

| 调用方 → 接收方 | 方法与地址 | 成功结果 |
| --- | --- | --- |
| 73Desk → 更新源 | `GET https://deckota.npcteam.com/73desk/v1/{edition}/{channel}/latest.json` | `200` 和签名 JSON |
| 73Desk → 更新源 | `GET https://deckota.npcteam.com/73desk/v1/{edition}/{channel}/{sha256}.73desk` | `200` 和原始程序包，最大 16 MiB |
| 邮迹 → 更新源 | `GET https://letterota.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/latest.json` | `200` 和签名 JSON |
| 邮迹 → 更新源 | `GET https://letterota.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/{sha256}.zip` | `200` 和原始 ZIP，最大 64 MiB |
| 发布端 → 任一已登记站点 | `POST {base_url}api/hota/push` | `204` 空正文。接收方已处理或忽略重复、非新版本 |

- `base_url` 是管理员核对过的 HTTPS 站点根地址，以 `/` 结尾。例如 `https://radio.example.invalid/desk/` 对应 `https://radio.example.invalid/desk/api/hota/push`。站点没有推送注册回调，也不向发布端回传本地安装结果。
- 唯一接收路径为 `/api/hota/push`，子目录部署时保留前缀。旧查询参数入口已删除。推送使用 `Content-Type: application/json`，不携带管理员密码、Cookie、订阅令牌或安装指令。Nginx 和 PHP-FPM 应将该请求转给 `public/index.php` 并保留原请求 URI，参见[反向代理配置](hosting.md)。
- 更新源先上传摘要命名的包，复读校验后原子替换同目录的 `latest.json`。包的实际字节与签名的 `bytes`、`sha256` 须吻合，服务端不要转码。清单应及时刷新，已发布的包按摘要保留。下载要求 HTTPS 和 `200`，不跟随重定向。`404` 可能表示该通道还没有发布，其他非成功状态也不会触发安装。
- 73Desk 的 GET 不发送令牌。

### 签名清单

外层是只含 `payload` 和 `signature` 的 JSON 对象，总大小 1 至 65,536 字节。先将内层对象序列化为 UTF-8 JSON 字节串 `M`，对 `M` 做 RSA-SHA256（PKCS#1 v1.5）签名。`payload` 为 `M` 的标准 Base64，`signature` 为签名字节的标准 Base64。使用必要填充，不换行。两端支持 2048 至 8192 位 RSA 公钥。收到后按解码得到的原始字节验签，严禁先解析后重排、改动空格或再次编码。

```text
{"payload":"<Base64(M)>","signature":"<Base64(RSA-SHA256(M))>"}
```

外层和内层均为扁平对象，字段大小写固定。拒绝重复键、额外字段、嵌套值和类型错误。内层共同字段均必填，此外只能添加所属程序要求的字段。

| 字段 | 类型和限制 |
| --- | --- |
| `format` | 整数 `1` |
| `app`、`domain`、`edition` | `73desk` 对应 `deckota.npcteam.com`。`postmark-ledger` 对应 `letterota.npcteam.com`。域名不含协议、端口、路径或站点 Host |
| `channel`、`version` | `release` 对应 `x.y.z`，`beta` 对应 `x.y.z-beta.n`。各段为 1 至 7 位十进制整数，无多余前导零，`n` 从 1 开始。禁止 `v` 前缀或 RC 后缀 |
| `published`、`expires` | Unix 秒整数。发布时间为正且不得超过站点时钟 300 秒。过期时间须晚于发布时间和当前时间。两个工具均按 90 天签发 |
| `notes` | 1 至 6000 个字符的 UTF-8 纯文本，不能全为空白。支持换行。清单总字节数限制仍适用 |
| `bytes`、`sha256` | 正整数原包字节数，受各自的上限约束。摘要为原包 SHA-256 的 64 位小写十六进制文本 |
| 仅 73Desk | `schema` 为正整数，对应包内 `data/hota-build.json` 的数据库结构版本。安装时检查结构兼容性和迁移脚本 |
| 仅邮迹 | `platform` 为 `linux-amd64` 或 `windows-amd64`。`1 ≤ minimum_build ≤ build ≤ 9007199254740991`，均为整数。升级时检查本机构建满足最低要求，新版本和构建号都须递增 |

下列两份**内层**示例使用虚构摘要，仅用于字段对照。实际请求始终发送完整签名外层。

```json
{
  "format": 1,
  "app": "73desk",
  "domain": "deckota.npcteam.com",
  "edition": "<发行版标识>",
  "channel": "beta",
  "version": "0.3.0-beta.1",
  "schema": 4,
  "published": 1798502400,
  "expires": 1806278400,
  "notes": "增加打印预览。\n改进多条通联校对。",
  "bytes": 1048576,
  "sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
}
```

```json
{
  "format": 1,
  "app": "postmark-ledger",
  "domain": "letterota.npcteam.com",
  "edition": "<发行版标识>",
  "channel": "release",
  "version": "2.1.0",
  "platform": "linux-amd64",
  "build": 21000,
  "minimum_build": 20801,
  "published": 1798502400,
  "expires": 1806278400,
  "notes": "改进寄件记录查询。",
  "bytes": 12582912,
  "sha256": "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
}
```

### 投递与返回值

在获授权的测试站点确认接收已开启后，可从对应的发布目录执行下列命令。示例使用保留的无效域名。请勿把安装站点换成更新源主机，也不要为推送配置自动跳转。

```sh
curl -i -H "Content-Type: application/json" --data-binary "@latest.json" https://radio.example.invalid/desk/api/hota/push
```

| HTTP | 含义和处理 |
| --- | --- |
| `204` | 正常处理、重复或已安装同等及更高版本。停止重发，不能标记为安装成功 |
| `400` | 正文为空或超过 64 KiB。检查是否误传程序包 |
| `403` | 验签失败、字段/目标/版本不符、清单过期或站点忙。核对后再决定是否重试，禁止回退其他协议 |
| `404` | 未启用、未配置信任、演示环境或路由未正确转发。核对站点后台显示的接收地址 |
| `405`、`415` | 需要 POST 与 `application/json` |
| 网络错误、`429` 或 `5xx` | 记录失败，在清单仍有效且未被替代时有限重试。不要跟随重定向 |

### 站点本地管理入口

这些操作需要本站登录权限。共用发布后台只投递清单，不代替站点管理员登录或授权升级。

| 接口 | 权限、参数和结果 |
| --- | --- |
| `GET index.php?view=updates` | 73Desk 管理员查看当前版本、更新日志、偏好和最近操作。加 `&status=1` 返回 `{notice,pending,version}` |
| `POST index.php?view=updates` | 管理员会话、表单 `csrf`、`action=hota` 和 `task`。成功后以 `303` 跳转。无权限或令牌无效为 `403`，业务校验失败通常为 `422` |
| `GET /api/hota`、`POST /api/hota` | 邮迹站点管理员查看状态或按 `action` 提交 JSON。`settings`、`install` 需当前密码。成功通常返回 `200`，提交安装为 `202` |
| `GET /api/changelog` | 邮迹已登录用户查看更新日志，可见内容按账号权限区分 |

73Desk 表单 `task` 的参数如下。

| 操作 | 所需字段 |
| --- | --- |
| `settings` | `channel` 取 `release` 或 `beta`，`policy` 取 `manual`、`notify` 或 `auto`。`accept_push=1` 开启接收，自动模式另需 `consent=1` |
| `check`、`cancel` | 无附加字段，分别执行检查、取消待执行任务 |
| `download`、`later`、`skip` | 候选版本的 `hash`，即程序包 SHA-256 |
| `upgrade`、`revert` | `hash` 和 `confirm=1`。升级填候选包摘要，回退填当前活动包摘要且需要兼容上一版本 |

邮迹 JSON `action` 可选 `settings`（`channel`、`policy`、布尔 `accept_push`、自动模式布尔 `consent` 和 `current_password`）、`check`、`defer`（`sha256`）或 `install`（`build`、`sha256` 和 `current_password`）。策略与通道名称同上。
