// 构建变体由 Go 源码确定，输出目录按发行标识隔离，不打包运行数据。
import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { createHash } from "node:crypto";
import path from "node:path";
import fs from "node:fs";
const root = fileURLToPath(new URL("../", import.meta.url));
const web = path.join(root, "web"),
  server = path.join(root, "server");
const edition = fs
  .readFileSync(path.join(server, "edition.go"), "utf8")
  .match(/const edition = "([a-z]+)"/)?.[1];
const version = fs
  .readFileSync(path.join(server, "main.go"), "utf8")
  .match(/const version = "([0-9a-z.-]+)"/)?.[1];
if (!edition || !version) throw Error("无法识别发行标识或版本号");
const out = path.join(root, "release", edition);
const run = (exe, args, cwd, extra = {}) =>
  execFileSync(exe, args, {
    cwd,
    stdio: "inherit",
    windowsHide: true,
    env: { ...process.env, ...extra },
  });
run(process.execPath, ["node_modules/vue-tsc/bin/vue-tsc.js", "--noEmit"], web);
run(process.execPath, ["node_modules/vite/bin/vite.js", "build"], web);
const sums = [];
for (const target of process.argv.includes("--host")
  ? [process.platform === "win32" ? "windows" : "linux"]
  : ["windows", "linux"]) {
  const platform = target + "-amd64",
    dest = path.join(out, platform);
  fs.mkdirSync(dest, { recursive: true });
  const file = target === "windows" ? "73desk.exe" : "73desk";
  run(
    "go",
    [
      "build",
      "-trimpath",
      "-buildvcs=false",
      "-ldflags",
      "-s -w",
      "-o",
      path.join(dest, file),
      ".",
    ],
    server,
    { GOOS: target, GOARCH: "amd64", CGO_ENABLED: "0" },
  );
  const bytes = fs.readFileSync(path.join(dest, file));
  if (
    !bytes.includes(
      Buffer.from(
        "73desk-go/v1/" + edition + "/" + version + "/" + platform + "/end",
      ),
    )
  )
    throw Error("发行标记校验失败");
  if (target === "windows")
    for (const n of ["start-73desk.cmd", "start-demo.cmd", "stop-73desk.cmd"])
      fs.copyFileSync(path.join(root, n), path.join(dest, n));
  for (const file of ["README.md", "TODO.md", "docs", "NOTICES.txt"]) {
    const src = path.join(root, file);
    if (fs.existsSync(src))
      fs.cpSync(src, path.join(dest, file), { recursive: true });
  }
  sums.push(
    createHash("sha256").update(bytes).digest("hex") +
      "  " +
      platform +
      "/" +
      file,
  );
}
fs.writeFileSync(path.join(out, "SHA256SUMS"), sums.join("\n") + "\n");
console.log("73Desk", version, edition, out);
