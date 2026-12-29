# WPS Cache admin verification

See [0.4.0-dev.3 verification](audit/verification.md) for the latest browser, WordPress and performance results. The following measurements refer to the earlier redesign.

The 0.4.0-dev.2 redesign was tested in a local WordPress 7.2 installation and a separate two-site WordPress network. Both used Apache 2.4.58, PHP 8.3.36 with OPcache and MariaDB 10.4.32 on Windows. The single site used the Ipsum theme, post-name permalinks, 34 published posts including a password-protected fixture, and a sample image. The test servers listened on loopback. Outbound WordPress HTTP requests were restricted.

## Browser checks

The [browser smoke test](../tests/WordPress/admin.cjs) signs in, checks that the main WordPress dashboard loads no WPS Cache screen assets, then visits all 12 plugin screens. It checks unique element IDs, page width, desktop and mobile navigation, the last menu item on short screens, search, mutually exclusive object cache switches, reset and validation of hidden fields. It makes no settings submissions.

Each engine checks 14 widths from 320 to 1920 pixels. Chromium, Firefox and WebKit give a total of 504 screen and width combinations. Additional touch tests used phone and tablet emulation in portrait and landscape. No physical device or mobile network measurements were made.

### Running the smoke test

Use a local WordPress site with the plugin active, the standard WordPress login, and a test administrator. Install `playwright-core` and its matching test browsers as development tools. Node must be able to resolve the package from the project or through `NODE_PATH`. The plugin ZIP contains no browser dependencies.

Set `WPSC_TEST_URL` to the loopback site URL, `WPSC_TEST_USER` to the test account and `WPSC_TEST_PASSWORD` through the local environment. For a separately installed Playwright browser, `WPSC_TEST_BROWSER_PATH` can point to its executable for the corresponding invocation.

```sh
node tests/WordPress/admin.cjs chromium
node tests/WordPress/admin.cjs firefox
node tests/WordPress/admin.cjs webkit
```

## Additional checks on disposable data

- Changed, submitted and restored one setting on each of the 11 editable screens. Checked valid saves, invalid CDN configuration, nested integration switches, password visibility and failed object cache setup with a missing client.
- Verified that dashboard shortcuts reached their controls. Canceled and confirmed a full purge, purged one URL, preloaded 37 URLs, refreshed the counters and ran the local monitoring check.
- Disabled automatic cron spawning for repeatability. Ran the scheduled preload hook through WP-CLI, checked the saved cursor at 25 URLs, then ran the batch hook and confirmed the queue cleared and the completion time was recorded.
- Compared settings before and after the Safe preset, rollback and JSON import. Compared the settings objects because the export timestamps change.
- Selected only expired transients for cleanup. The expired fixture was deleted and the live fixture remained. Bulk image optimization reduced a test PNG from 216,683 to 91,020 bytes. Restoring it reproduced the original bytes exactly.
- Enabled a shared multisite profile, opened the site and subsite admin screens and switched back to per-site settings.
- Ran the [WordPress HTTP tests](WORDPRESS_TESTS.md) with REST caching enabled. All 52 checks passed. The separate REST purge test removed 100 entries in three queries.
- Ran the plugin unit suite, PHP lint, PHPStan level 5 and Node syntax checks. The ZIP checksum and all 123 installed plugin files were compared against the package on both installations.

The local run covered unavailable integration states. Live Redis, Memcached, CDN, reverse proxy, offload, AI and PageSpeed services were outside this test environment.

## Local measurements

These are two runs of the final package in headless Chromium 147, with one warmup and seven measured navigations per screen in each run. Each pair of times gives the first and second medians in milliseconds, including WordPress itself. The test used the same Windows host for the browser, database and server with no network or CPU throttling. The 390 px viewport used touch emulation. The layouts were also checked in Chromium 161, WebKit 27.2 and Firefox 162.

| Screen | Width | First contentful paint (ms) | Load event end (ms) | Compressed plugin assets |
| --- | ---: | ---: | ---: | ---: |
| Dashboard | 1440 px | 172 / 176 | 251 / 257 | 11,776 bytes |
| Dashboard | 390 px | 152 / 180 | 243 / 276 | 11,776 bytes |
| Cache | 1440 px | 164 / 172 | 252 / 265 | 9,760 bytes |
| Cache | 390 px | 164 / 164 | 243 / 269 | 9,760 bytes |

Plugin size is the sum of Resource Timing `encodedBodySize` for files under the plugin assets directory. The dashboard loads two stylesheets, two deferred scripts and one SVG. The regular WordPress dashboard loaded zero of these files and reached the load event in a median 316 ms in the second run. Host load varied over the session, so these measurements describe the local test site only.

A separate warm-cache check made 10 passes over 32 test articles for each of the desktop and mobile user agents. All 640 responses had HTTP 200, gzip content, the correct article heading and a cache hit. The traffic was synthetic and is reflected in the dashboard screenshots.
