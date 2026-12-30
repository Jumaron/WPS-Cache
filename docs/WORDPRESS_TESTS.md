# Local WordPress verification

The [recommendations report](audit/recommendations.md) covers one-click dashboard changes,
skipped settings and rollback on Apache and OpenLiteSpeed through 0.4.0-dev.22.

The [0.4.0-dev.19 regression report](audit/cache-fixes.md) covers
cross-request cache invalidation, late multisite group registration
and failed homepage verification requests.

The [0.4.0-dev.18 Posts and lab report](audit/posts-lab.md) covers
permission-aware status counts, the homepage cache check and separate
local experiments with Astra Sites and SureContact.

The [0.4.0-dev.17 frontend benchmarks](audit/frontend-redis.md) trace the
four signed-in article queries and retest WooCommerce customer metadata
invalidation, five HTTP routes and full article loads in Chromium.

The [0.4.0-dev.16 Redis benchmarks](audit/redis-pages.md) compare WPS
Cache and Redis Object Cache on the same OpenLiteSpeed site. They include
Query Monitor counts, HTML response times, and Media Library browser loads.

The [0.4.0-dev.15 Query Monitor report](audit/query-monitor.md) covers
Media Library query counts, Redis and Memcached statistics, and
cross-request post caching with WooCommerce and Elementor active.

The [0.4.0-dev.14 preload verification](audit/preload.md) covers the
eight-worker OpenLiteSpeed installation, dashboard batches, anonymous
cache hits, WP-Cron, WP-CLI and the Memcached socket change.

The [0.4.0-dev.13 function audit](audit/function-verification.md) covers
PHP and browser execution, service checks, multisite, W3 Total Cache
deactivation and the Predis dashboard regression.

See [OpenLiteSpeed and LiteSpeed Cache verification](audit/openlitespeed.md)
for the native page-cache checks, Redis and Memcached combinations, and
the optional compression rule tested on the disposable server.

See [0.4.0-dev.7 bulk Redis verification](audit/redis-bulk.md) for updated
timings and regression coverage. The object-cache fixture exercises short
batch expiry, a pre-existing row in a 64-key add, caller mutations and writes
between forced reads on Redis and Memcached.

See [0.4.0-dev.6 plugin compatibility and Redis timings](audit/compatibility-redis.md)
for the tested overlaps, per-operation results and benchmark procedure.
To exercise both locks together, enable Redis Object Cache and Cache Enabler
on the local site and run `node tests/WordPress/admin.cjs chromium --both-locked`
with the browser test environment below. The check expects the entire Cache
tab to be read-only and both providers to be identified on the dashboard.

See [0.4.0-dev.4 performance and verification](audit/http-hits.md) and
[0.4.0-dev.3 verification](audit/verification.md) for the earlier UI review.

## Light and dark mode

The admin browser test starts with a dark device preference, changes the
theme with the keyboard, reloads the screen, then switches back at mobile
width. It checks all 12 tabs at 14 widths in both themes and confirms that
only one switch is visible. Run the same test in Chromium, Firefox and WebKit
for 1,008 layout checks. The browser test uses a fresh context and leaves
the WordPress settings unchanged.

### Conflict warnings in both themes

On a disposable local site, enable page and object caching in one test
plugin at a time. Also enable CSS minification and image lazy loading
to exercise the dashboard badges and partially locked settings cards.
Use the browser environment below and choose the matching flag.

```sh
node tests/WordPress/admin.cjs chromium --w3-locked
node tests/WordPress/admin.cjs chromium --litespeed-locked
```

Repeat with `firefox` and `webkit`. The checks verify that visible lock badges
have a padlock, remain on one line and have at least 4.5 to 1 text contrast.
They also check the provider name and confirm that the fully locked Cache
tab has no editable cache settings or save button.

## Individual feature locks

The 0.4.0-dev.9 checks used a local WordPress 7.2 installation on Apache
with LiteSpeed Cache 7.9.6 and W3 Total Cache 2.11.1. The checks exercised
the installed plugins' options, W3 Total Cache configuration saves and
the WPS Cache runtime. They cover plugin coexistence on Apache. They do
not measure native LiteSpeed server hits or use QUIC.cloud or a live CDN.

| Enabled operation | Paused in WPS Cache | Still available |
| --- | --- | --- |
| CSS minification only | CSS minification | Combining, CSS exclusions, async delivery and profiles |
| JavaScript combination only | JavaScript combination | Minification, exclusions, defer and delay |
| W3 background lazy loading only | Background lazy loading | Images, video, iframes and click-to-play |
| LiteSpeed image lazy loading | Image lazy loading and its skip count | Backgrounds, video and iframes |
| LiteSpeed admin Heartbeat | Admin-wide and dashboard controls and the shared interval | Editor and frontend controls |
| LiteSpeed page cache with REST off | Page caching and preload | REST, Redis and Memcached |
| Object cache only | Redis and Memcached | Page caching, preload and REST |

Both providers were also active together. One handled CSS combination
and images while the other handled CSS minification and iframes. Shared
file exclusions became editable when either file operation was released.
Switching page ownership through a separate W3 configuration instance
removed and restored the early reader and preload schedule. With WPS
page caching paused, Redis passed 67 checks alongside W3 Total Cache and
Memcached passed 67 alongside LiteSpeed Cache.

In Chromium at 1440, 390 and 320 CSS pixels, the locked fields were absent
and the adjacent settings remained editable. A form save that included
a stale locked value changed only the editable preference.

To repeat a case, use a disposable single site with `WP_ENVIRONMENT_TYPE`
set to `local`, WPS Cache page caching and daily preload enabled, and no
other conflicting features. Enable LiteSpeed CSS minification only, then
run the first command in a fresh WP-CLI process. For the second, enable
W3 automatic minification with JavaScript set to combine only and blocking
delivery. Turn the other provider off between cases.

```sh
wp eval-file tests/WordPress/feature-locks.php "LiteSpeed Cache" css_minify css_combine,css_async,html_cache 0
wp eval-file tests/WordPress/feature-locks.php "W3 Total Cache" js_combine js_minify,js_defer,js_delay,html_cache 0
```

The final argument is 1 when another provider owns object caching. Use
`-` for the lock list to assert that no other settings are paused. The
fixture checks the booted application, fresh settings, page reader and
preload schedule without changing options.

## Independent cache locks

Version 0.4.0-dev.8 treats page and object caching as separate choices. Each
foreign WordPress drop-in reserves only its own file. Neither lock disables
the other layer. The following cases use a disposable local site where an
administrator can manage shared files.

| External provider | WPS page cache and preload | WPS Redis and Memcached | Browser test flag |
| --- | --- | --- | --- |
| None | Available | Available | No flag |
| Redis Object Cache | Available | Locked | `--locked` |
| Cache Enabler | Locked | Available | `--page-locked` |
| Both | Locked | Locked | `--both-locked` |

Test the flags with `node tests/WordPress/admin.cjs chromium` using the browser
environment below. Repeat with Firefox and WebKit. The browser test checks
the controls without saving anything.

On local WordPress 7.2, Redis Object Cache 3.1.2 left the page reader and
scheduled preload active before and after the Redis connection. Page lifespan
edits on desktop and emulated mobile preserved a test value in the external
cache. Both guest clients returned MISS then HIT. WP REST Cache and the CSS
module of WP Fastest Cache 1.5.7 left both layers available. Enabling WP
Fastest Cache's page module paused just page caching and preloading. Disabling
the module restored them.

With Cache Enabler 1.8.17 handling pages, WPS Redis was enabled from the
desktop form and switched to Memcached on emulated mobile. Each passed 67
live object-cache checks. Cache Enabler's page file stayed byte-identical.
When Cache Enabler was disabled, the WPS page reader and scheduled preload
returned with Memcached still connected. All 67 HTTP checks passed. The two
single-lock browser cases passed across 12 tabs and 14 widths in Chromium,
Firefox and WebKit. With both plugins active the Cache tab was read-only.
These live checks did not cover LiteSpeed Cache or W3 Total Cache.

Use an isolated Redis database when testing plugin switches. In the local
test, deactivating Redis Object Cache 3.1.2 on a second installation flushed
the shared Redis database, including data under another prefix. You can
keep that plugin active when using WPS Cache for pages.

## Object cache ownership

Version 0.4.0-dev.5 was checked on a local WordPress 7.2 single site and a
two-site network with Redis Object Cache 3.1.2 by Till Krüss. Its plugin
was activated normally on the first installation and network-wide on the
second. Both had the lock before the provider installed its drop-in and
after it connected to Redis 8.12.2 via phpredis 6.4.0.

On Dashboard and Cache, verify the plugin name, lock, and settings link.
The lock indicates which plugin is active. The provider's own settings
show connection health. Keep the existing provider active.
WPS Cache continues to handle HTML caching. It also checks for external
object caches and refuses to replace an unknown file or symlink at
`wp-content/object-cache.php`.

On a disposable single site, use the [browser test setup](audit/verification.md)
with the separate Redis Object Cache plugin active. Add the lock flag to
the normal commands.

```bash
node tests/WordPress/admin.cjs chromium --locked
node tests/WordPress/admin.cjs firefox --locked
node tests/WordPress/admin.cjs webkit --locked
```

In the local run each engine passed 168 layout checks. Replaying a previous
form and importing an object-cache setting both produced a conflict notice.
A page lifespan change still saved. Authenticated install and removal actions
were rejected. After an upgrade check and WPS Cache purges, the third-party
file still matched the original plugin byte for byte and a persistent test
value survived across PHP processes. The connected installation passed 67
HTTP checks and the network passed 7 multisite checks. Mobile checks used
browser emulation.

## Live Redis and Memcached checks

Use disposable loopback services and a local WordPress installation with
`WP_ENVIRONMENT_TYPE=local`, a `127.0.0.1` site URL, post-name permalinks
and the matching PHP extensions in both CLI and HTTP workers. Enable one
backend at a time in Cache → Object cache. Run these commands from the
repository root. Set `backend=memcached` for the other service.

```bash
site=/path/to/wordpress
backend=redis
run=$(php -r 'echo bin2hex(random_bytes(16));')
wp --path="$site" eval-file tests/WordPress/object-cache.php "$backend" seed "$run"
sleep 3
wp --path="$site" eval-file tests/WordPress/object-cache.php "$backend" verify "$run"
wp --path="$site" eval-file tests/WordPress/http.php
wp --path="$site" eval-file tests/WordPress/taxonomy.php
wp --path="$site" eval-file tests/WordPress/media.php
```

Run verify within five minutes. It removes the fixture keys. If interrupted,
use `cleanup` in place of `verify` with the same ID. The object fixture
also works on the main site of a disposable network. Use
`tests/WordPress/multisite.php` there in place of the single-site tests.
Keep database-backed transients enabled for the separate REST purge and
maintenance fixtures.

To check a return to a previous server, use a fresh ID on a single site.
Change the backend in WordPress before each corresponding command. Repeat
the last two switches within five minutes without flushing the servers.
The fixture checks the active drop-in, database, cached options, generated
profile and absence of the previous connection's short-lived marker.

```bash
run=$(php -r 'echo bin2hex(random_bytes(16));')
wp --path="$site" eval-file tests/WordPress/object-cache.php redis switch "$run"
# Select Memcached and save.
wp --path="$site" eval-file tests/WordPress/object-cache.php memcached switch "$run"
# Select Redis and save.
wp --path="$site" eval-file tests/WordPress/object-cache.php redis switch "$run"
# Select Memcached and save.
wp --path="$site" eval-file tests/WordPress/object-cache.php memcached switch "$run"
```

The following older results used different clients, sample sizes and baselines.

## 0.4.0-dev.2

This run compared WPS-Cache 0.3.1 from commit `5f26d9d` with the packaged 0.4.0-dev.2 source. The two sites ran real WordPress 7.2 with the Ipsum theme, PHP 8.3.36, OPcache, MariaDB 10.4.32, and default plugin settings including page metrics. Each had its own database and web root, 34 published posts including a password-protected fixture, and post-name permalinks. Redis and Memcached were tested separately.

## HTTP latency

All times are milliseconds, measured by cURL through receipt of the body. Each profile includes 1,400 measured requests across both sites. The client alternated the order of the pair on every iteration and discarded four warmup pairs per case. The benchmark checked the HTTP status, HTML, encoding and cache result. The tables use nearest-rank percentiles. Lower times are better.

### OPcache with timestamp validation on every request

| Request | n per site | Before median | After median | Median reduction | Before p95 | After p95 |
|---|---:|---:|---:|---:|---:|---:|
| Home hit | 200 | 3.374 | 3.279 | 2.8% | 5.284 | 5.338 |
| Article hit | 200 | 3.459 | 3.388 | 2.1% | 6.851 | 7.007 |
| Gzip article hit | 200 | 3.239 | 3.217 | 0.7% | 4.481 | 4.803 |
| New article query | 50 | 121.750 | 120.026 | 1.4% | 143.520 | 146.129 |
| Post-password cookie | 50 | 150.276 | 105.043 | 30.1% | 294.610 | 178.216 |

### OPcache with timestamp validation disabled on both servers

| Request | n per site | Before median | After median | Median reduction | Before p95 | After p95 |
|---|---:|---:|---:|---:|---:|---:|
| Home hit | 200 | 2.791 | 2.589 | 7.2% | 16.710 | 14.297 |
| Article hit | 200 | 2.957 | 2.736 | 7.5% | 4.062 | 3.857 |
| Gzip article hit | 200 | 3.061 | 2.842 | 7.2% | 3.904 | 3.657 |
| New article query | 50 | 196.622 | 190.157 | 3.3% | 219.367 | 209.323 |
| Post-password cookie | 50 | 200.327 | 119.580 | 40.3% | 220.237 | 138.956 |

The warm article body was 103,077 bytes uncompressed and 17,145 bytes with gzip on both versions. Misses used a new query value for every pair. A post-password cookie caused the old plugin to bypass the early hit and then write a new public entry. The new version skips both operations, so this row also measures a correctness fix.

The small median differences on warm hits are sensitive to local variation. With timestamp validation on, p95 increased by 0.054–0.322 ms on hits and 2.609 ms on misses. The second profile had lower p95 for every case. The profiles ran at different times on a Windows desktop with variable filesystem and CPU load. Compare the paired versions within a row. These runs cannot establish the effect of changing the OPcache setting itself.

Each PHP development server handled one request at a time. This measures end-to-end loopback latency. Concurrent throughput, browser rendering, Core Web Vitals, production PHP-FPM, TLS, physical reverse proxies and CDN performance remain unmeasured.

## Database and backend checks

- Purging 100 indexed REST responses on the same WordPress installation took 402 SQL queries and 64.248 ms on 0.3.1, then 3 queries and 4.505 ms on 0.4.0-dev.2. The check verified the values and paired timeouts were gone. These times are single runs. The repeatable change is the query count.
- Database maintenance exercised all 12 selectable operations. Old auto-drafts were removed, an active auto-draft and a normal draft survived, and object-cache lookups agreed with the database after deletion. The test database reported no table overhead, so there was no table requiring physical optimization.
- Redis passed 88 checks and Memcached passed 86. Tests used local Redis 3.0.504 with PHP Redis 6.4.0 and Memcached 1.6.8 with PHP Memcached 3.4.0. Checks included cross-process persistence, isolation, expiry, counters and missing-extension fallback. For 64 forced reads over 12 runs, median bulk versus individual times were 0.177 vs 1.440 ms on Redis and 0.232 vs 1.532 ms on Memcached. This compares access patterns within the new version.

## Coverage and limits

- The live HTTP suite passed 52 checks with optional REST caching enabled. It covers byte-equivalent responses, compression, conditional requests, redirects, post edits, slug changes, protected pages, cookies, mobile and query variants, REST links, embedded data and pagination.
- Additional requests covered stale regeneration and abandoned locks, RSS, Atom, RDF, late no-cache directives, signed fragments, search, login, admin, sitemaps and error responses. Cart and session tests used cookie fixtures. A complete WooCommerce checkout was outside the test setup.
- Authenticated requests exercised all 12 admin tabs, settings, presets, rollback, import/export, six AJAX cases and authorization failures. Multisite checks covered two sites, a shared profile, site-specific cookie policies and network permissions. In per-site mode the page reader waits until WordPress resolves the blog. A centralized profile can use the early drop-in.
- WP-CLI, cron, preload, uptime and monitoring checks covered scoped purges, resuming batches, local probes and signed RUM submissions. Image and asset checks included GD, attachment metadata, dependency order, adaptive JPEG/WebP/AVIF HTTP delivery and invalid signatures. These checks exercised server responses without a browser performance audit.
- Cloudflare, proxy, storage and alt-text integration tests used dummy credentials and intercepted requests through `pre_http_request`. They verified 38 handoff and fallback checks. No request reached a live provider. WordPress core update checks produced expected offline warnings during installation and upgrades.

## Upgrading an active 0.3.1 installation

The old version registers a full transient purge on `upgrader_process_complete`. In the first upgrade, that already-loaded code removed an unrelated temporary value. The new code cannot change a hook already loaded by the installer. The following WP-CLI sequence preserved the unrelated value, the 1,731-second test lifetime and the active plugin state. The second command loads the new code and triggers reconciliation of the owned drop-in.

```bash
wp --skip-plugins=WPS-Cache plugin install /path/to/wps-cache-0.4.0-dev.2.zip --force
wp wps-cache status
```

The standard purge in the new version preserves unrelated database transients. An explicit all-transients database cleanup still clears them. A full purge can also flush the configured WordPress object cache.

## Reproducing the comparison

Use two disposable WordPress installations already served on `http://127.0.0.1` on different ports. Set `WP_ENVIRONMENT_TYPE` to `local`, configure pretty-permalink routing, and use matching core, theme, PHP and database versions. Install the original plugin on one site and the candidate on the other. Activate WPS-Cache on both. Keep default settings for the timing run. The fixture script adds 32 articles and one password-protected post to the starter content.

From the project directory, substitute the two WordPress paths and ports.

```bash
wp --path=/path/to/before rewrite structure '/%postname%/'
wp --path=/path/to/after rewrite structure '/%postname%/'
wp --path=/path/to/before eval-file tests/WordPress/seed.php
wp --path=/path/to/after eval-file tests/WordPress/seed.php
php tools/benchmark-wordpress.php 18474 18475 /cache-article-01/ 50
```

For the database comparison, run the following command separately on each site with an empty REST index and database-backed transients.

```bash
wp --path=/path/to/site eval-file tests/WordPress/rest-purge.php
```

Run the live regression suite on the candidate. It creates a temporary post, edits it, and removes it. Enabling REST caching adds tests for REST responses. Use the disposable site because settings changes and post edits invalidate cached entries.

```bash
wp --path=/path/to/after option patch update wpsc_settings rest_cache 1
wp --path=/path/to/after eval-file tests/WordPress/http.php
```
