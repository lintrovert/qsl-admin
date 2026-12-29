# 73Desk 在线更新与离线发布

73Desk 与邮迹共用 NPCTeam 更新中心，唯一更新域名是 `otahelp.npcteam.com`。客户端固定程序名、域名、发行版和下载路径。本仓库包含客户端、离线发布工具及[管理与分发接口](hota-management.md)。独立 `hota-center` 0.1.0-beta.1 已完成本机联调。正式环境需要单独配置更新中心、签名密钥和客户端公钥。

## 站点管理员

1. 通过可信渠道核对并获取本程序、本发行版的 RSA 公钥。将 `QSL_ADMIN_HOTA_PUBLIC_KEY` **显式指定为 PEM 公钥文件的绝对路径**，重启基础程序。文件必须为 `PUBLIC KEY`，RSA 2048 到 8192 位。未指定或不可读时关闭在线更新，不从数据目录猜测公钥。私钥由发行方离线保管。
2. 管理员在「系统设置 → 系统更新」选 Release 或 Beta。默认 Release、手动检查、关闭接收推送。可检查日志、仅下载、一键下载并升级、推迟 24 小时或跳过当前包。已跳过的候选仍能手动安装。切换通道不会自动降级。
3. 定期提醒和自动模式约每 6 小时检查一次。自动安装需勾选明确授权。主动通知另有接收开关，开启后可将显示的完整 URL 交给可信发布方登记。网页没有自动注册订阅、向发布方回传安装状态或接受强制安装的接口。
4. 运行基础程序时请保持固定监听端口、可写数据目录和程序执行权限。启用更新后基础程序作为启动器，负责校验、切换和恢复。升级会短暂重启，需要重新登录。请保留基础程序，避免用已下载的版本目录直接启动。

## 统一 HOTA v1 发布与推送

主动检查与接收推送使用同一份 `latest.json` 原文件。发布程序分别为 73Desk 和邮迹签名，公钥不可互换。同一个更新域名下仍严格校验 `app`，不接受额外下载地址或安装命令。

| 客户端或调用方 | 唯一请求路径 |
| --- | --- |
| 73Desk 检查 | `GET https://otahelp.npcteam.com/73desk/v1/{edition}/{channel}/latest.json` |
| 73Desk 下载 | `GET https://otahelp.npcteam.com/73desk/v1/{edition}/{channel}/{sha256}.73desk` |
| 邮迹检查 | `GET https://otahelp.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/latest.json` |
| 邮迹下载 | `GET https://otahelp.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/{sha256}.zip` |
| 发布端投递 | `POST {站点根地址}api/hota/push`，根地址含末尾的 `/` 和实际子目录。例如 `https://radio.example.invalid/desk/api/hota/push` |

- 下载仅接受 HTTPS 直接返回的 `200`，不跟随重定向。73Desk 的更新请求不发送下载凭据。推送不携带令牌、密码或站点 Cookie。
- 推送类型固定 `application/json`，外层 JSON 只能有 `payload`、`signature` 两个字符串。总大小为 1 至 65,536 字节。内层 UTF-8 JSON 原文字节记为 `M`。前者是 `M` 的标准 Base64，后者是对 `M` 使用 RSA-SHA256（PKCS#1 v1.5）生成的签名字节的标准 Base64。保留所需填充，不换行。验签前不能重排字段、重新生成 JSON 或改动原文空白。
- 签名内层均为扁平对象。拒绝未知键、重复键、错误类型或嵌套内容。`format` 为整数 1，`published` 与 `expires` 为 Unix 秒整数。发布时间为正，最多允许时钟提前 300 秒。失效时间须晚于发布时间和当前时间，工具默认签发 90 天。`notes` 为 1 至 6000 个字符的纯文本。`bytes` 为正整数，`sha256` 为程序包的 64 位小写十六进制 SHA-256。
- `release` 版本为 `x.y.z`，`beta` 为 `x.y.z-beta.n`。各数字段最多 7 位，不含多余前导零，测试编号从 1 开始。已接受的发布版本和发布时间不得倒退，同版本禁止换包。
- 73Desk 固定 `app=73desk`，`edition` 为程序内置的发行版标识，须与清单一致。当前 Go 版只安装 `schema=5` 的双平台更新包。邮迹固定 `app=postmark-ledger`、`edition` 同样由程序内置，按 `linux-amd64` 或 `windows-amd64` 分包，另校验 `build` 和 `minimum_build`。两者的压缩包上限均为 64 MiB。

以下为解码后的内层示例，时间和摘要均为合成资料。**实际推送须发送包含签名的完整外层文件**。

```json
{
  "format": 1,
  "app": "73desk",
  "domain": "otahelp.npcteam.com",
  "edition": "<发行版标识>",
  "channel": "beta",
  "version": "1.1.0-beta.1",
  "schema": 5,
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
  "domain": "otahelp.npcteam.com",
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

| 返回状态 | 分发端如何处理 |
| --- | --- |
| `204` | 已处理、重复或非新版本，无需重发。不能据此统计安装成功 |
| `400` | 请求体为空或超过 64 KiB |
| `403` | 签名、身份、通道、版本、字段等不符合要求，或站点正在更新。核对后再试 |
| `404` | 未允许接收、未配置显式信任、演示站点或路由无效 |
| `405`、`415` | 应使用 POST 和 `application/json` |
| 网络异常、`429` 或 `5xx` | 等待服务恢复后仅重试仍有效、未被替代的原始清单 |

## 离线构建与签名

从干净源码运行 `node scripts/build.mjs`，生成 `release/{edition}/windows-amd64/73desk.exe` 和 `release/{edition}/linux-amd64/73desk`。更新端和打包端均检查应用版本、发行版和平台标识。签名工具集成在同一可执行文件中。下例在 Linux 离线发布机上打包，Windows 使用 `73desk.exe`。密钥目录和发布目录须在程序源文件及运行数据目录之外，输入版本要与编译版本完全一致。

```sh
./73desk hota keys /offline/desk-keys
./73desk hota pack beta 1.0.0-beta.3 /offline/notes.txt /offline/desk-keys/publisher.pem /offline/output /build/programs
```

`keys` 只在首次领用新密钥时执行，创建 3072 位 `publisher.pem` 和 `hota-publisher.pub`，不得把私钥上传到站点。`pack` 参数依次为通道、版本、UTF-8 日志文件、私钥、输出目录、两平台程序的父目录。输出目录应为空。命令不会联网发布。

Go 版 `.73desk` 使用 ZIP 容器，且只允许 `windows-amd64/73desk.exe` 与 `linux-amd64/73desk` 两个条目。程序包含 Vue 静态资源。安装时核对清单大小和摘要，复验两个文件的身份，按当前操作系统选择程序。旧 PHP 包与 Go 版不兼容，初次迁移请参照[迁移指南](migration.md)。更新不包含站点数据、执照、密钥、脚本或第三方数据库服务。

发布方先上传 `{sha256}.73desk`，复读核对后再原子切换同目录的 `latest.json`，最后把同一文件原样投递给获授权的站点。以下仅为保留域名示例。

```sh
curl -i -H "Content-Type: application/json" --data-binary "@latest.json" https://radio.example.invalid/desk/api/hota/push
```

## 故障恢复与本地操作

站点在数据目录的 `hota-go/{edition}/` 缓存包和清单，安装前强制重新获取并验签最新清单，要求签名与原文和已确认的版本一致。清单撤回、发生变化或下载不可用时，即使已有缓存也不执行安装。切换前核对可执行文件版本并运行只读数据检查。SQLite 在切换前额外创建数据库快照，远程库请事先自行备份。启动器使用一次性标识核对新进程的程序、发行版、平台和版本，并连续三次检查健康接口、本地站点信息和 Vue 首页。配置了内置 SSL 时也要等待 HTTPS 就绪。启动失败会切回上一版本。手动回退只更换程序，不回写业务数据库。自动安装不会连续重试同一失败包。跨结构迁移须另行发布和验证。

本地会话中的 `GET /api/updates` 提供版本状态。`POST /api/updates` 接受 `task`，只允许管理员使用。`settings` 需要 `channel`、`policy`（`manual`、`notify`、`auto`）、`accept_push`，开启自动模式还需 `consent=true`。`check`、`cancel` 无附加字段。`download`、`later`、`skip` 和 `upgrade` 需要 `sha256`。`upgrade` 和 `revert` 都要 `confirm=true`。共用推送后台不应登录这些管理接口。
