# 73Desk 与邮迹共用的 HOTA 更新推送管理系统

**实现范围**　独立项目 `hota-center` 提供 Go / Gin / Vue 3 发布后台、SQLite 订阅库、独立签名进程和持久投递队列。73Desk 与邮迹只负责接收、主动检查及站内安装。两款程序共用唯一更新域名 `otahelp.npcteam.com`，按程序路径、发行标识和独立公钥隔离。公开清单与程序包可不带下载令牌直接 GET。接收站点需按发行标识单独登记。

[OpenAPI 3.1 定义](hota-management.openapi.json)收录 21 个管理操作和 5 个分发操作。`x-status=implemented` 表示独立中心的管理接口，`client-contract` 表示客户端采用的分发协议。NPCTeam 更新中心使用域名 otahelp.npcteam.com，示例站点使用 `.invalid`。文中的 ID、时间、摘要和版本仅供联调参考。

## 一次发布怎么操作

1. 从「版本发布 → 新建发布」选择 73Desk 或邮迹。后台带出固定更新源和允许管理的发行标识，选择 Release 或 Beta。邮迹还需选平台。页面显示该组合最近一次发布的版本和时间。
2. 创建版本草稿，上传单个程序包，填写多行更新日志。可在发布前替换文件、编辑日志。每次改动都生成新的修订号。
3. 预览包摘要、实际大小、日志、来源、签名公钥指纹、目标站点及排除原因。可投递到全部匹配订阅，或从中选定部分站点。没有符合条件的接收方时允许预览，阻止一键推送。
4. 点击一次「确认发布并推送」。后台对这一版内容签名，从隔离存储回读校验更新包后切换清单，最后按目标列表投递清单。返回任务编号并展示每个站点的结果。
5. 失败时查看原因，重试允许重发的投递，或取消未开始的部分。站点管理员在本地选择查看日志、稍后处理、手动安装或授权自动升级。

**选定站点只限制主动通知的范围。** 一旦切换更新源的 `latest.json`，同一发行标识、平台和通道中有权访问该源的其他站点也能主动检查到更新。小范围测试请使用隔离的测试源或 Beta 通道。

## 程序、域名与版本

| 程序 | 固定 `app` 和 `domain` | `edition` | 包与专用字段 |
| --- | --- | --- | --- |
| 73Desk · 电波有信 | `73desk` · `otahelp.npcteam.com` | 由更新中心分配 | `.73desk`，最大 64 MiB。填写 `schema=5`，同一包内同时包含两个平台，不单独提交平台 |
| 邮迹 · 求戳信管理系统 | `postmark-ledger` · `otahelp.npcteam.com` | 由更新中心分配 | `.zip`，最大 64 MiB。填写 `platform`、`build`、`minimum_build` |

- 发布范围为 `app + domain + edition + channel`，邮迹再加 `platform`。平台取 `linux-amd64` 或 `windows-amd64`。分别维护对应的最新清单、历史版本和发布锁。程序目录由服务端配置，客户端不能提交新的更新源或任意下载地址。
- 在同一范围内，未作废的 `version` 唯一且按数字段递增。`release` 使用 `x.y.z.release`，`beta` 使用 `x.y.z.beta`。修订号在通道前递增，展示前缀 `V.` 不参与签名。发布时间不得倒退。邮迹的构建号同时递增，最低兼容构建不得大于新构建。已发布版本的包、日志和签名不可修改，纠错发布新版本。
- `base_url` 是**接收站点**的 HTTPS 根地址，保留端口和部署子目录，以 `/` 结尾。管理服务地址由部署方决定。三者用途不同。管理后台不得从请求 Host 推断更新源，也不得从日志、上传文件名或任意 URL 决定投递目标。
- 一次任务只发布一个范围的一个程序包和一份清单。同一版本的邮迹 Windows 与 Linux 包分别上传、签名、投递。服务端从原始包计算 `bytes` 与 `sha256`，只用确认后的内容生成清单。现有打包工具输出的程序包可作为上传文件。后台重新生成签名清单时，必须使用与该发行标识源码固定公钥配对的中心签名服务，不能修改离线签名文件中的日志后继续使用原签名。

## 分发协议

两款客户端只使用以下分发操作。字段、签名字节、示例清单、信任配置和各自管理员操作见[统一 HOTA v1 发布与推送](hota.md#统一-hota-v1-发布与推送)。

| 方法 | 主机和路径 | 调用方与结果 |
| --- | --- | --- |
| GET | `otahelp.npcteam.com/73desk/v1/{edition}/{channel}/latest.json` | 73Desk 检查版本，返回签名 JSON |
| GET | `otahelp.npcteam.com/73desk/v1/{edition}/{channel}/{sha256}.73desk` | 73Desk 下载原始程序包 |
| GET | `otahelp.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/latest.json` | 邮迹检查版本，返回签名 JSON |
| GET | `otahelp.npcteam.com/postmark-ledger/v1/{edition}/{channel}/{platform}/{sha256}.zip` | 邮迹下载原始程序包 |
| POST | `{base_url}api/hota/push` | 发布端原样发送上述对应的 `latest.json`，`Content-Type: application/json`，最多 64 KiB |

正式下载使用 HTTPS，要求 `200` 且不跟随重定向。两边的推送、拉取和安装均信任各自程序的 RSA 公钥。清单外层只有标准 Base64 的 `payload` 和 `signature`，签名对象为内层 UTF-8 原文字节，算法为 RSA-SHA256（PKCS#1 v1.5）。不另发通知文件或使用备用推送入口。投递不附管理员登录凭据、下载令牌或管理 API 令牌。

## 管理 API 约定

相对路径统一加 `/api/hota-admin/v1`，仅由独立管理后台实现。除文件上传外，请求和响应使用 UTF-8 JSON。时间均为 Unix 秒整数。成功直接返回表中对象，`204` 无正文。请求和响应字段定义、必填项及样例以 [OpenAPI](hota-management.openapi.json) 为准。

- **身份与权限。** 请求头 `Authorization: Bearer <短期访问令牌>`。中心按操作员配置中的 SHA-256 与过期时间校验令牌。按程序和发行标识分别授予 `read`、`targets`、`edit`、`publish`、`audit`，所需权限在定义中标作 `x-permission`。后台网页使用 HttpOnly Cookie，登录检查 Origin，已登录的写操作同时检查 Origin 和 CSRF。不得向浏览器提供发布私钥。
- **幂等。** 所有 POST、PUT、PATCH、DELETE 携带 `Idempotency-Key`。每次用户操作生成独立的 16 至 128 位字母、数字、下划线或短横线字符串。相同操作者、方法、路径和幂等键的成功结果至少保留 24 小时。鉴权后先检查重放，再检查修订。请求内容相同返回原状态和结果，内容不同返回 `409`。文件上传按实测文件摘要、后缀和表单摘要识别重试，忽略 multipart 边界。
- **并发修改。** 单个站点或版本的 GET、创建与编辑响应提供 `ETag`，如 `"3"`。对已有站点或版本执行修改、删除、上传、预览和发布时，传 `If-Match: "3"`。缺少返回 `428`，修订不符返回 `412`。预览不更改修订号。发布后续步骤通过任务 ID 查询。
- **分页。** 程序目录一次返回 `{items}`。其他列表支持 `cursor` 和 `limit`（默认 20，范围 1 至 100），统一返回 `{items,next_cursor}`，空串表示末页。翻页时保持筛选条件不变。
- **地址审核。** 订阅只接受已通过站点归属核验并明确授权的 HTTPS 域名，允许列表由管理服务部署方维护。规范化路径后拒绝账号、查询参数、片段及未授权端口。每次连接复核解析结果，禁止访问回环、内网、链路本地和保留地址，固定已校验的目标 IP、校验 TLS 主机名并禁止重定向。只在隔离测试环境替换为模拟传输。

### 程序与订阅

| 方法与路径 | 权限 | 请求与成功响应 |
| --- | --- | --- |
| `GET /apps` | `read` | `200` 可管理程序、域名、发行标识、平台、通道、包后缀与上限 |
| `GET /targets` | `read` | 可按 `app,domain,edition,platform,channel,enabled` 筛选。`200` 站点列表 |
| `POST /targets` | `targets` | `name,base_url,scope`。`201` 返回 `Target`，初始停用。同一网址和范围不可重复登记 |
| `GET /targets/{target_id}` | `read` | `200 Target`，含 `revision` 与 `enabled` |
| `PATCH /targets/{target_id}` | `targets` | 至少一项 `name,channel,enabled`。`200 Target`。程序、平台、发行标识或网址变更应重新登记 |
| `DELETE /targets/{target_id}` | `targets` | `204` 注销并停止后续投递，保留历史审计 |

登记示例使用 73Desk 的 Beta 通道。验明所有权、核对站点已允许接收且通道一致后，使用返回的 ETag 提交 `PATCH` 和 `{"enabled":true}`。客户端开关只作用于本地，不能替代名册登记。

```json
{
  "name": "演示台站",
  "base_url": "https://radio.example.invalid/desk/",
  "scope": {
    "app": "73desk",
    "domain": "otahelp.npcteam.com",
    "edition": "<发行标识>",
    "channel": "beta"
  }
}
```

### 版本、上传与一键推送

| 方法与路径 | 权限 | 请求与成功响应 |
| --- | --- | --- |
| `GET /releases` | `read` | 可按 `app,domain,edition,platform,channel,version,state` 查找。`200` 版本列表 |
| `POST /releases` | `edit` | 提交 `ReleaseSpec`，即发布范围、版本与产品专用字段。`201 Release`，初态 `draft` |
| `GET /releases/{release_id}` | `read` | `200 Release`，含修订、日志、包信息，已发布时含清单与下载地址 |
| `PATCH /releases/{release_id}` | `edit` | `{"notes":"多行纯文本"}`，1 至 6000 个字符。`200 Release` |
| `DELETE /releases/{release_id}` | `edit` | 仅可作废草稿。`204`，保留审计记录 |
| `PUT /releases/{release_id}/package` | `edit` | `multipart/form-data`，必填单文件 `file`，可选期望摘要 `sha256`。`200 Release` |
| `POST /releases/{release_id}/preview` | `publish` | `{"mode":"all"}` 或 `{"mode":"selected","target_ids":["t_01"]}`。`200 Preview`，含快照、指纹、目标数量与预览有效期 |
| `GET /previews/{preview_id}/targets` | `publish` | 可按 `eligible` 筛选。`200` 分页站点、入选状态和排除原因 |
| `POST /releases/{release_id}/publish` | `publish` | `{"preview_id":"v_01","confirm":true}`。`202 Job`，相同发布不能生成第二个任务 |

创建草稿的 JSON 如下。服务端生成 `id` 和 `revision`。邮迹版本用 `platform,build,minimum_build` 替换 `schema`，同时更换程序、域名和发行标识。

```json
{
  "app": "73desk",
  "domain": "otahelp.npcteam.com",
  "edition": "<发行标识>",
  "channel": "beta",
  "version": "0.1.4.beta",
  "schema": 5
}
```

例如 `r_01` 在创建、上传、编辑日志后分别返回修订 1、2、3。预览和发布都使用修订 3，每一步使用不同的幂等键。后端应将请求体里确认的预览绑定到当前发布范围，不能接受额外 URL 或强制安装标记。

```http
POST /api/hota-admin/v1/releases/r_01/publish HTTP/1.1
Host: console.example.invalid
Authorization: Bearer <短期令牌>
Content-Type: application/json
Idempotency-Key: release_r01_send_0001
If-Match: "3"

{"preview_id":"v_01","confirm":true}
```

`202` 表示已创建任务。界面可以按返回的 `id` 查询进度。

```json
{
  "id": "j_01",
  "release_id": "r_01",
  "preview_id": "v_01",
  "kind": "publish",
  "state": "queued",
  "published": false,
  "total": 1,
  "accepted": 0,
  "failed": 0,
  "skipped": 0,
  "created": 1798502400,
  "updated": 1798502400
}
```

### 任务、结果和审计

| 方法与路径 | 权限 | 请求与成功响应 |
| --- | --- | --- |
| `GET /jobs` | `read` | 筛选 `release_id,state`。`200` 发布与重试任务列表 |
| `GET /jobs/{job_id}` | `read` | `200 Job`，含是否已切换清单、状态、计数和时间 |
| `GET /jobs/{job_id}/deliveries` | `read` | 筛选 `target_id,state`。`200` 每个目标的状态、尝试次数、最近 HTTP 状态、错误码、重试时间 |
| `POST /jobs/{job_id}/retry` | `publish` | `{"delivery_ids":["d_02"]}`，仅接收该任务中可重试的失败项。`202 Job`，子任务带 `parent_job_id` |
| `POST /jobs/{job_id}/cancel` | `publish` | `{"reason":"停止剩余通知"}`，必填 1 至 500 个字符。`202 Job`，进度以再次查询为准 |
| `GET /audit-events` | `audit` | 筛选 `app,edition,resource_id,actor,action,from,to`。`200` 脱敏操作记录，时间区间左闭右开 |

单站投递结果的示例如下。`accepted` 表示收到 `204`，不能从中判断该站点是否选择或成功执行了安装。

```json
{
  "id": "d_01",
  "target_id": "t_01",
  "state": "accepted",
  "attempts": 1,
  "retryable": false,
  "http_status": 204,
  "last_attempt": 1798502410
}
```

### 错误和恢复方式

管理 API 的失败响应使用下列结构。`field` 可选。以下约定不适用于站点推送入口，后者只读取 HTTP 状态码。

```json
{
  "error": {
    "code": "preview_stale",
    "message": "预览已失效，请刷新并重新核对。",
    "request_id": "req_9"
  }
}
```

| HTTP | 典型错误码 | 管理员可采取的操作 |
| --- | --- | --- |
| `400`、`415` | `invalid_request`、`unsupported_media_type` | 检查请求、幂等键、JSON 或上传编码 |
| `401`、`403`、`404` | `unauthenticated`、`forbidden`、`not_found` | 重新登录或检查资源及程序权限 |
| `409` | `preview_stale`、`version_conflict`、`idempotency_conflict`、`job_busy` | 重新读取版本，确认是否已有任务，必要时重新预览 |
| `412`、`428` | `revision_mismatch`、`revision_required` | 获取最新 ETag，核对修改后提交 |
| `413`、`422` | `package_too_large`、`package_mismatch`、`invalid_notes`、`no_targets` | 修正包、字段、日志或目标后再试 |
| `429`、`500`、`503` | `rate_limited`、`internal_error`、`service_unavailable` | 按 `Retry-After` 等待或查询任务。无法确定写请求结果时使用原幂等键重试 |

## 发布执行和故障边界

1. **校验草稿。** 包存入隔离区。限制压缩与展开大小、文件数、路径和归档类型，不执行上传的代码。73Desk Go 版逐项核对 `.73desk` 内两个固定路径、程序发行标识、平台和版本，结构版本为 `5`。邮迹核对 ZIP 文件布局、程序内的发行标识、版本和平台标记，并核对受信构建记录中的构建号。邮迹的 `build.json` 由操作员经发行渠道核验后，在正式中心本机用 `trust` 登记，网页只上传 `package.zip`。校验或替换失败时保留原草稿与原文件。
2. **冻结预览。** 预览有效 10 分钟，包含修订、日志、包摘要、签名公钥指纹、同范围最新版本和目标修订。编辑任何相关内容即失效。预览不签名、不开放下载、不通知站点。确认受当前操作员、预览 ID 和版本修订约束。确认时重新核对授权、预览、可用目标和最新版本。
3. **签名与发布。** 同范围串行发布。以事务将草稿从 `draft` 改为 `publishing` 并创建唯一任务。使用与程序和发行标识绑定的本地签名进程或部署方配置的签名器，传入不可变的原始清单字节。私钥引用只来自服务端部署配置。签名后用对应公钥复验，连同完整外层和摘要持久保存。此处为内部调用，不向浏览器开放通用签名接口。
4. **保证发布顺序。** 包按 SHA-256 在 SQLite 存储。回读核对后，在同一事务中保存签名原文、发布状态和投递状态，再以发布锁和原清单版本为条件原子替换 `latest.json`。失败时保留原清单，不发通知。若切换结果未知，先读取源站核对。确认未切换才允许回到草稿。确认已切换则标为 `published`，按原目标快照恢复待发送项，禁止再次签名或覆盖已发布版本。
5. **执行投递。** 以发布版本和目标 ID 去重。发送前核对订阅仍启用、所属范围未改变、清单仍有效且仍是最新版本。超时或 `429`、`5xx` 可对同一内容有限重试，遵守 `Retry-After`。`400/403/404/405/415` 停止自动重发，由管理员核对。旧版本已被替代或地址变更时记为 `skipped`。`204` 直接完成，不作安装回报。
6. **取消与审计。** 取消只停止未执行步骤，已开始的请求记录真实结果。已发布的清单不撤回，安装回滚由站点处理。保存操作人、程序范围、版本、摘要、修订、任务、目标、时间和结果，关联 `request_id`。日志禁止记录密钥、令牌、授权头、站点密码及未经筛选的响应体。

任务正常经过 `queued → publishing → delivering`，重试子任务跳过发布阶段，终态为 `succeeded`、`partial` 或 `failed`。请求取消经过 `cancelling → cancelled`。`published` 单独记录源站清单是否已切换。单站状态取 `queued`、`sending`、`accepted`、`failed`、`skipped` 或 `cancelled`，不得展示为“已安装”。

## 联调验收

- 两个产品各用临时密钥。以两款程序的真实离线打包产物验证模板、摘要、签名和路径。交叉投递、跨通道、错发行标识、错平台、错误域名、过期、额外字段或同版本换包均应拒绝。
- 在隔离接收站点验证未开启时 `404`、错误方法 `405`、错误媒体类型 `415`、空正文与 65,537 字节 `400`、不合规签名 `403`、合法或重复 `204`。旧查询入口无效。手动模式不入安装队列，自动模式仍需站点授权。
- 同时提交相同和不同幂等键，模拟编辑后使用旧预览、上传中断、签名服务故障、切换清单前后进程退出、部分站点超时及重试期间停用。核对只产生一个发布版本，无提前投递，恢复时复用原签名，重试不会扩大受众。
- 仅用本机临时目录、合成数据和模拟传输验证。预览和清单的过期行为可用受控时钟模拟。验收记录分别报告客户端测试、管理服务测试和实际部署状态。

## 版本和联调记录

独立中心 0.1.0-beta.1 已用 73Desk 1.0.0-beta.3 的两个双平台包，以及邮迹 2.0.0-beta.83 的多个平台 ZIP 做本机离线验收。四个接收器分别验证同版清单和合成的更高版本清单。两套业务数据、生产密钥、DNS 和公网更新源均不参与测试。生产部署与授权试点见 [TODO](../TODO.md)。
