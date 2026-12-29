// 将站内同一枚矢量标记输出为浏览器和主屏幕图标。无需网络请求。
const fs = require("node:fs/promises"),
  path = require("node:path");
const root = path.resolve(__dirname, "../web");
const { chromium } = require(require.resolve("playwright", { paths: [root] }));
async function main() {
  const source = await fs.readFile(path.join(root, "src/Brand.vue"), "utf8");
  const svg = source.match(/<svg[\s\S]*?<\/svg>/)?.[0];
  if (!svg) throw Error("站点标记不存在");
  const mark = svg.replace("<svg", '<svg xmlns="http://www.w3.org/2000/svg"');
  await fs.writeFile(path.join(root, "public/73desk.svg"), mark + "\n");
  const browser = await chromium.launch({
    headless: true,
    ...(process.env.DESK_CHROME
      ? { executablePath: process.env.DESK_CHROME }
      : {}),
  });
  try {
    const p = await browser.newPage({ viewport: { width: 512, height: 512 } });
    for (const [name, size, mask] of [
      ["apple-touch-icon.png", 180, true],
      ["icons/73desk-192.png", 192, false],
      ["icons/73desk-512.png", 512, false],
      ["icons/73desk-maskable.png", 512, true],
    ]) {
      const background = mask ? "#ef6837" : "transparent";
      await p.setContent(
        "<style>body{margin:0;background:" +
          background +
          "}main{width:" +
          size +
          "px;height:" +
          size +
          "px;display:grid;place-items:center}svg{width:" +
          (mask ? "84%" : "100%") +
          ";height:auto}</style><main>" +
          mark +
          "</main>",
      );
      await p
        .locator("main")
        .screenshot({
          path: path.join(root, "public", name),
          omitBackground: !mask,
        });
    }
  } finally {
    await browser.close();
  }
}
main().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
