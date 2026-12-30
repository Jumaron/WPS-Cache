// Compare signed-in Media Library or article loads on a disposable loopback installation.
const assert = require("node:assert/strict");
const { chromium } = require("playwright-core");
const site = process.env.WPSC_TEST_URL;
assert.match(site, /^http:\/\/127\.0\.0\.1(:\d+)?$/);
assert.ok(process.env.WPSC_TEST_USER && process.env.WPSC_TEST_PASSWORD);

async function measure(browser) {
  const article = process.argv.includes("--article");
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
  await page.goto(site + "/wp-login.php");
  await page.fill("#user_login", process.env.WPSC_TEST_USER);
  await page.fill("#user_pass", process.env.WPSC_TEST_PASSWORD);
  await page.click("#wp-submit");
  await page.waitForURL(site + "/wp-admin/**");
  for (let i = -3; i < 15; i++) {
    const response = await page.goto(site + (article ? "/cache-article-01/" : "/wp-admin/upload.php?mode=list"));
    assert.equal(response.status(), 200);
    await page.locator("#wp-admin-bar-query-monitor > a").waitFor();
    await page.waitForFunction(() => performance.getEntriesByType("navigation")[0].loadEventEnd > 0);
    const sample = await page.evaluate(isArticle => {
      const nav = performance.getEntriesByType("navigation")[0];
      return {
        load_ms: Math.round(nav.loadEventEnd * 10) / 10,
        response_end_ms: Math.round(nav.responseEnd * 10) / 10,
        queries: QueryMonitorData.data.db_queries.data.total_qs,
        items: isArticle ? Number(document.body.innerText.includes("Article 01")) : document.querySelectorAll("#the-list tr").length,
      };
    }, article);
    assert.equal(sample.items, article ? 1 : Number(process.env.WPSC_EXPECT_ITEMS || 13));
    if (i >= 0) console.log(JSON.stringify(sample));
  }
}

(async () => {
  const browser = await chromium.launch({
    args: ["--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1", "--no-proxy-server"],
  });
  try {
    await measure(browser);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
