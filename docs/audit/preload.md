# OpenLiteSpeed preload verification for 0.4.0-dev.14

## What changed

With dev.13, the dashboard submitted one authenticated WordPress request per
URL. Each request waited for a separate anonymous HTTP GET for each device
variant. The previous [function audit](function-verification.md) observed
17 failures in 38 URLs. A fresh reproduction on the same worker limits lost
one mobile request to a timeout. The server logged ten busy PHP children.
Limiting dashboard concurrency alone still produced failures in repeated
tests.

On LiteSpeed, the dashboard now runs a single batch at a time even with the
saved parallel request setting at 10. Other servers retain the chosen limit.
Each batch handles at most eight URLs and checks a one-second time budget
between pages. A slow page can exceed that target. The browser continues
with any unprocessed URLs and stops after active work if requested.

Same-origin sitemap reads and anonymous page requests use the WordPress HTTP
API. When available, cURL reuses connections within each client. During a
diagnostic run all five sitemap documents used the same TCP connection, and
the first eight pages shared another. A LiteSpeed cURL timeout can trigger
one retry using the remainder of the original request budget. HTTP error
responses, redirects and certificate errors don't trigger that retry.

An additional bottleneck appeared during Memcached preloads. On this local
host, 30 binary multi-key reads took 1.278 seconds with the default socket
setting and 0.0017 seconds with TCP_NODELAY. Enabling this on WPS Memcached
clients reduced a shared-cache dashboard run from 17.87 to 3.25 seconds in
the instrumented comparison. The instrumentation was removed before release
testing.

Unpacking two ZIPs over the same files also reproduced a stale compressed
dashboard script. The archive had given all files the same modification
time. The builder now derives static asset times from their contents. Both
identity and compressed responses delivered the updated script. The ZIP
remains reproducible.

## Local installation

WordPress 7.2, OpenLiteSpeed 1.9.6, PHP 8.4.29, MariaDB 11.4, Redis 8.12.2
and Memcached 1.6.47 ran in a disposable loopback installation. Both services
ran throughout. Only one object-cache drop-in was enabled at a time.
OpenLiteSpeed kept eight web workers and ten PHP children. The main and
virtual host configuration hashes were unchanged. The final ZIP was installed
through WP-CLI. All 135 installed files matched the package.

## Cold dashboard runs on the final ZIP

| Browser and cache mode | Object cache | Source | URLs | Warm batches | Elapsed |
| --- | --- | --- | ---: | ---: | ---: |
| Chromium, phone, shared HTML | Memcached | Sitemap | 38 | 5 | 3.06 s |
| WebKit, phone, separate tablet HTML | Redis | Sitemap and database | 38 | 5 | 5.30 s |
| Chromium, desktop, separate mobile HTML | Off | Sitemap | 38 | 5 | 4.06 s |

With LiteSpeed Cache managing only the Memcached object cache, WPS
preloading remained available. A phone run took 4.37 seconds for 38 URLs
in five batches, with 111 public hits and three expected bypasses.

Each time includes discovery and the 1.5-second button reset. Four earlier
cold runs of the batch implementation also finished 38 URLs in five batches
without restarting the server between runs. Timings are local observations
on seeded content, not production throughput estimates.

After each full final run a separate anonymous client requested every URL with
desktop, phone and tablet user agents. Each run returned 111 WPS cache
hits across the 37 public pages. The password-protected post remained
uncached for all three clients. The number of stored files depends on
whether devices share HTML. A successful GET alone does not guarantee
cache storage.

Stop finished the active eight URLs and sent no more batches. Invalid
nonces returned HTTP 403. An external URL mixed into a batch and a nine-URL
batch both returned HTTP 400. Excluded login and preview URLs made no
requests. A missing page reported desktop and mobile 404s independently.
The legacy single-URL request still worked.

## Background and integration checks

- Two HTTP visits to wp-cron.php ran a due daily event and its continuation
  with Memcached enabled. After 25 of 38 URLs, WordPress scheduled the
  second batch. The remaining 13 completed, both queue options were removed,
  the completion time advanced, and 74 HTML files were present.
- WP-CLI requested all 114 variants in tablet mode with Redis, producing 111
  public HTML files. Database-only discovery found 35 URLs and warmed all
  70 desktop and mobile variants. Password-protected posts were excluded
  from database discovery.
- LiteSpeed Cache 7.9.6 with native page caching enabled served a miss
  followed by hits. WPS hid the preload button, paused scheduling, refused
  WP-CLI preload, and returned HTTP 409 for discovery and warming. The
  native cache also handled the settings-change invalidation regression.
- The 69 WordPress HTTP checks, 11 runtime adapter checks, 67 Memcached
  and 69 Redis cross-request checks passed. The PHP suite passed 313 tests
  per run in the default, GD-enabled and cURL-enabled configurations.
  PHPStan, lint, JavaScript syntax and all six JavaScript suites passed.

## Repeat the browser check

On a disposable loopback installation, enable WPS page caching, choose a
source with more than eight canonical URLs, and purge the page cache.
Set WPSC_TEST_URL to the HTTP root on 127.0.0.1 with the local port.
Provide WPSC_TEST_USER and WPSC_TEST_PASSWORD for a disposable administrator
and make playwright-core available to Node. Set WPSC_PROTECTED_PATH to the
password-protected post's path if it appears in the sitemap. WPSC_EXPECT_URLS
optionally asserts the discovered count.

```sh
node tests/WordPress/preload.cjs --lsapi
node tests/WordPress/preload.cjs --lsapi --phone
node tests/WordPress/preload.cjs --lsapi --stop
```

Purge between cold runs. The test assumes a public, cacheable site apart
from the declared protected post. Phone mode emulates a phone viewport,
touch input and user agent. The lab excluded external services such as
QUIC.cloud, and WordPress update checks were blocked. OpenLiteSpeed still
logged occasional PHP child-limit warnings during browser testing. There
were no failed page warms in the final dashboard runs. The plugin requires
a working WordPress loopback path and enough capacity to serve a guest
request while WordPress is running.
