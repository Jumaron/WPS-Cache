// Browser smoke test for a local WordPress installation. No settings are submitted.
const assert = require("node:assert/strict");
const playwright = require("playwright-core");

const engine = process.argv[2] || "chromium";
// Pass --locked for a site running the separate Redis Object Cache plugin.
// Add Cache Enabler as well for the fully read-only Cache tab.
// For either suite, enable both its page and object cache on the local site.
const suite = process.argv.includes("--w3-locked") ? "W3 Total Cache"
  : process.argv.includes("--litespeed-locked") ? "LiteSpeed Cache" : null;
const bothLocked = !!suite || process.argv.includes("--both-locked");
const locked = bothLocked || process.argv.includes("--locked");
// Cache Enabler alone should leave both internal object-cache choices usable.
const pageLocked = bothLocked || process.argv.includes("--page-locked");
const site = new URL(process.env.WPSC_TEST_URL);
const widths = [320, 360, 390, 540, 600, 768, 820, 961, 1080, 1100, 1200, 1280, 1440, 1920];
assert.ok(["chromium", "firefox", "webkit"].includes(engine));
assert.ok(["127.0.0.1", "localhost", "[::1]"].includes(site.hostname), "Use a loopback test site");
assert.ok(process.env.WPSC_TEST_USER && process.env.WPSC_TEST_PASSWORD, "Set the WordPress test credentials");
if (!site.pathname.endsWith("/")) site.pathname += "/";

async function check(browser) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await context.newPage();
  const errors = [];
  page.on("pageerror", error => errors.push(error.message));
  page.on("response", response => {
    if (response.status() >= 400 && response.url().includes("/WPS-Cache/assets/")) {
      errors.push(new URL(response.url()).pathname);
    }
  });
  await context.route("**/*", route => {
    const url = new URL(route.request().url());
    return url.origin === site.origin ? route.continue() : route.abort();
  });
  await page.goto(new URL("wp-login.php", site).href);
  await page.fill("#user_login", process.env.WPSC_TEST_USER);
  await page.fill("#user_pass", process.env.WPSC_TEST_PASSWORD);
  await page.click("#wp-submit");
  await page.waitForURL("**/wp-admin/**");
  assert.equal(await page.locator('[src*="/WPS-Cache/assets/"],[href*="/WPS-Cache/assets/"]').count(), 0);
  assert.equal(await page.locator("html").getAttribute("data-wpsc-theme"), null);

  const admin = new URL("wp-admin/admin.php?page=wps-cache", site);
  await page.emulateMedia({ colorScheme: "dark" });
  await page.goto(admin.href);
  const theme = page.getByRole("switch", { name: "Dark mode", exact: true });
  const checkTheme = async dark => {
    assert.equal(await theme.getAttribute("aria-checked"), String(dark));
    assert.equal(await page.locator("html").getAttribute("data-wpsc-theme"), dark ? "dark" : "light");
    assert.equal(await page.locator(".wpsc-wrap").evaluate(node => getComputedStyle(node).colorScheme), dark ? "dark" : "light");
  };
  await checkTheme(true);
  await theme.press("Space");
  await checkTheme(false);
  await page.reload();
  await checkTheme(false);
  await page.setViewportSize({ width: 390, height: 844 });
  await theme.click();
  await page.emulateMedia({ colorScheme: "light" });
  await checkTheme(true);
  const tabs = await page.locator("#wpsc-nav a").evaluateAll(links => links.map(link => link.href));
  assert.equal(tabs.length, 12);
  for (const url of tabs) {
    const response = await page.goto(url);
    assert.equal(response.status(), 200);
    await page.waitForSelector(".wpsc-main h1");
    await checkTheme(true);
    if (locked && await page.locator(".wpsc-object, #wpsc-object-cache").count()) {
      assert.ok((await page.innerText(".wpsc-object-lock")).includes(suite || "Redis Object Cache"));
      assert.equal(await page.locator('a[href*="wpsc_install_object_cache"], a[href*="wpsc_remove_object_cache"]').count(), 0);
    }
    const duplicates = await page.locator(".wpsc-wrap [id]").evaluateAll(elements => {
      const ids = elements.map(node => node.id);
      return ids.filter((id, i) => ids.indexOf(id) !== i);
    });
    assert.deepEqual(duplicates, [], url);
    for (const width of widths) {
      await page.setViewportSize({ width, height: 800 });
      for (const dark of [true, false]) {
        const layout = await page.evaluate(() => {
          const visible = [...document.querySelectorAll(".wpsc-theme")].filter(button => button.offsetWidth);
          const locks = [...document.querySelectorAll(".wpsc-lock-badge")].filter(badge => badge.offsetWidth);
          const luminance = color => color.match(/\d+/g).slice(0, 3).map(n => n / 255)
            .reduce((sum, v, i) => sum + [0.2126, 0.7152, 0.0722][i] *
              (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4), 0);
          const state = {
            overflow: document.documentElement.scrollWidth > innerWidth,
            readable: locks.every(badge => {
              const style = getComputedStyle(badge);
              const fg = luminance(style.color);
              const bg = luminance(style.backgroundColor);
              return badge.querySelector("svg") && badge.offsetHeight <= 30 && badge.scrollWidth <= badge.clientWidth + 1
                && (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05) >= 4.5;
            }),
            sidebar: !!document.querySelector("#wpsc-sidebar").offsetWidth,
            menu: !!document.querySelector(".wpsc-menu-toggle").offsetWidth,
            switches: visible.length,
            dark: visible[0]?.getAttribute("aria-checked") === "true",
          };
          visible[0]?.click();
          return state;
        });
        assert.deepEqual(layout, { overflow: false, readable: true, sidebar: width > 1080, menu: width <= 1080, switches: 1, dark }, url + " at " + width);
      }
    }
  }

  for (const [width, height] of [[320, 568], [844, 390]]) {
    await page.setViewportSize({ width, height });
    await page.goto(admin.href);
    await page.locator(".wpsc-menu-toggle").click();
    await page.locator("#wpsc-nav a").last().click({ timeout: 5000 });
    await page.waitForSelector("#wpsc-diagnostics");
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.click(".wpsc-menu-toggle");
  await page.fill("#wpsc-search", "memcached");
  await page.click("#wpsc-nav a:visible");
  if (pageLocked) {
    await page.waitForSelector(".wpsc-feature-lock");
    assert.ok((await page.innerText(".wpsc-feature-lock")).includes(suite || "Cache Enabler"));
    assert.equal(await page.locator("#wpsc_html_cache, #wpsc_cache_lifetime, #wpsc_preload_source").count(), 0);
    if (!locked) {
      assert.equal(await page.locator(".wpsc-object-lock").count(), 0);
      assert.equal(await page.isEnabled("#wpsc_redis_cache"), true);
      assert.equal(await page.isEnabled("#wpsc_memcached_cache"), true);
      assert.equal(await page.isEnabled(".wpsc-settings button[type=submit]"), true);
    }
  }
  if (locked) {
    await page.waitForSelector("#wpsc-object-cache .wpsc-object-lock");
    assert.equal(await page.locator('[name^="wpsc_settings[redis_"], [name^="wpsc_settings[memcached_"]').count(), 0);
    if (bothLocked) {
      assert.equal(await page.locator(".wpsc-settings").count(), 0);
    } else {
      assert.equal(await page.isEnabled("#wpsc_html_cache"), true);
      assert.equal(await page.isEnabled("#wpsc_cache_lifetime"), true);
      assert.equal(await page.isEnabled(".wpsc-settings button[type=submit]"), true);
    }
    if (!suite) assert.match(await page.getAttribute(".wpsc-object-lock a", "href"), /page=redis-cache$/);
    await page.goto(admin.href);
    await page.waitForSelector(".wpsc-object .wpsc-object-lock");
    assert.equal(await page.locator(".wpsc-object a").count(), suite ? 0 : 1);
    if (bothLocked) {
      assert.ok((await page.innerText(".wpsc-overview")).includes(suite || "Cache Enabler"));
      assert.equal(await page.locator(".wpsc-overview .wpsc-lock-badge").count(), 1);
      assert.equal(await page.locator("#wpsc-start-preload").count(), 0);
    }
    assert.deepEqual(errors, []);
    console.log(engine, browser.version(), tabs.length * widths.length * 2, suite || "Redis Object Cache", "theme layouts and locks passed");
    return;
  }
  await page.waitForSelector("#wpsc_redis_cache");
  await page.waitForLoadState("domcontentloaded");
  await page.check("#wpsc_redis_cache");
  await page.check("#wpsc_memcached_cache");
  await theme.click();
  await checkTheme(false);
  assert.equal(await page.locator(".wpsc-settings.is-dirty").count(), 1);
  assert.equal(await page.isChecked("#wpsc_redis_cache"), false);
  assert.equal(await page.isVisible("#wpsc_redis_port"), false);
  assert.equal(await page.isVisible("#wpsc_memcached_port"), true);
  if (await page.isVisible(".wpsc-settings [type=reset]")) {
    await page.click(".wpsc-settings [type=reset]");
    await page.waitForSelector(".wpsc-settings.is-dirty", { state: "detached" });
  }

  // Model a fast user changing both native inputs before deferred JS runs.
  await page.addInitScript(() => document.addEventListener("readystatechange", () => {
    if (document.readyState !== "interactive") return;
    const redis = document.querySelector("#wpsc_redis_cache");
    const memcached = document.querySelector("#wpsc_memcached_cache");
    if (!redis || !memcached) return;
    redis.checked = memcached.checked = true;
    memcached.focus();
  }));
  await page.goto(admin.href + "&tab=cache");
  assert.equal(await page.isChecked("#wpsc_redis_cache"), false);
  assert.equal(await page.isChecked("#wpsc_memcached_cache"), true);
  assert.equal(await page.isVisible("#wpsc_redis_port"), false);
  assert.equal(await page.isVisible("#wpsc_memcached_port"), true);
  await page.goto(admin.href + "&tab=cdn");
  await page.check("#wpsc_cdn_enable");
  await page.fill("#wpsc_cdn_url", "invalid");
  await page.uncheck("#wpsc_cdn_enable");
  assert.ok(await page.locator(".wpsc-settings").evaluate(form => form.checkValidity()));
  await page.check("#wpsc_cdn_enable");
  assert.ok(await page.locator("#wpsc_cdn_url").evaluate(field => !field.validity.valid));
  assert.deepEqual(errors, []);
  console.log(engine, browser.version(), tabs.length * widths.length * 2, "layouts in both themes and form checks passed");
}

(async () => {
  const browser = await playwright[engine].launch({ executablePath: process.env.WPSC_TEST_BROWSER_PATH });
  try {
    await check(browser);
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
