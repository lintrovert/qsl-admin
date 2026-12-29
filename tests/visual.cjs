const { test, assert, wait } = require("./browser.cjs");
test(async ({ page, base, snap }) => {
  const p = await page(1440, 960);
  await p.getByText("用户登录").waitFor();
  await snap(p, "login");
  await p.getByLabel("登录名").fill("demo");
  await p
    .locator('input[autocomplete="current-password"]')
    .fill("73Desk-demo!");
  await p.getByRole("button", { name: "登录", exact: true }).click();
  await p.locator(".recent tbody").waitFor();
  await snap(p, "home");
  for (const [route, match] of [
    ["cards", ".table-wrap"],
    ["scan", ".dropzone"],
    ["models", ".provider-list"],
    ["settings", ".settings-content"],
    ["reference", ".directory"],
    ["updates", ".settings-content"],
  ]) {
    await p.goto(base + "#" + route);
    await p.locator(match).first().waitFor();
    await snap(p, route);
  }
  const m = await page(390, 844);
  await m.getByText("用户登录").waitFor();
  await snap(m, "login-phone");
  await m.getByLabel("登录名").fill("demo");
  await m
    .locator('input[autocomplete="current-password"]')
    .fill("73Desk-demo!");
  await m.getByRole("button", { name: "登录", exact: true }).click();
  await m.locator(".recent tbody").waitFor();
  await snap(m, "home-phone");
  for (const [route, match] of [
    ["cards", ".table-wrap"],
    ["scan", ".dropzone"],
    ["models", ".provider-list"],
    ["settings", ".settings-content"],
    ["agent", ".compose"],
    ["reference", ".directory"],
    ["updates", ".settings-content"],
  ]) {
    await m.goto(base + "#" + route);
    await m.locator(match).first().waitFor();
    await snap(m, route + "-phone");
  }
}, true).catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
