# 73Desk 验证与开发

以下脚本仅对临时数据目录和回环服务运行。请勿传入生产数据库、真实密钥或客户资料。在根目录完成 `cd web`、`npm ci`、`cd ..` 和 `node scripts/build.mjs` 后再运行。Go 分支的构建和迁移回归均不需要 PHP 解释器或旧版源码。

## 后端

```sh
cd server
go test -count=1 -v ./...
go vet ./...
```

- 登录按凭据分配角色。普通成员无权读工作人员台账、扫描批次、账号和后台配置。校验同名账号、表单令牌、停用、恢复码重放和旧会话撤销。
- 业务回归覆盖卡签核销 50/35、释放后新版次、换号重放、台账筛选导出、双面上传、模拟模型授权、多条通联、台站停用后拒绝提交、重复预警、提交重放和临时图片清除。
- 迁移回归构造四个历史结构版本，每个迁移后连续打开三次。另从 `server/testdata/php-v4.json` 读取原版 PHP 用虚构密码和独立测试密钥生成的 bcrypt 哈希、百炼、QRZ 和 SMTP 密文，核对迁移后可用和旧库摘要不变，缺失密钥应拒绝。
- `server/migration_audit_test.go` 验证已提交 WAL 记录、缺表、缺列、唯一约束变化、配置缺失、旧草稿与入账入口、换号后的批次归属及会员补交执照。模拟不同服务商的认证头，测试不发送真实凭据。将文件复制到临时目录后再做异常场景测试，不要改动正式库。
- 站点测试用临时证书验证实际 TLS 握手、子目录、端口占用、错误域名、协议锁定、原地址恢复和外部 SSL。邮件使用合成账号和本地 SMTP 捕获器。
- `TestTemporaryServers` 为可选 Windows 测试，设置 `DESK_TEST_MYSQL_BIN` 为含 `mysql_install_db.exe` 和 `mysqld.exe` 的 MariaDB 工具目录，`DESK_TEST_POSTGRES_BIN` 为 PostgreSQL 便携程序 bin 目录。程序会另建临时目录，在随机回环端口验证 SQLite → 服务端 → SQLite 的数据、序号、图片与加密设置，不接收已有业务库连接。条件不满足会显示 SKIP。

## 迁移与运行版本核对

1. 在隔离环境用完整合成库跑 `-migrate-from`，以 `-check` 确认 v5 结构和凭据。分别验证原表、执照字节、标签关系及模型路由。识卡缓存按转换后的批次、图像、所有者和到期时间比对。
2. 用缺表、唯一约束变化、密钥错误或图片缺失的副本检查失败路径。失败后应保留源库和已有目标，不应留下可用的半成品。已迁入 Go 的实例直接检查原 Go 数据目录。
3. 用 `-version` 核对程序标识，启动后检查 `GET /api/health` 返回的 `app`、`edition` 与 `version`。已有管理员的正式实例不应重新出现创建管理员页面。

## 浏览器与实际程序升级

在根目录运行。`DESK_TEST_EXE` 必须是本次构建的可执行程序绝对路径。以下为 PowerShell 示例。

```powershell
$env:DESK_TEST_EXE = (Resolve-Path 'release/*/windows-amd64/73desk.exe').Path
node tests/workflow.cjs
node tests/visual.cjs
node tests/workflow.cjs --webkit
node tests/visual.cjs --webkit
node tests/update-cycle.cjs
```

浏览器测试需 Playwright 对应的 Chromium / WebKit。可通过 `DESK_CHROME` 指定已安装的 Chrome 可执行文件，`PLAYWRIGHT_BROWSERS_PATH` 指定已有浏览器缓存。设置 `DESK_TEST_SHOTS` 可保存合成数据截图。`workflow.cjs` 使用新库验证第一次配置、收发、寄送签收、识卡、标签、设置、账号登录和移动用户申请。`visual.cjs` 在隔离演示中检查桌面和手机宽度的导航、工作台和设置页。

`update-cycle.cjs` 使用 Go 构建覆盖文件生成两个后续测试版本，不修改源码。它只为临时启动器注入本地模拟传输，测试进程在内存生成临时签名密钥，只将测试公钥编译到隔离测试程序中，再验证一次性对接、双平台包及模拟清单。通过本机 HTTP 投递，验证清单被替换时阻止安装、手动升级、主动回退和新进程故障后自动恢复。它不会访问真实更新中心或发布产品。

## 验签与升级

`TestUpdateAccessStatus` 核对公钥指纹、外部公钥覆盖无效，以及未对接也能检查更新。`TestPairing` 用本机模拟的更新中心验证对接请求、成功、Key 失效、程序不符、指纹或范围不符、保存失败回滚、重新对接，以及凭据不出现在接口、日志和数据库明文中。`TestDottedReleaseVersions` 验证通道与修订号，`TestLegacyOfferDoesNotBlockLogin` 验证旧格式通知不阻断登录。

## 当前验证边界

开发验证已覆盖 Windows x64、Linux x64 交叉构建、Chromium 和 WebKit、临时 SQLite、MariaDB 10.4、PostgreSQL 16 与本机模拟接口。WebKit 模拟不能代替 iPhone 真机，交叉编译也不代表已完成 Linux 部署。真实服务、热敏打印和公网 TLS 的后续验证见 [TODO](../TODO.md)。
