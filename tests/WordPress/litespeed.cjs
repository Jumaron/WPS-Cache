// Disposable WordPress only. Toggle native emoji in WPS Cache, then restore it.
// Use a default theme with WordPress emoji support and LiteSpeed page caching.
const assert = require("node:assert/strict");
const { chromium } = require("playwright-core");
const site = new URL(process.env.WPSC_TEST_URL);
assert.match(site.href, /^http:\/\/127\.0\.0\.1(:\d+)?\/$/);
assert.ok(process.env.WPSC_TEST_USER && process.env.WPSC_TEST_PASSWORD);

async function verify(browser) {
  const page = await browser.newPage();
  await page.route("**/*", route => new URL(route.request().url()).origin === site.origin
    ? route.continue() : route.abort());
  await page.goto(site + "wp-login.php");
  await page.fill("#user_login", process.env.WPSC_TEST_USER);
  await page.fill("#user_pass", process.env.WPSC_TEST_PASSWORD);
  await page.click("#wp-submit");
  await page.waitForURL(site + "wp-admin/**");
  const url = site + "wp-admin/admin.php?page=wps-cache&tab=tweaks";
  await page.goto(url);
  const option = page.locator("#wpsc_bloat_disable_emojis");
  const initial = await option.isChecked();
  const save = async disabled => {
    await option.setChecked(disabled);
    await Promise.all([
      page.waitForNavigation(),
      page.locator(".wpsc-settings button[type=submit]").click(),
    ]);
    assert.equal(await option.isChecked(), disabled);
  };
  // No admin cookies. Only anonymous requests should reuse this HTML.
  const guest = async (disabled, expected) => {
    // Let OpenLiteSpeed finish publishing a streamed page before checking reuse.
    if (expected === "hit") await new Promise(resolve => setTimeout(resolve, 250));
    const response = await fetch(site, { redirect: "error", headers: { "Accept-Encoding": "identity" } });
    assert.equal(response.status, 200);
    assert.equal(response.headers.get("x-wps-cache"), null);
    const status = response.headers.get("x-litespeed-cache");
    assert.ok(["hit", "miss"].includes(status), "No native LiteSpeed cache response");
    if (expected) assert.equal(status, expected);
    const body = await response.text();
    assert.equal(body.includes("wp-emoji-settings"), !disabled, "Stale emoji markup");
    return body;
  };
  await guest(initial);
  await guest(initial, "hit");
  try {
    await save(!initial);
    const fresh = await guest(!initial, "miss");
    assert.equal(await guest(!initial, "hit"), fresh);
  } finally {
    await page.goto(url);
    if (await option.isChecked() !== initial) await save(initial);
  }
  const restored = await guest(initial, "miss");
  assert.equal(await guest(initial, "hit"), restored);
  console.log("LiteSpeed served updated HTML on both saves and reused each fresh page.");
}

(async () => {
  const browser = await chromium.launch();
  try {
    await verify(browser);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
