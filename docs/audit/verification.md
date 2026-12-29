# Verification of WPS-Cache 0.4.0-dev.3

[Feature review](README.md) · [Function index](functions.md) · [Staging checks](../STAGING.md)

## Environment and package

Two disposable loopback installations ran WordPress 7.2, Apache 2.4.58, PHP 8.3.36 with OPcache and MariaDB 10.4.32 on Windows. The single site used the Ipsum theme, post-name permalinks, 32 numbered test articles, a password-protected post and sample media. The second installation was a two-site subdirectory network. Outbound WordPress requests were restricted. The page cache used a one-hour lifetime, separate desktop and mobile HTML, query variants and metrics. The anonymous REST cache was enabled for its tests.

The build contains 131 files and is 264,461 bytes. All files and the SHA-256 checksum were compared with the installed copies. The build checksum is `f3bd581921055976c62ac68e341f8f7a385a96fa0509633f6af0313f6404a9c4`.

## Correctness

- 284 PHP tests passed in both the basic CLI environment and the local environment with GD. PHP lint, PHPStan level 5, JavaScript syntax, five Node test files and whitespace checks passed.
- Real WordPress passed 63 HTTP, 21 taxonomy, 20 maintenance, 26 attachment and seven multisite checks. Attachments included actual GD conversion, format negotiation, stale metadata checks, restoration and removal. Maintenance used isolated table copies.
- Seven purges of 100 distinct REST responses each removed both data and timeout records with three data statements per purge. Five runs used three SQL statements total. Two included a fourth statement, a WordPress lookup of table metadata. The median was 7.744 ms including the extra lookups.
- The private template test used two subscribers and an additional login for one account. Each session had its own miss and hit, retained private no-store headers and bypassed on query strings. Guests received separate HTML. A targeted purge cleared the matching private and public entries.
- Network settings were copied, enabled and disabled. Repeated main and store requests returned the right site before, during and after sharing. With both homepages warm, WP-CLI returned plugin status and the correct subsite name and executed a purge. The early reader and the per-site reader both exclude commands and background jobs.
- A scheduled sweep expired an aged fixture and kept a fresh entry. The scheduled warmup finished in two batches and removed the queue and cursor. The browser could stop both manual jobs, cancel or confirm a purge, warm 37 URLs, refresh statistics and run a local HTTP lab test. On the packaged build WP-CLI reported 74 successful device requests for 37 URLs.
- The upgrade test refreshed owned drop-ins on both installations. The uninstall exercise on the single site used WordPress core's uninstall routine, kept source files in place, removed plugin state and a seeded REST response, and preserved an unrelated transient. Fresh activation restored defaults, scheduling and the page drop-in. The 63 HTTP checks passed again after restoring the test settings.

## Browser checks

The [smoke test](../../tests/WordPress/admin.cjs) covered 12 screens at 14 widths from 320 to 1920 pixels on Chromium 161, Firefox 162 and WebKit 27.2. All 504 layouts passed. Tests included duplicate IDs, short menus, search controls, mutually exclusive switches including input before deferred scripts, reset and hidden-field validation. Additional Chromium touch runs covered 48 layouts at 320 × 568, 844 × 390, 820 × 1180 and 1024 × 768.

A separate authenticated browser run applied all three presets, restored a previous profile, rejected an invalid file, imported the redacted 174-setting export with no differences, saved a signed CSS preview and checked a mobile edit across tabs. The aggressive preset rendered the test article at 390 and 1440 pixels without browser errors or horizontal overflow. The main WordPress dashboard loaded zero WPS Cache screen assets.

The table reports Chromium 147 medians from seven navigations after one warmup, with the local browser and WordPress server running on the same machine. The plugin bytes count encoded static files under its assets directory. They exclude core, theme and inline markup.

| Screen | Width | Request to first byte | First contentful paint | Load | Plugin assets | Encoded bytes |
|---|---:|---:|---:|---:|---:|---:|
| Dashboard | 1440 | 139 ms | 188 ms | 268 ms | 5 | 12,226 |
| Dashboard | 390 | 145 ms | 192 ms | 266 ms | 5 | 12,226 |
| Cache | 1440 | 156 ms | 200 ms | 282 ms | 3 | 10,094 |
| Cache | 390 | 154 ms | 192 ms | 276 ms | 3 | 10,094 |
| Image processing | 1440 | 154 ms | 204 ms | 290 ms | 4 | 10,972 |

An earlier pass with the same browser assets recorded 168 ms desktop and 160 ms mobile dashboard paint medians. The table shows the last complete pass. These are local browser timings, not predictions for mobile connections.

## Timings

The CLI comparison used 15 interleaved samples after warmup. Bootstrap runs through `plugins_loaded` with WordPress doubles. Retained memory excludes files loaded before the measurement. The separate drop-in test serves a precompressed 2,000-paragraph file with metrics and checks the exact response bytes. It excludes web server and database overhead.

| Measurement | 0.4.0-dev.2 | 0.4.0-dev.3 |
|---|---:|---:|
| Median PHP boot | 17.708 ms | 14.653 ms |
| Included files | 20 | 17 |
| Retained memory | 869.1 KiB | 625.5 KiB |
| Median gzip hit | 4.926 ms | 4.385 ms |

A separate Node fetch run made ten passes over 32 warmed articles per device with gzip. All 640 responses had the requested article, HTTP 200, gzip and HIT. Desktop median and p95 were 15.43 and 16.22 ms. Mobile user-agent median and p95 were 15.43 and 16.01 ms. These timings include client decoding and body consumption. They should be compared only within this client.

The HTTP comparison used the same single-site installation, switching between the earlier ZIP and the candidate. Each run used cURL on loopback with a reusable handle, four warmup requests per case and the same desktop article. The large first attempt at the comparison with a new connection per request hit a Windows socket error during the earlier build's run. That incomplete comparison was discarded. The completed runs below used 350 measured requests each. All samples validated HTTP status, HTML, encoding and cache behavior. Times are median / p95 in milliseconds.

| Request | Samples per run | dev.2 | dev.3 before the final writer change | dev.3 packaged |
|---|---:|---:|---:|---:|
| Home hit | 100 | 4.770 / 20.711 | 4.549 / 6.837 | 5.340 / 7.006 |
| Article hit | 100 | 4.689 / 6.434 | 4.345 / 5.874 | 4.951 / 6.309 |
| Gzip article hit | 100 | 4.468 / 5.855 | 4.318 / 5.765 | 3.036 / 3.861 |
| New query miss | 25 | 224.623 / 247.837 | 226.666 / 247.602 | 120.775 / 136.582 |
| Password-cookie bypass | 25 | 127.072 / 143.236 | 123.059 / 146.305 | 68.591 / 86.192 |

The packaged run had slightly slower uncompressed hit medians than dev.2. The bypass case also changed considerably between runs even though it never writes a page. These sequential runs show host variability and do not support attributing the large miss-time change solely to file publication. The [isolated writer test](page-cache.md#boot-and-filesystem) measures that change directly. Browser timings, the 640-request pass and the CLI comparison were repeated after the writer refinement. The full cross-engine layout matrix used the same browser assets.

## Running the checks

Use a disposable local environment and a backup. The WordPress fixtures create temporary records or change cache state. Configure `WP_ENVIRONMENT_TYPE` as `local`, HTTP loopback at 127.0.0.1, the built-in WordPress object cache, post-name permalinks, GD with AVIF and WebP, cURL and no external integrations. The network fixture needs exactly one same-host subsite and per-site settings. Set the path placeholders below to the roots of those installations. The CLI comparison expects an earlier checkout with its plugin and compatible test bootstrap. The [browser setup](../ADMIN_TESTS.md#running-the-smoke-test) describes the environment variables for Playwright.

```sh
php tools/lint.php
php tests/run.php
php tools/benchmark.php /path/to/previous-checkout
wp --path=/path/to/site eval-file tests/WordPress/seed.php
wp --path=/path/to/site option patch update wpsc_settings rest_cache 1
wp --path=/path/to/site wps-cache purge
wp --path=/path/to/site eval-file tests/WordPress/rest-purge.php
wp --path=/path/to/site eval-file tests/WordPress/http.php
wp --path=/path/to/site eval-file tests/WordPress/taxonomy.php
wp --path=/path/to/site eval-file tests/WordPress/maintenance.php
wp --path=/path/to/site eval-file tests/WordPress/media.php
wp --path=/path/to/network eval-file tests/WordPress/multisite.php
node tests/WordPress/admin.cjs chromium
node tests/WordPress/admin.cjs webkit
node tests/WordPress/admin.cjs firefox
php tools/benchmark-wordpress.php --single 18173 /cache-article-01/ 25
php tools/build.php dist/audit-tested
```

The browser smoke script does not submit settings. The transfer, private session, job control, network form and lifecycle checks were separate runs on disposable installations. Review the [staging checklist](../STAGING.md) before enabling context-sensitive features.

## Limits

Phone and tablet tests used browser emulation on a desktop computer. No production traffic, physical phones, bandwidth throttling, high-concurrency load test or long-running soak was involved. These are local measurements, with variation from the server, filesystem, Windows scheduling and client. The optional FontTools converter ran with a local theme font and intercepted HTTP. Tests involving third-party HTTP APIs and object-cache clients used doubles. This build was not tested with live Redis, Memcached, Varnish, Nginx, Cloudflare, Google services, OpenAI, S3, a WooCommerce checkout, Imagick, jpegtran, Ghostscript or PHP Brotli. Production rollout needs the host-specific checks for the features in use.
