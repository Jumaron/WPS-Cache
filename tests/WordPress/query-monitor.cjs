// Disposable English WordPress, Query Monitor 4 and a WPS object cache.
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
  const backend = process.argv[2];
  assert.ok(["Redis", "Memcached"].includes(backend));
  await page.goto(site + "wp-admin/admin.php?page=wps-cache");
  const card = page.locator(".wpsc-object");
  const counts = await card.locator(".wpsc-object-stats dd").allTextContents();
  assert.equal(counts.length, 4);
  const [ratio, remote, local, misses] = counts.map(value => parseFloat(value.replaceAll(",", "")));
  assert.ok(remote > 0 && local > 0 && misses >= 0);
  assert.ok(Math.abs((remote + local) * 100 / (remote + local + misses) - ratio) < 0.006);
  const text = await card.innerText();
  assert.ok(text.includes(backend + " hits") && text.includes("Server-wide hit rate"));
  await page.locator(".wpsc-theme:visible").first().click();
  await page.setViewportSize({ width: 375, height: 812 });
  assert.ok(await card.evaluate(node => node.scrollWidth <= node.clientWidth));
  await page.setViewportSize({ width: 1360, height: 900 });

  const media = site + "wp-admin/upload.php" + (process.argv.includes("--list") ? "?mode=list" : "");
  for (let i = 0; i < 2; i++) {
    await page.goto(media);
    assert.ok(page.url().startsWith(site + "wp-admin/upload.php"));
    console.log("Media Library", await page.locator("#wp-admin-bar-query-monitor > a").innerText());
  }
  await page.locator("#wp-admin-bar-query-monitor > a").click();
  const panel = page.locator("#query-monitor-container");
  await page.waitForFunction(() => document.querySelector("#query-monitor-container")
    ?.shadowRoot?.textContent.includes("Persistent object cache in use"));
  const summary = await panel.evaluate(node => node.shadowRoot.textContent.split("Object Cache").pop().split("Opcode Cache")[0]);
  assert.match(summary, /[\d,]+ hits, [\d,]+ misses/);
  assert.ok(!summary.includes("No stats available"));
  console.log(backend, "dashboard", counts, "Query Monitor", summary);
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
