# Plugin conflicts and Redis speed in 0.4.0-dev.6

## What the locks do

A locked card names the competing provider and explains which WPS Cache
operation is paused. The dashboard marks affected shortcuts as locked. Removing
the overlap restores the saved preferences on the next load. Check those
preferences before switching off another plugin. Keep the existing provider in
place if you want to continue using it.

WPS Cache checks active site and network plugins and the two WordPress drop-ins.
It masks overlapping settings at runtime, protects saved values on normal and
direct option writes, and checks privileged actions again on the server. It
does not deactivate other plugins. A plugin that takes over a shared file
itself is outside WPS Cache's control.

| Area | Providers or conditions checked |
| --- | --- |
| Object caching | Redis Object Cache, external object cache, foreign or linked `object-cache.php`. Both internal backends lock together. |
| Page cache and preload | Foreign or linked `advanced-cache.php`, Cache Enabler, WP Super Cache, WP Fastest Cache, WP Rocket, and detected page-cache modules in WP-Optimize, LiteSpeed Cache and W3 Total Cache |
| CSS, scripts and HTML | Enabled optimizers in Autoptimize, WP-Optimize, WP Super Minify, WP Fastest Cache, WP Rocket, LiteSpeed Cache and W3 Total Cache. Async JavaScript blocks scheduling. Asset CleanUp blocks asset unloading. |
| REST and delivery | WP REST Cache, CDN Enabler, Super Page Cache for Cloudflare, Nginx Helper, Proxy Cache Purge, and detected CDN modules |
| Media | EWWW Image Optimizer, Smush, ShortPixel, Imagify, WP Offload Media, WebP Express, Converter for Media and detected lazy loaders |
| Other frontend behavior | OMGF, Speculative Loading, Heartbeat Control, Disable Emojis, Disable XML-RPC, Disable Feeds, Disable Embeds and detected optimizer extras |
| Maintenance | Scheduled cleanup in WP-Optimize or WP Rocket. Manual cleanup stays available. |

The [registry](../../WPS-Cache/src/Config/FeatureConflicts.php) specifies exact
plugin paths, option checks, and settings. Dedicated providers can reserve a
feature as soon as they activate. Detection is intentionally scoped. Unknown
plugins, renamed plugin folders, custom must-use plugins, external proxies and
unrecognized plugin versions can still overlap. W3 Total Cache module checks
require its dispatcher to have loaded. Check these configurations manually.
Monitoring, custom integrations, and independent actions remain available
unless there is a specific matching conflict.

## What was exercised on local WordPress

- On the single site, enabled Autoptimize, CDN Enabler, Disable Emojis,
  Disable XML-RPC, Disable Feeds, WP REST Cache, Heartbeat Control, Speculative
  Loading and WP-Sweep. Disabled just Autoptimize JavaScript and verified
  WPS JavaScript unlocked while CSS stayed locked. Tested network activation
  of Disable Emojis at the root and on a subsite.
- Activated Cache Enabler and EWWW Image Optimizer. Verified the page reader
  and preload schedule stood down, object caching stayed editable, and image
  alt text remained available. Compared the foreign reader byte for byte
  after settings changes and a purge. Removing Cache Enabler restored the
  WPS reader and scheduled preload.
- Replayed a form with a locked CSS field. The submission reported the owner.
  Both preload endpoints and all three image AJAX endpoints returned HTTP 409
  with valid authentication. WP-CLI refused conflicting jobs. Verified the
  mixed cards at 1440, 390 and 320 CSS pixels.
- Checked WP Super Cache activation and deactivation, WP-Optimize with
  optimizations off and CSS enabled separately, and preservation of dormant
  preferences on direct option writes. WP-Sweep left manual cleanup available.
- [Redis Object Cache ownership tests](../WORDPRESS_TESTS.md#object-cache-ownership)
  cover plugin activation with and without a drop-in. Other entries in the
  registry have not all had live integration tests.
- With Cache Enabler 1.8.17 and Redis Object Cache 3.1.2 active together, both
  locks appeared and the entire Cache tab became read-only. WPS Cache purge,
  deactivation and reactivation preserved both files and a Redis test value.

## Regression results

- 298 PHP tests passed with each of two PHP configurations. PHPStan, lint
  on 210 PHP files, JavaScript syntax checks and the five Node suites passed.
- Used a single site and a two-site network with Redis and Memcached running
  together. Tested each backend separately, including cross-process expiry,
  bulk operations and network isolation. Each passed 60 object-cache checks
  on the single site and 61 on the network. Tested signed-in isolation across
  three sessions and targeted purge with each backend.
- With each backend and with both disabled, passed 67 HTTP, 21 taxonomy,
  26 media and seven multisite checks. Also verified 20 maintenance checks,
  targeted removal of 100 REST transients, plugin removal and reactivation,
  network profile sharing and restoration, presets, rollback, import and export.
- Tested all 12 admin tabs across 14 widths in Chromium, Firefox and WebKit.
  Mobile coverage used emulated viewports and touch. Checked 640 warmed page
  hits across 32 articles, split evenly by mobile or desktop and by gzip or
  identity encoding. All returned the expected article and encoding with a HIT.
- The isolated sites blocked WordPress update checks. Heartbeat Control 2.0.1
  logged an early translation notice. No production service credentials or
  remote provider integrations were exercised.

## Redis comparison

Tested WordPress 7.2 on Windows with Apache, PHP 8.3.36, OPcache, Sodium,
phpredis 6.4.0 and Redis 8.12.2 on loopback. Memcached 1.6.8 and the PHP
Memcached extension 3.4.0 were present. The same single site and WPS Cache
settings were used throughout. Exactly one Redis drop-in managed the cache.
The comparison arm activated Till Krüss's Redis Object Cache 3.1.2 and disabled
the internal object cache. Each pass checked the loaded backend and compared
the installed file with the provider's source. Both used the same database,
prefix setting and Redis service, with their own internal key formats.

WPS Cache took **85.670 ms** at the median for a full article request, compared
with **94.793 ms** for Redis Object Cache. This is 9.6% less elapsed time.
WPS Cache had a lower pooled median in 19 of 19 measures and lower p95 in
17 of 19. Treat differences below 5% as close here. With that practical
threshold the medians have 18 WPS leads and one close result. At p95 there
are 13 WPS leads, five close results and a 5.9% disadvantage for adding
64 arrays. Fetching 64 arrays also took 2.4% longer at p95.

These are local measurements, with substantial host timing variation. The two
series separately showed 10.3% and 9.0% lower median article times. A single
add was 1.2% slower in the second series. An earlier development run before
the post-priming change had near-equal HTTP times and slower array reads.
The numbers do not establish an advantage on every workload, host or Redis
topology. No concurrent traffic, remote network, Sentinel, cluster, Relay
or Predis performance comparison was run.

Times are in microseconds per API call except for HTTP in milliseconds.
ROC means Redis Object Cache 3.1.2. Positive percentages mean less elapsed
time with WPS Cache, computed as `100 × (1 − WPS / ROC)`.

| Operation | WPS p50 | ROC p50 | Time saved | WPS p95 | ROC p95 | Time saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Request-local read | 0.180 | 0.484 | +62.8% | 0.306 | 0.866 | +64.7% |
| Request-local read ×64 | 3.206 | 25.546 | +87.5% | 5.750 | 48.473 | +88.1% |
| Get string | 59.202 | 71.568 | +17.3% | 144.513 | 158.823 | +9.0% |
| Get array | 59.422 | 70.343 | +15.5% | 148.955 | 160.182 | +7.0% |
| Miss | 55.805 | 62.390 | +10.6% | 147.035 | 152.473 | +3.6% |
| Get arrays ×64 | 217.333 | 232.892 | +6.7% | 407.575 | 398.083 | -2.4% |
| Set string | 61.485 | 71.845 | +14.4% | 149.330 | 164.605 | +9.3% |
| Set array | 62.113 | 71.825 | +13.5% | 148.615 | 162.573 | +8.6% |
| Replace | 62.683 | 75.110 | +16.5% | 160.840 | 165.945 | +3.1% |
| Set strings ×64 | 340.675 | 416.942 | +18.3% | 553.433 | 659.425 | +16.1% |
| Get strings ×64 | 157.742 | 186.567 | +15.5% | 295.592 | 333.108 | +11.3% |
| Set arrays ×64 | 378.133 | 420.542 | +10.1% | 658.392 | 666.600 | +1.2% |
| Increment | 71.433 | 128.860 | +44.6% | 170.498 | 300.470 | +43.3% |
| Decrement | 69.713 | 125.963 | +44.7% | 171.078 | 302.740 | +43.5% |
| Delete ×64 | 241.500 | 284.600 | +15.1% | 409.200 | 508.700 | +19.6% |
| Add arrays ×64 | 498.900 | 522.600 | +4.5% | 892.900 | 843.200 | -5.9% |
| Add | 83.400 | 94.700 | +11.9% | 189.400 | 193.400 | +2.1% |
| Delete | 64.100 | 81.600 | +21.4% | 168.100 | 177.900 | +5.5% |
| Article HTTP (ms) | 85.670 | 94.793 | +9.6% | 148.331 | 158.653 | +6.5% |

## How to repeat the comparison

Use only a disposable single site marked `local` on 127.0.0.1 with loopback
`WP_REDIS_HOST` and an isolated database and prefix. Never use a shared
production cache. Set the same WordPress, Redis and PHP configuration on both
arms. Verify the selected drop-in before each pass. Use the provider's own
disable action before switching providers. Never copy over a third-party file.

Each pass runs these two commands from the site root with the paths adjusted
to the checkout. Use `roc` for the other provider and the expected text for
the local article.

```sh
wp eval-file /path/to/tests/WordPress/redis-performance.php wps 11
php /path/to/tests/WordPress/redis-request.php http://127.0.0.1:18173/cache-article-01/ "Local cache test 1</h2>"
```

The [operation harness](../../tests/WordPress/redis-performance.php) uses a
random group, 64 rows, 300-second expiry, cross-runtime validation and targeted
cleanup. It discards two warm-up rounds. Each sample is elapsed time divided
by loop count, including the WordPress API wrapper. A batch of 64 counts as
one operation. Forced reads fetch from Redis. The [request harness](../../tests/WordPress/redis-request.php)
times one sequential HTTP request at a time, skips four warm-ups, sends a
page-cache bypass cookie with identity encoding, and checks for status 200,
expected content and absence of the WPS page-cache header.

The first twelve passes used W R R W R W W R W R R W, with W for WPS Cache
and R for Redis Object Cache. The second twelve exchanged W and R. Each provider
therefore has 132 measured rounds per operation and 144 individual HTTP
requests. The [raw CSV in microseconds](redis-samples.csv) leaves the last
operation cells blank where only HTTP has a twelfth sample. Percentiles use
nearest rank on pooled samples. The per-operation p95 describes round averages,
not individual Redis commands.

## What changed in the drop-in

WPS Cache reuses group prefixes, avoids copying the local group during remote
fills, uses phpredis SETEX for ordinary expiring writes, and avoids redundant
WordPress post priming for already-loaded post IDs. Expiring adds and locks
still use atomic Redis conditions. A separate local trace of the article
went from 32 GET, 26 MGET and 17 SET commands per request to 28 GET and
15 MGET. Those counts describe this fixture only.

Serialized entries still require authentication before deserialization.
Sodium-enabled workers write compact keyed BLAKE2b tags. Older HMAC entries
remain readable, and workers without Sodium keep writing the HMAC format.
Update all PHP workers together and keep Sodium availability consistent to
avoid misses on newer entries.
