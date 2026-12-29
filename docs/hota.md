# 73Desk 在线更新与离线发布

73Desk 与邮迹共用 NPCTeam 更新中心，唯一更新域名是 `otahelp.npcteam.com`。客户端固定程序名、域名、发行版和下载路径。本仓库包含客户端、离线发布工具及[管理与分发接口](hota-management.md)。更新中心为每个程序分别签名，验签公钥不可混用。

## 站点管理员

1. 程序将独立的 RSA 3072 位验签公钥固定在 `server/publisher.go` 中。环境变量、运行目录和管理页面均不能替换公钥。清单和程序包均可直接 GET，不读取或发送下载令牌。在「系统设置 → 系统更新」核对公钥的 SPKI SHA-256。
2. 管理员在「系统设置 → 系统更新」选 Release 或 Beta。默认 Release、手动检查、关闭接收推送。可检查日志、仅下载、一键下载并升级、推迟 24 小时或跳过当前包。已跳过的候选仍能手动安装。切换通道不会自动降级。
3. 定期提醒和自动模式约每 6 小时检查一次。自动安装需勾选明确授权。主动通知另有接收开关，开启后可将显示的完整 URL 交给可信发布方登记。网页没有自动注册订阅、向发布方回传安装状态或接受强制安装的接口。
4. 运行基础程序时请保持固定监听端口、可写数据目录和程序执行权限。启用更新后基础程序作为启动器，负责校验、切换和恢复。升级会短暂重启，需要重新登录。请保留基础程序，避免用已下载的版本目录直接启动。

管理员查看系统更新时，`GET /api/updates` 的 `publisher_fingerprint` 是受信公钥 SPKI DER 的小写十六进制 SHA-256。空值表示没有加载有效公钥。`supervised` 表示已由托管进程启动，`ready` 表示本地条件就绪，`push_ready` 还要求已经保存允许接收的设置。两者都不能证明远端已经核准订阅。浏览器不会收到令牌、密钥文件路径或公钥原文。

### 本版验签指纹与轮换

`e6912f864490c3095c1229f4422ce99f3bcc99599bf4501253d4fbaa7076e148`

该值为本版公钥 SPKI DER 的 SHA-256。原公钥路径变量不再生效。轮换时在原发行版仓库中更新 `server/publisher.go` 的公钥及指纹，复核发行版后重新编译。请在旧信任仍可验证时安排过渡版本，或通过可信渠道人工分发新程序。程序不并行信任备用公钥。

旧格式客户端首次升级到点分版本时，先停服备份，再手动更换基础程序。已在旧更新目录使用活动槽位的站点需保留整个旧目录供恢复，使用新的独立更新目录并确认基础程序可启动。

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
- `release` 使用 `x.y.z.release`，`beta` 使用 `x.y.z.beta`。数字段最多 7 位，不能有多余前导零。界面显示 `V.0.1.4.beta`，协议版本为 `0.1.4.beta`。递增通道前面的三个数字，不能通过只改通道名来升级。已接受的发布版本和发布时间不得倒退，同版本禁止换包。
- 73Desk 固定 `app=73desk`，`edition` 为程序内置的发行版标识，须与清单一致。当前 Go 版只安装 `schema=5` 的双平台更新包。邮迹固定 `app=postmark-ledger`、`edition` 同样由程序内置，按 `linux-amd64` 或 `windows-amd64` 分包，另校验 `build` 和 `minimum_build`。两者的压缩包上限均为 64 MiB。

以下为解码后的内层示例，时间和摘要均为合成资料。**实际推送须发送包含签名的完整外层文件**。

```json
{
  "format": 1,
  "app": "73desk",
  "domain": "otahelp.npcteam.com",
  "edition": "<发行版标识>",
  "channel": "beta",
  "version": "0.1.4.beta",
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
  "version": "2.1.0.release",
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
| `404` | 未允许接收、托管更新尚未就绪、演示站点或路由无效 |
| `405`、`415` | 应使用 POST 和 `application/json` |
| 网络异常、`429` 或 `5xx` | 等待服务恢复后仅重试仍有效、未被替代的原始清单 |

## 为更新中心制包

使用当前发行版的同版本 Windows、Linux amd64 程序。在各自的平台目录中分别放置 `windows-amd64/73desk.exe` 和 `linux-amd64/73desk`。准备一个 UTF-8、1 至 6000 字的更新日志文件，并指定尚不存在的新输出目录。

```sh
./73desk hota prepare beta /offline/notes.txt /offline/pending /build/programs
```

成功后得到 `{sha256}.73desk`、`spec.json` 和 `SHA256SUMS.txt`。`spec.json` 仅含 `app,domain,edition,channel,version,schema,notes`。按中心的草稿接口分开提交版本字段与日志，由中心实测字节数和摘要。该命令不加载签名私钥，不生成可用的签名清单，也不会联网推送。

## 构建与中心签名

从干净源码运行 `node scripts/build.mjs` 生成两平台程序。客户端仅提供 `hota prepare`，不生成、不保管也不接收签名私钥。签名由更新中心受保护的签名服务完成，按发行版隔离。

Go 版 `.73desk` 使用 ZIP 容器，且只允许 `windows-amd64/73desk.exe` 与 `linux-amd64/73desk` 两个条目。程序包含 Vue 静态资源。安装时核对清单大小和摘要，复验两个文件的身份，按当前操作系统选择程序。旧 PHP 包与 Go 版不兼容，初次迁移请参照[迁移指南](migration.md)。更新不包含站点数据、执照、密钥、脚本或第三方数据库服务。

发布方先上传 `{sha256}.73desk`，复读核对后再原子切换同目录的 `latest.json`，最后把同一文件原样投递给获授权的站点。以下仅为保留域名示例。

```sh
curl -i -H "Content-Type: application/json" --data-binary "@latest.json" https://radio.example.invalid/desk/api/hota/push
```

## 故障恢复与本地操作

站点在数据目录的 `hota-go/{edition}/` 缓存包和清单，安装前强制重新获取并验签最新清单，要求签名与原文和已确认的版本一致。清单撤回、发生变化或下载不可用时，即使已有缓存也不执行安装。切换前核对可执行文件版本并运行只读数据检查。SQLite 在切换前额外创建数据库快照，远程库请事先自行备份。启动器使用一次性标识核对新进程的程序、发行版、平台和版本，并连续三次检查健康接口、本地站点信息和 Vue 首页。配置了内置 SSL 时也要等待 HTTPS 就绪。启动失败会切回上一版本。手动回退只更换程序，不回写业务数据库。自动安装不会连续重试同一失败包。跨结构迁移须另行发布和验证。

本地会话中的 `GET /api/updates` 提供版本状态。`POST /api/updates` 接受 `task`，只允许管理员使用。`settings` 需要 `channel`、`policy`（`manual`、`notify`、`auto`）、`accept_push`，开启自动模式还需 `consent=true`。`check`、`cancel` 无附加字段。`download`、`later`、`skip` 和 `upgrade` 需要 `sha256`。`upgrade` 和 `revert` 都要 `confirm=true`。共用推送后台不应登录这些管理接口。
