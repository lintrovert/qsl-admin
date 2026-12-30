const assert = require("node:assert/strict");
const fs = require("node:fs/promises");
const { spawn, execFileSync } = require("node:child_process");
const path = require("node:path");
const os = require("node:os");
const net = require("node:net");
const { once } = require("node:events");
const { setTimeout: wait } = require("node:timers/promises");
const pw = require(
  require.resolve("playwright", { paths: [path.resolve(__dirname, "../web")] }),
);
const binary = process.env.DESK_TEST_EXE;
const shots = process.env.DESK_TEST_SHOTS;
const safari = process.argv.includes("--webkit");
async function test(fn, demo = false) {
  assert.ok(
    binary && path.isAbsolute(binary),
    "设置 DESK_TEST_EXE 为构建出的 73Desk 绝对路径",
  );
  const temp = await fs.mkdtemp(path.join(os.tmpdir(), "73desk-ui-"));
  const port = net.createServer().listen(0, "127.0.0.1");
  await once(port, "listening");
  const host = "127.0.0.1:" + port.address().port;
  await new Promise((r) => port.close(r));
  const base = "http://" + host + "/";
  if (shots) await fs.mkdir(shots, { recursive: true });
  const app = spawn(
    binary,
    ["-addr", host, "-data", temp, ...(demo ? ["-demo"] : [])],
    {
      cwd: temp,
      windowsHide: true,
      stdio: ["ignore", "ignore", "pipe"],
      env: {
        ...process.env,
        TMP: temp,
        TEMP: temp,
        DESK_SUPERVISED: "",
        QSL_ADMIN_HOTA_PUBLIC_KEY: "",
        QSL_ADMIN_SCAN_ENABLED: "0",
        QSL_ADMIN_SCAN_API_KEY: "",
        QSL_ADMIN_SCAN_MODEL: "",
        QSL_ADMIN_SCAN_ENDPOINT: "",
        QSL_ADMIN_QRZ_USER: "",
        QSL_ADMIN_QRZ_PASSWORD: "",
      },
    },
  );
  const exit = once(app, "exit");
  let logs = "";
  app.stderr.on("data", (v) => (logs += v));
  let browser,
    errors = [];
  try {
    for (let i = 0; i < 80; i++) {
      if (app.exitCode !== null) throw Error("启动失败 " + logs);
      try {
        const r = await fetch(base + "api/health");
        if (r.ok) break;
      } catch {}
      await wait(100);
    }
    browser = await (safari ? pw.webkit : pw.chromium).launch({
      headless: true,
      ...(!safari && process.env.DESK_CHROME
        ? { executablePath: process.env.DESK_CHROME }
        : {}),
    });
    async function page(width = 1440, height = 930) {
      const tab = await browser.newPage({
        viewport: { width, height },
        locale: "zh-CN",
        timezoneId: "Asia/Shanghai",
      });
      tab.setDefaultTimeout(safari ? 25000 : 8000);
      tab.on("response", (r) => {
        if (r.status() >= 400)
          errors.push(r.status() + " " + new URL(r.url()).pathname);
      });
      tab.on("pageerror", (e) => errors.push(e.message));
      tab.on("console", (m) => {
        if (m.type() === "error")
          console.log("browser", m.text().slice(0, 150));
      });
      tab.on("dialog", (d) => d.accept());
      await tab.route("**/*", (r) =>
        r.request().url().startsWith(base) ||
        r.request().url().startsWith("data:")
          ? r.continue()
          : (errors.push("意外的外部请求"), r.abort()),
      );
      await tab.goto(base);
      return tab;
    }
    async function snap(tab, name) {
      await tab.evaluate(() => document.fonts.ready);
      await wait(360);
      if (shots)
        await tab.screenshot({
          path: path.join(shots, name + ".png"),
          fullPage: false,
        });
      const overflow = await tab.evaluate(
        () => document.documentElement.scrollWidth - innerWidth,
      );
      assert(overflow <= 1, "页面溢出 " + name + " " + overflow);
    }
    await fn({ page, base, snap, browser, errors });
    assert.deepEqual(errors, []);
    console.log(
      "PASS",
      safari ? "WebKit" : "Chromium",
      demo ? "合成演示" : "独立空库",
    );
  } catch (e) {
    console.log(logs.slice(-800), errors.slice(-6));
    if (shots && browser)
      for (const ctx of browser.contexts()) {
        const p = ctx.pages()[0];
        if (p)
          await p
            .screenshot({
              path: path.join(
                shots,
                "failure-" + browser.contexts().indexOf(ctx) + ".png",
              ),
            })
            .catch(() => {});
      }
    throw e;
  } finally {
    if (browser) await browser.close();
    if (app.exitCode === null && !demo) {
      try {
        execFileSync(binary, ["-stop", "-data", temp], {
          windowsHide: true,
          stdio: "ignore",
          cwd: temp,
        });
      } catch {}
      await Promise.race([exit, wait(2500)]);
    }
    if (app.exitCode === null) app.kill();
    await exit;
    if (
      path.dirname(temp) === path.resolve(os.tmpdir()) &&
      path.basename(temp).startsWith("73desk-ui-")
    )
      await fs.rm(temp, {
        recursive: true,
        force: true,
        maxRetries: 4,
        retryDelay: 300,
      });
  }
}
module.exports = { test, assert, wait };
