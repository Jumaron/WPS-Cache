// Disposable loopback WordPress with the WPS page cache and public sitemap.
// Purge before starting. Use --stop to stop during the first batch.
const assert = require("node:assert/strict");
const { chromium, webkit, firefox } = require("playwright-core");
const site = new URL(process.env.WPSC_TEST_URL);
assert.match(site.href, /^http:\/\/127\.0\.0\.1(:\d+)?\/$/);
const stop = process.argv.includes("--stop");
const devices = ["Mozilla/5.0 (Windows NT 10.0)", "Mozilla/5.0 (iPhone) Mobile", "Mozilla/5.0 (iPad)"];

async function verify(browser) {
  const page = await browser.newPage(process.argv.includes("--phone")
    ? { viewport: { width: 390, height: 844 }, userAgent: devices[1], hasTouch: true } : {});
  const errors = [];
  page.on("pageerror", error => errors.push(error.message));
  await page.route("**/*", route => new URL(route.request().url()).origin === site.origin
    ? route.continue() : route.abort());
  await page.goto(site + "wp-login.php");
  await page.fill("#user_login", process.env.WPSC_TEST_USER);
  await page.fill("#user_pass", process.env.WPSC_TEST_PASSWORD);
  await page.click("#wp-submit");
  await page.waitForURL(site + "wp-admin/**");
  await page.goto(site + "wp-admin/admin.php?page=wps-cache&tab=dashboard");
  const button = page.locator("#wpsc-start-preload");
  const size = Number(await button.getAttribute("data-batch"));
  const workers = Number(await button.getAttribute("data-concurrency"));
  if (process.argv.includes("--lsapi")) assert.equal(workers, 1);
  assert.ok(size > 1);
  let urls, active = 0, peak = 0, batches = 0;
  const processed = [];
  await page.route("**/admin-ajax.php", async route => {
    const body = new URLSearchParams(route.request().postData());
    const action = body.get("action");
    if (!["wpsc_get_preload_urls", "wpsc_process_preload_url"].includes(action)) return route.fallback();
    peak = Math.max(peak, ++active);
    try {
      if (stop && action === "wpsc_process_preload_url" && batches === 0) {
        await page.locator("#wpsc-stop-preload").click();
      }
      const response = await route.fetch({ timeout: 45000 });
      const result = await response.json();
      assert.equal(result.success, true);
      assert.ok(Array.isArray(result.data) && result.data.length);
      if (action === "wpsc_get_preload_urls") {
        urls = result.data;
      } else {
        const batch = body.getAll("urls[]");
        assert.ok(batch.length <= size && batch.length >= result.data.length);
        for (const [i, error] of result.data.entries()) {
          assert.equal(error, "", batch[i] + " " + error);
          processed.push(batch[i]);
        }
        batches++;
      }
      await route.fulfill({ response });
    } catch (error) {
      errors.push(error.message);
      await route.abort();
    } finally {
      active--;
    }
  });
  const start = Date.now();
  await button.click();
  await page.waitForFunction(() => !document.querySelector("#wpsc-start-preload").disabled, null, { timeout: 120000 });
  const status = await page.innerText("#wpsc-preload-status");
  assert.deepEqual(errors, []);
  assert.ok(peak <= workers && batches > 0);
  assert.ok(urls.length > size * workers);
  if (process.env.WPSC_EXPECT_URLS) assert.equal(urls.length, Number(process.env.WPSC_EXPECT_URLS));
  if (stop) {
    assert.match(status, /Stopped after/);
    assert.ok(batches <= workers && processed.length < urls.length);
    console.log(status);
    return;
  }
  assert.match(status, /Preloading complete/);
  assert.equal(await page.innerText("#wpsc-preload-percent"), "100%");
  assert.deepEqual(processed.sort(), urls.sort());
  assert.ok(batches < urls.length);
  console.log(urls.length, "URLs,", batches, "batches, peak", peak, Date.now() - start, "ms including button reset");
  let hits = 0, protectedPages = 0;
  for (const url of urls) {
    assert.equal(new URL(url).origin, site.origin);
    for (const agent of devices) {
      const response = await fetch(url, { redirect: "error", headers: { "User-Agent": agent, "Accept-Encoding": "identity" } });
      assert.equal(response.status, 200);
      const html = await response.text();
      // Public archives can contain the form too. Only the single post bypasses caching.
      if (new URL(url).pathname === process.env.WPSC_PROTECTED_PATH) {
        assert.ok(html.includes('name="post_password"'));
        assert.notEqual(response.headers.get("x-wps-cache"), "HIT");
        protectedPages++;
        continue;
      }
      assert.equal(response.headers.get("x-wps-cache"), "HIT", agent + " " + url);
      assert.ok(html.includes("</html>") && !html.includes('id="wpadminbar"'));
      hits++;
    }
  }
  console.log(hits, "anonymous HITs,", protectedPages, "password form bypasses");
}

(async () => {
  const browser = await ({ chromium, webkit, firefox })[process.env.WPSC_BROWSER || "chromium"].launch();
  try {
    await verify(browser);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
