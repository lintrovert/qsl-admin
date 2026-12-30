const { test, assert, wait } = require("./browser.cjs");
test(async ({ page, base, snap, errors }) => {
  const p = await page(1410, 950),
    btn = (name, tab = p) => tab.getByRole("button", { name, exact: true }),
    label = (name, tab = p) => tab.getByLabel(name, { exact: true });
  const drawer = p.locator(".n-drawer-content");
  const type = (name, v, tab = p) => label(name, tab).fill(v);
  const go = async (name, sel) => {
    await p.goto(base + "#" + name);
    await p.locator(sel).first().waitFor();
  };
  const password = "sample-only-73Desk";
  await p.getByText("创建管理员", { exact: true }).first().waitFor();
  await snap(p, "setup");
  await btn("配置数据库 · 默认 SQLite").click();
  await p.getByText("目标数据库", { exact: false }).first().waitFor();
  await btn("继续使用 SQLite").click();
  await type("显示名称", "演示管理员");
  await type("登录名", "deskadmin");
  await p.locator('input[autocomplete="new-password"]').fill(password);
  await btn("创建管理员").click();
  await p.getByText("从你的第一个台站开始").waitFor();
  await snap(p, "empty");
  await btn("添加台站").click();
  await type("本方台站呼号", "test1a", drawer);
  await type("台站名称", "岸边电台", drawer);
  await btn("保存台站", drawer).click();
  await p.getByText("托管 1 个启用台站", { exact: false }).waitFor();
  await btn("登记卡片").click();
  await type("对方呼号", "TEST3B/P", drawer);
  await btn("发卡", drawer).click();
  await type("收件人", "合成测试员", drawer);
  await type("邮编", "123456", drawer);
  await type("邮寄地址", "虚构省样本市测试路 73 号", drawer);
  await snap(p, "entry");
  await btn("确认登记", drawer).click();
  await btn("打印地址签", drawer).click();
  await p.locator(".paper").first().waitFor();
  assert.match(await p.locator(".paper").innerText(), /测试路 73/);
  await snap(p, "print-address");
  await btn("关闭预览").click();
  await btn("登记寄出", drawer).click();
  await type("寄送方式", "测试寄送", drawer);
  await type("运单号", "DEMO-2026", drawer);
  await btn("确认寄出", drawer).click();
  await btn("确认签收", drawer).click();
  await drawer.getByText("已签收", { exact: true }).waitFor();
  await p.keyboard.press("Escape");
  await p.waitForSelector(".n-drawer-content", { state: "hidden" });
  await go("scan", ".dropzone");
  await btn("体验合成样卡").click();
  await btn("识别当前卡片").click();
  await label("选中第 2 条通联").waitFor();
  await snap(p, "review");
  await label("选中第 1 条通联").check();
  await label("选中第 2 条通联").check();
  await btn("检查并预览入账").click();
  await p.getByText(/本批将登记 1 张收卡，2 条通联/).waitFor();
  await p.getByText("我已核对原图", { exact: false }).click();
  await btn("确认批量入账").click();
  await btn("打印本批卡签").click();
  await p.locator(".paper").first().waitFor();
  assert.equal(await p.locator(".paper").count(), 1);
  assert.match(await p.locator(".paper").innerText(), /TEST3B-/);
  await snap(p, "print-card");
  await btn("关闭预览").click();
  await go("labels", ".page-head");
  await btn("预打印标签").click();
  await type("对方呼号", "TEST5E", drawer);
  await type("预留标签枚数", "4", drawer);
  await btn("生成预打印批次", drawer).click();
  await type("实际使用枚数", "3", drawer);
  await btn("确认核销", drawer).click();
  await drawer.getByText(/已使用 3 枚/).waitFor();
  await p.keyboard.press("Escape");
  await go("cards", ".table-wrap");
  await p.getByText("共 5 条", { exact: false }).waitFor();
  await p.getByLabel("全选本页").check();
  await btn("打印卡签").click();
  await p.locator(".paper").first().waitFor();
  assert.equal(await p.locator(".paper").count(), 5);
  await btn("关闭预览").click();
  await go("settings", ".settings-content");
  await p.locator(".url-pair select").selectOption("https");
  await p.locator(".url-pair input").fill("radio.example.invalid/qsl");
  await btn("保存地址").click();
  await p
    .getByText("https://radio.example.invalid/qsl/", { exact: true })
    .waitFor();
  await go("models", ".models-layout");
  await p
    .locator(".provider-list button")
    .filter({ hasText: "阿里云百炼" })
    .click();
  await p.locator('input[type="password"]').fill("synthetic-73desk-test");
  await label("用于 AI 智能识卡").check();
  await btn("保存配置").click();
  await p.getByText("密钥已保存", { exact: true }).first().waitFor();
  await p.getByText("当前已启用 AI 智能识卡", { exact: true }).waitFor();
  assert.equal(await p.locator('input[type="password"]').inputValue(), "");
  assert(!(await p.content()).includes("synthetic-73desk-test"));
  await go("database", ".form-panel");
  await p.getByText("目标数据库", { exact: false }).waitFor();
  await snap(p, "database");
  await p.getByLabel("目标数据库").selectOption("postgres");
  await p.getByLabel("端口").waitFor();
  assert.equal(await p.getByLabel("端口").inputValue(), "5432");
  await p.getByLabel("目标数据库").selectOption("mysql");
  assert.equal(await p.getByLabel("端口").inputValue(), "3306");
  await go("mail", ".settings-content");
  await go("updates", ".settings-content");
  await p.getByText(/otahelp\.npcteam\.com/).waitFor();
  await p.getByText("已载入", { exact: true }).waitFor();
  await p.getByText("已启动", { exact: true }).waitFor();
  await p.getByText("内置公钥指纹 · SHA-256", { exact: true }).waitFor();
  await p.getByRole("heading", { name: "73Desk", exact: true }).waitFor();
  assert.equal(await btn("检查更新").isDisabled(), false);
  // 页面只向本站提交 Key。远端结果在页面层模拟，不访问更新中心。
  await p.getByText("未对接", { exact: true }).waitFor();
  const keyInput = p.getByLabel("对接 Key"),
    fakeKey = "npcpair_synthetic-browser-key";
  assert.equal(await keyInput.getAttribute("type"), "password");
  assert.equal(
    await p.getByLabel("更新中心地址").inputValue(),
    "https://otahelp.npcteam.com",
  );
  const current = (await (await p.request.get(base + "api/updates")).json())
    .data;
  let accept = false,
    sent;
  await p.route("**/api/updates", async (route) => {
    if (route.request().method() !== "POST") return route.continue();
    sent = route.request().postDataJSON();
    await route.fulfill(
      accept
        ? {
            json: {
              data: {
                ...current,
                paired: true,
                paired_channel: "beta",
                paired_at: 1798540394,
                paired_site: "https://radio.example.invalid/",
                channel: "beta",
                accept_push: true,
                push_ready: true,
              },
            },
          }
        : { status: 422, json: { error: "对接 Key 无效，请刷新对接。" } },
    );
  });
  await keyInput.fill(fakeKey);
  await btn("对接").click();
  await p.locator("p.error").getByText("对接 Key 无效").waitFor();
  assert.deepEqual(errors.splice(0), ["422 /api/updates"]);
  assert.deepEqual(sent, {
    task: "pair",
    hub: "https://otahelp.npcteam.com",
    key: fakeKey,
  });
  assert.equal(await keyInput.inputValue(), "");
  await p.getByText("未对接", { exact: true }).waitFor();
  accept = true;
  await keyInput.fill(fakeKey);
  await btn("对接").click();
  await p.getByText("已对接", { exact: true }).waitFor();
  assert.equal(await keyInput.count(), 0);
  await snap(p, "pairing");
  await btn("重新对接").click();
  assert.equal(await keyInput.inputValue(), "");
  assert(!(await p.content()).includes(fakeKey));
  await p.unroute("**/api/updates");
  const m = await page(390, 844);
  await btn("注册个人账号", m).click();
  await type("登录名", "member01", m);
  await type("电台呼号", "TEST3B", m);
  await m.locator('input[autocomplete="new-password"]').fill(password);
  await m.locator("input[type=file]").setInputFiles({
    name: "test.pdf",
    mimeType: "application/pdf",
    buffer: Buffer.from("%PDF-1.7\n% dummy\n%%EOF"),
  });
  await btn("注册个人账号", m).click();
  await btn("申请卡片", m).first().waitFor();
  await snap(m, "member");
  // 仅补交执照，不创建第二份申请，也不依赖已有的开放台站。
  await go("requests", ".panel");
  await p.getByRole("button", { name: /执照核验 1/ }).click();
  await p.getByText("核验执照", { exact: true }).click();
  await drawer.locator("select").first().selectOption("rejected");
  await drawer.locator("textarea").fill("请补交清晰的执照");
  await drawer.locator("input[type=checkbox]").check();
  await btn("确认审核", drawer).click();
  await p.waitForSelector(".n-drawer-content", { state: "hidden" });
  await m.reload();
  await btn("重新提交执照", m).waitFor();
  await m.locator("input[type=file]").setInputFiles({
    name: "new-proof.pdf",
    mimeType: "application/pdf",
    buffer: Buffer.from("%PDF-1.7\n% replacement\n%%EOF"),
  });
  await btn("重新提交执照", m).click();
  await m.getByText(/电台执照正在审核中/).waitFor();
  await m.getByText(/还没有申请记录/).waitFor();
  await p.goto(base + "#home");
  await p.locator(".stats").waitFor();
  await m.goto(base + "#apply");
  await type("收件人", "虚构用户", m);
  await type("收件地址", "测试用地址 73", m);
  await btn("提交申请", m).click();
  await btn("撤回", m).waitFor();
  await go("requests", ".table-wrap");
  await p.getByRole("button", { name: /执照核验 1/ }).click();
  await p.getByText("核验执照", { exact: true }).click();
  await drawer.locator("input[type=checkbox]").check();
  await btn("确认审核", drawer).click();
  await p.waitForSelector(".n-drawer-content", { state: "hidden" });
  await p.locator("button.call").first().click();
  await drawer.locator("input[type=checkbox]").check();
  await btn("确认审核", drawer).click();
  await p.waitForSelector(".n-drawer-content", { state: "hidden" });
  await m.reload();
  await m.getByText("已通过", { exact: true }).first().waitFor();
  await m.getByText("待寄出", { exact: true }).first().waitFor();
  await snap(m, "approved");
  await p.reload();
  await p.locator('button[title="退出登录"]').click();
  await p.getByText("用户登录").waitFor();
  await type("登录名", "deskadmin");
  await p.locator('input[autocomplete="current-password"]').fill(password);
  await btn("登录").click();
  await p.locator(".workspace").waitFor();
  console.log(
    "PASS：初始化、台站、卡签地址签、寄出签收、多通联、批量打印、预留核销、配置隔离、移动会员申请与审核",
  );
}).catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
