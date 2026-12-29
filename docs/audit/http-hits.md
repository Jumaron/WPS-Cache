# Uncompressed HTTP hits and object caching in 0.4.0-dev.4

## What slowed down a hit

The [earlier sequential tests](verification.md) measured higher uncompressed medians on dev.3 than on dev.2. Running those readers side by side against the same files put them within 0.06 ms of one another. The old difference varied with the run. There was no repeatable evidence that publishing new pages had slowed the read path.

Two costs stood out on this Windows host.

* With traffic statistics enabled, dev.3 opened and updated `page-metrics.json` before sending the body. In the instrumented run, opening that file for updates alone took a median 1.44 ms for the article and 2.00 ms for the homepage. Reading the page, checking metadata and hashing the bytes together took about 0.10–0.11 ms. Nonblocking locking only helps once the file is open.
* With no compression requested, the reader still looked up the path's modification time before opening the same file and checking its metadata again. A plain article also transfers 103,079 bytes here, compared with 17,149 bytes for gzip. Real transfer speed depends on the network.

The [reader](../../WPS-Cache/includes/advanced-cache-template.php) now opens the identity file once and uses [fstat](https://www.php.net/manual/en/function.fstat.php) on that handle for type, age and size. Small bodies are read at their known length. Larger pages still use a bounded-memory digest pass. Weighted encodings keep full negotiation and the compressed file must be at least as recent as the source. Validators still cover the exact representation sent.

The reader sends the response before updating statistics. It uses [fastcgi_finish_request](https://www.php.net/manual/en/function.fastcgi-finish-request.php) where available or [flush](https://www.php.net/manual/en/function.flush.php) on the Apache setup. PHP still spends worker time on counters, which can skip a contended update. Server or proxy buffering can delay delivery. The change primarily targets response latency.

With statistics disabled, a separate instrumented comparison over 85 pairs measured the median metadata, open, read and digest time falling from 97.3 to 73.2 µs on the homepage and from 85.5 to 62.0 µs on the article. These are parts of a request.

## Controlled HTTP comparison

WordPress 7.2, Ipsum, Apache 2.4.58, PHP 8.3.36 with OPcache and MariaDB 10.4.32 ran locally on Windows. The single site used Memcached during this comparison. Redis was running too. An early page hit finishes before WordPress starts its object cache.

A temporary loopback-only dispatcher loaded one of three fixed reader files against the same warmed pages, configuration and enabled counters. The dispatcher and instrumentation were excluded from the release. cURL reused a handle, requested a 6.5 ms pause between requests and rotated through all six version orders. Six warmup rounds preceded 120 rounds per case, giving 1,080 timed hits. Every timed sample checked HTTP 200, HIT, selected encoding, length and matching response bytes, ETag and Vary. Times are milliseconds through the last byte, median / p95, using nearest rank.

| Representation | dev.2 | dev.3 | dev.4 | Median reduction vs dev.3 |
|---|---:|---:|---:|---:|
| Home, identity, 162,853 bytes | 2.904 / 15.470 | 2.895 / 15.483 | **2.560 / 3.690** | 11.6% |
| Article, identity, 103,079 bytes | 4.001 / 15.580 | 4.061 / 15.619 | **3.701 / 15.618** | 8.9% |
| Article, gzip, 17,149 bytes | 3.771 / 4.300 | 3.742 / 4.361 | **3.506 / 4.112** | 6.3% |

Median first-byte times fell from 2.811 to 2.492 ms for the home page, 3.803 to 3.477 ms for the plain article and 3.697 to 3.459 ms for gzip. The plain article's p95 barely changed.

A second run using separate handles and a 10 ms pause over 100 pairs measured dev.3 → dev.4 medians of 1.495 → 1.332 ms at home and 1.873 → 1.681 ms on the plain article. Results varied with pacing. In a separate 200-pair run without pauses, homepage p95 rose from 3.358 to 3.479 ms. In an earlier 80-pair dev.2 comparison the homepage median rose from 1.576 to 1.744 ms. These measurements do not establish a universal improvement in tail latency or concurrent throughput.

For a standard installation check, run the following from the project directory against a disposable test site with seeded articles. Adjust the port to match the server. This command uses the packaged plugin and includes misses and bypasses. See the [two-installation procedure](../WORDPRESS_TESTS.md) for a repeatable comparison without a dispatcher.

```bash
php tools/benchmark-wordpress.php --single 18173 /cache-article-01/ 25
```


## Live WordPress checks

Both loopback services ran together. The plugin installs a single WordPress object-cache drop-in, so the single site and the two-site subdirectory network were each tested with Redis and then Memcached. The setup used Redis 8.12.2 with phpredis 6.4.0 and Memcached 1.6.8 with php-memcached 3.4.0. [Reproduction steps](../WORDPRESS_TESTS.md) include a cross-process fixture and a switch test.

| Checks on each service | Redis | Memcached |
|---|---:|---:|
| Single-site object cache, separate seed and verify processes | 60 | 60 |
| Network object cache, including blog scope | 61 | 61 |
| Single-site HTTP, including identity, gzip and 304 | 67 | 67 |
| Category invalidation | 21 | 21 |
| Local media | 26 | 26 |
| Multisite page cache and settings | 7 | 7 |

The object fixture covered forced reads, 513-key batches, expiry, counters, falsey values, nonpersistent groups, runtime and group invalidation. In a separate browser test, the network root and store returned their own content on both cold and warm visits before, during and after sharing network settings.

### Packaged plugin on the single site

The standard command above ran separately with each backend active, after warming the installed build. The table gives median / p95 in milliseconds. These were sequential runs on the same host. Page hits bypass both backends, so the numbers cannot rank the two services.

| Request | Samples per run | Redis active | Memcached active |
|---|---:|---:|---:|
| Home, identity | 100 | 2.958 / 4.390 | 3.723 / 5.666 |
| Article, identity | 100 | 3.554 / 5.203 | 3.751 / 5.062 |
| Article, gzip | 100 | 3.910 / 5.742 | 3.498 / 5.652 |
| New query miss | 25 | 122.711 / 147.710 | 104.433 / 133.890 |
| Password-cookie bypass | 25 | 91.234 / 106.142 | 68.579 / 106.261 |

### Switching bug and upgrade notes

Before the fix, returning to Redis after using Memcached could load stale WordPress options and reinstall the wrong drop-in. A change to the generated connection profile now gives the site a fresh namespace. Re-saving an identical profile or changing unrelated settings retains its generation. On both desktop and mobile, the dashboard reported the newly selected backend after each switch. The CLI test also checked the actual database, the WordPress option, generated profile, loaded drop-in and a short-lived marker on each return.

**Expect a cold object cache on upgrade.** Share the same generated `wp-content/cache/wps-cache/object-runtime.php` across web nodes and protect its credentials. After an upgrade, verify the desired backend on the Cache screen and in the dashboard. Old keys can remain on the server until expiry or eviction. Unlimited keys may need a scoped cleanup after checking which keys belong to this installation. Avoid flushing a shared server.

### Browser and release checks

* Chromium, Firefox and WebKit each passed 168 screen and viewport combinations per backend. A separate browser run exercised all presets, rollback, invalid imports, a redacted 174-setting round trip, mobile saving and signed CSS profile capture. Two subscribers using three sessions stayed separate from one another and the guest page. Targeted purging invalidated the expected copies.
* With Redis, a scheduled cleanup expired the aged file and preserved the fresh one. Scheduled preloading finished and cleared its queue.
* With Memcached, the dashboard stopped a preload and an image job, accepted a confirmed purge, completed a new preload and refreshed the counters. The monitoring request returned HTTP 200.
* On each backend, 640 of 640 warmed requests to 32 articles returned HIT, HTTP 200, the right article and the requested encoding. The test divided traffic equally across identity and gzip, desktop and mobile user agents. Touch navigation worked at 320 × 568, 844 × 390, 820 × 1180 and 1024 × 768.
* On both backends a 103,079-byte identity hit followed by a conditional 304 increased the live counters by two hits, zero misses and exactly 103,079 bytes.
* PHP lint covered 205 files, 287 tests passed both with and without GD, and PHPStan level 5, JavaScript syntax checks and the five Node regression scripts passed.
* In a seven-load Chromium sample with Redis active, the WPS Cache dashboard had a median first contentful paint of 104 ms at 1440 px and 96 ms at 390 px. Its five screen assets totalled 12,226 encoded bytes. The main WordPress dashboard loaded zero WPS Cache screen assets.
* With the built-in WordPress object cache restored, 100 database-backed REST entries cleared in 3 SQL queries. All 20 maintenance, 67 HTTP, 26 media, 21 category and 7 multisite checks passed. Deactivation, uninstall and fresh activation passed on the disposable single site, followed by another 67 HTTP checks.
* The final ZIP contained 131 files and weighed 265,334 bytes. Every file matched both installed copies. Both active page drop-ins matched the packaged reader. The SHA-256 digest was `74822fcab14540c50d3d6f73d3c5671987bf0936d1b304b9b99608dd4be55936`.

## Limits

Mobile and tablet checks used browser emulation. The live server used Apache with PHP on Windows. The FastCGI completion branch was simulated in a subprocess. Outbound update requests were blocked on these local installations. Production PHP-FPM, physical mobile devices, high concurrency, remote cache services, CDN and proxy behavior, third-party APIs and a full WooCommerce checkout remain outside this run.
