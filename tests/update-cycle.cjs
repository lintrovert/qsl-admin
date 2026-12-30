// 用隔离的版本覆盖层构建两个后续版本，测试真实的本地进程切换，全程不访问更新源。
const assert = require("node:assert/strict");
const { spawn, execFileSync } = require("node:child_process");
const { once } = require("node:events");
const { setTimeout: wait } = require("node:timers/promises");
const {
  createHash,
  verify,
  sign,
  generateKeyPairSync,
} = require("node:crypto");
const fs = require("node:fs/promises");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const binary = process.env.DESK_TEST_EXE;
const server = path.resolve(__dirname, "../server");
async function main() {
  assert(binary && path.isAbsolute(binary));
  const tmp = await fs.mkdtemp(path.join(os.tmpdir(), "73desk-cycle-")),
    data = path.join(tmp, "data");
  const { privateKey, publicKey } = generateKeyPairSync("rsa", {
    modulusLength: 3072,
  });
  const der = publicKey.export({ type: "spki", format: "der" });
  const publisherPath = path.join(tmp, "publisher.go");
  const env = {
    ...process.env,
    DESK_SUPERVISED: "",
    QSL_ADMIN_HOTA_PUBLIC_KEY: "ignored-by-fixed-key-client",
    DESK_TEST_FEED: path.join(tmp, "feed"),
    QSL_ADMIN_SCAN_ENABLED: "0",
    QSL_ADMIN_SCAN_ENDPOINT: "",
    QSL_ADMIN_SCAN_API_KEY: "",
    QSL_ADMIN_SCAN_MODEL: "",
  };
  const opts = { env, windowsHide: true, cwd: server };
  const id = execFileSync(binary, ["-version"], opts)
    .toString()
    .trim()
    .split("/");
  const edition = id[2],
    v = id[3];
  assert.match(edition, /^[a-z]+$/);
  const cache = path.join(data, "hota-go", edition);
  let processHandle,
    closed,
    logs = "";
  try {
    // 临时签名只在测试进程内进行。覆盖文件只写入对应公钥，不接触任何正式签名凭据。
    await fs.writeFile(
      publisherPath,
      "package main\nconst publisherEdition = " +
        JSON.stringify(edition) +
        "\nconst publisherSPKI = " +
        JSON.stringify(der.toString("base64")) +
        "\nconst publisherSHA256 = " +
        JSON.stringify(createHash("sha256").update(der).digest("hex")) +
        "\n",
    );
    await fs.mkdir(cache, { recursive: true });
    await fs.mkdir(env.DESK_TEST_FEED);
    const base = path.join(server, "main.go"),
      src = await fs.readFile(base, "utf8");
    // 仅在临时编译的进程里注入本地传输。生产程序没有可改写的发布域名或测试入口。
    const transport = {
      [path.join(server, "publisher.go")]: publisherPath,
      [path.join(server, "offline_transport.go")]: path.resolve(
        __dirname,
        "offline-transport.go.txt",
      ),
    };
    const overlayPath = path.join(tmp, "base-overlay.json");
    await fs.writeFile(overlayPath, JSON.stringify({ Replace: transport }));
    const launcher = path.join(
      tmp,
      process.platform === "win32" ? "fixture.exe" : "fixture",
    );
    execFileSync(
      "go",
      [
        "build",
        "-overlay",
        overlayPath,
        "-ldflags",
        "-s -w",
        "-o",
        launcher,
        ".",
      ],
      opts,
    );
    assert.equal(
      execFileSync(launcher, ["-version"], opts).toString().trim(),
      id.join("/"),
    );
    async function prepare(version, broken) {
      const area = path.join(tmp, version),
        input = path.join(area, "input"),
        output = path.join(area, "output"),
        notes = path.join(area, "notes");
      const overlay = path.join(area, "overlay.json"),
        code = path.join(area, "main.go");
      await fs.mkdir(area);
      await fs.writeFile(notes, "来自隔离测试的发布说明 · " + version);
      let next = src.replace(
        'const version = "' + v + '"',
        'const version = "' + version + '"',
      );
      assert.notEqual(next, src);
      if (broken)
        next = next.replace(
          "handler := s.routes()",
          'if os.Getenv("DESK_SUPERVISED")=="1" { os.Exit(8) }; handler := s.routes()',
        );
      await fs.writeFile(code, next);
      await fs.writeFile(
        overlay,
        JSON.stringify({ Replace: { [base]: code, ...transport } }),
      );
      let local = "";
      for (const target of ["windows", "linux"]) {
        const out = path.join(
          input,
          target + "-amd64",
          "73desk" + (target === "windows" ? ".exe" : ""),
        );
        await fs.mkdir(path.dirname(out), { recursive: true });
        execFileSync(
          "go",
          ["build", "-overlay", overlay, "-ldflags", "-s -w", "-o", out, "."],
          {
            ...opts,
            env: { ...env, GOARCH: "amd64", GOOS: target, CGO_ENABLED: "0" },
          },
        );
        if ((target === "windows") === (process.platform === "win32"))
          local = out;
      }
      execFileSync(
        local,
        ["hota", "prepare", "beta", notes, output, input],
        opts,
      );
      const spec = JSON.parse(
        await fs.readFile(path.join(output, "spec.json"), "utf8"),
      );
      const filename = (await fs.readdir(output)).find((n) =>
        n.endsWith(".73desk"),
      );
      const pkg = await fs.readFile(path.join(output, filename));
      const published = Math.floor(Date.now() / 1000);
      const meta = {
        ...spec,
        format: 1,
        published,
        expires: published + 86400,
        sha256: createHash("sha256").update(pkg).digest("hex"),
        bytes: pkg.length,
      };
      assert.equal(filename, meta.sha256 + ".73desk");
      const bytes = Buffer.from(JSON.stringify(meta));
      const signature = sign("sha256", bytes, privateKey);
      const raw = Buffer.from(
        JSON.stringify({
          payload: bytes.toString("base64"),
          signature: signature.toString("base64"),
        }),
      );
      assert(verify("sha256", bytes, publicKey, signature));
      assert.deepEqual(
        [meta.app, meta.domain, meta.edition, meta.schema, meta.version],
        ["73desk", "otahelp.npcteam.com", edition, 5, version],
      );

      assert.equal(meta.bytes, pkg.length);
      assert.equal(createHash("sha256").update(pkg).digest("hex"), meta.sha256);
      await fs.writeFile(path.join(cache, filename), pkg);
      return { raw, meta };
    }
    const next = "1.1.90.beta",
      bad = "1.1.91.beta";
    const good = await prepare(next, false),
      broken = await prepare(bad, true);
    const reserve = net.createServer().listen(0, "127.0.0.1");
    await once(reserve, "listening");
    const address = "127.0.0.1:" + reserve.address().port;
    await new Promise((f) => reserve.close(f));
    const api = "http://" + address + "/api/";
    processHandle = spawn(launcher, ["-addr", address, "-data", data], {
      ...opts,
      stdio: ["ignore", "ignore", "pipe"],
    });
    processHandle.stderr.on("data", (b) => (logs += b));
    closed = once(processHandle, "exit");
    async function ready(target, since) {
      for (let i = 0; i < 190; i++) {
        if (processHandle.exitCode != null)
          throw Error("启动器退出 " + logs.slice(-390));
        try {
          const h = await (
            await fetch(api + "health", { signal: AbortSignal.timeout(800) })
          ).json();
          if (h.version === target && (!since || logs.length > since)) {
            await wait(750);
            return;
          }
        } catch {}
        await wait(170);
      }
      throw Error("启动校验超时 " + target + " " + logs.slice(-350));
    }
    let cookie = "",
      csrf = "";
    async function call(path, body) {
      const res = await fetch(api + path, {
        headers: {
          "Content-Type": "application/json",
          "X-Desk-Request": "1",
          "X-CSRF-Token": csrf,
          cookie,
        },
        method: body ? "POST" : "GET",
        body: body ? JSON.stringify(body) : undefined,
      });
      cookie = res.headers.get("set-cookie")?.split(";")[0] || cookie;
      const b = await res.json();
      assert.equal(res.status, 200, JSON.stringify(b));
      if (b.data?.csrf) csrf = b.data.csrf;
      return b.data;
    }
    async function push(pkg) {
      await fs.writeFile(path.join(env.DESK_TEST_FEED, "latest.json"), pkg.raw);
      const res = await fetch(api + "hota/push", {
        method: "POST",
        body: pkg.raw,
        headers: { "Content-Type": "application/json" },
      });
      assert.equal(res.status, 204);
    }
    await ready(v);
    const credentials = { username: "update", password: "synthetic-update-73" };
    await call("setup", { ...credentials, display_name: "更新测试" });
    await call("me");
    await call("stations", { callsign: "TEST2A" });
    const linked = await call("updates", {
      task: "pair",
      hub: "https://otahelp.npcteam.com",
      key: "npcpair_isolated-pairing-key",
    });
    assert(linked.paired && linked.push_ready && linked.channel === "beta");
    assert.equal(linked.policy, "manual");
    assert(!JSON.stringify(linked).includes("npcsite_"));
    await push(good);
    const offer = await call("updates");
    assert.equal(offer.latest.version, next);
    assert(!offer.queue);
    await call("updates", { task: "download", sha256: good.meta.sha256 });
    await fs.writeFile(
      path.join(env.DESK_TEST_FEED, "latest.json"),
      broken.raw,
    );
    await call("updates", {
      task: "upgrade",
      sha256: good.meta.sha256,
      confirm: true,
    });
    for (let i = 0; i < 40; i++) {
      if ((await call("updates")).failed === good.meta.sha256) break;
      await wait(120);
    }
    assert.equal((await call("updates")).failed, good.meta.sha256);
    await fs.writeFile(path.join(env.DESK_TEST_FEED, "latest.json"), good.raw);
    await call("updates", {
      task: "upgrade",
      sha256: good.meta.sha256,
      confirm: true,
    });
    await ready(next);
    await call("login", credentials);
    await call("me");
    assert.equal((await call("stations"))[0].callsign, "TEST2A");
    assert((await call("updates")).paired);
    await call("updates", { task: "revert", confirm: true });
    await ready(v);
    await call("login", credentials);
    await call("me");
    await call("updates", {
      task: "settings",
      channel: "beta",
      accept_push: true,
      policy: "auto",
      consent: true,
    });
    const start = logs.length;
    await push(broken);
    await ready(v, start);
    await call("login", credentials);
    await call("me");
    assert.match((await call("updates")).result.message, /回滚/);
    assert.equal((await call("stations"))[0].callsign, "TEST2A");
    assert(!/npc(site|pair)_/.test(logs));
    console.log(
      "PASS " +
        edition +
        " · 一次性对接、双平台签名包、阻止清单变化、手动更新、主动回退、自动更新失败回滚、保留数据和配置",
    );
  } finally {
    if (processHandle && processHandle.exitCode === null) {
      try {
        execFileSync(binary, ["-stop", "-data", data], opts);
      } catch {}
      const timed = setTimeout(() => processHandle.kill(), 6000);
      await closed;
      clearTimeout(timed);
    }
    if (
      path.dirname(tmp) === path.resolve(os.tmpdir()) &&
      path.basename(tmp).startsWith("73desk-cycle-")
    )
      await fs.rm(tmp, {
        force: true,
        recursive: true,
        maxRetries: 6,
        retryDelay: 400,
      });
  }
}
main().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
