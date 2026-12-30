# Function verification for 0.4.0-dev.13

## What ran

The [PHP inventory](function-coverage.csv) records 842 named implementations,
134 closures and 48 arrow functions. All 1,024 were entered at least once.
Seven additional abstract or interface declarations have no executable body.
The [JavaScript inventory](javascript-coverage.csv) records 80 functions and
callbacks in the five files under `assets/js`. Chromium entered all 80.

The inventories measure function entry. An entry does not prove that every
input, failure path or integration works. The checks below verify specific
outcomes. The PHP count excludes top-level file statements. The JS count
excludes inline scripts emitted by PHP. Separate Node tests exercise
fragment loading, performance beacons, minification, scheduling, rendered CSS
and speculative navigation.

The PHP inventory combines runs during the audit. A disposable copy used
PHP-Parser to mark each function body and arrow expression. Each CSV row shows
its final source path, line and the environments that reached it. The PHP tests
column includes unit tests and integration fixtures. WordPress means execution
in the real local installation, including WP-CLI. The PHP 8.2 column covers
the version guard using a minimal notice harness. Of the 1,024 bodies, 663
ran in both the PHP fixtures and WordPress, 208 only in fixtures, 152 only in
WordPress and one in the PHP 8.2 harness. Chromium coverage was merged by
script path and function start offset across navigations. One test supplied
a non-JSON 503 response to check the error message. Another simulated
restoration from browser history. The copy test used an isolated clipboard.

The release ZIP contains no trace code. All 135 entries matched the files
installed for the final single-site and network runs. SHA-256 for the ZIP
was `96d838ae6f65fe6f90a3e97947d70211488ad7cc4f19eb33fabba2070e58da1e`.

## Results

The local Docker setup used WordPress 7.2, OpenLiteSpeed 1.9.6, PHP 8.4.29,
MariaDB 11.4, Redis 8.12.2 and Memcached 1.6.47. The only published port
was bound to loopback. The single site and subdirectory network used separate
WordPress tables and directories. No customer data was used.

| Check | Result |
| --- | --- |
| PHP tests | 311 passed in each configuration, with GD available and without it |
| PHP lint, PHPStan level 5, JavaScript syntax and Node regressions | Passed |
| HTTP | 69 checks on OpenLiteSpeed with dynamic gzip, including validators and REST |
| Taxonomy, database maintenance, media | 21, 20 and 26 checks passed respectively |
| Module registration, hooks and runtime adapters | 24 and 11 checks passed |
| Redis through PhpRedis and through Predis | 69 checks per client, including dashboard connectivity and INFO data |
| Memcached | 67 checks passed |
| Multisite | Seven isolation checks passed. Both sites served distinct misses and hits before, during and after sharing settings |
| Private pages | Two subscribers and three sessions had independent private misses and hits. A guest received a separate public page. Targeted purge invalidated both variants |
| Admin and data transfer | Saved and reverted all 11 editable tabs. Export, all three presets, rollback, invalid-file rejection and import passed. All 174 exported values matched after restoration |
| Browser layouts | 2,016 checks passed across Chromium, WebKit and Firefox with LiteSpeed locks active and inactive. Each run covered 12 tabs, 14 widths and both themes |
| Native LiteSpeed Cache 7.9.6 | The server returned a miss followed by hits. Frontend saves refreshed guest HTML and preserved an object marker. Disabling LiteSpeed restored WPS hits |
| Uninstall | With both readers installed, WP-CLI deactivated WPS and ran uninstall with the files retained. Both readers, cache directory, checked settings and scheduled jobs were removed. The control option and original attachment hash survived. Guest HTTP returned 200 |
| Media tools | Bulk optimization, attachment restore, smart crop, AVIF, WebP, adaptive JPEG, jpegtran and Ghostscript exercised. Restored source hashes matched |
| Monitoring and fragments | Local lab returned HTTP 200. RUM accepted a valid sample and rejected invalid input, tokens and cross-origin submissions. Fragment token and lab permission checks passed |

## Reproducing the two plugin fixes

Use a disposable local site with WPS page caching enabled. Run the W3 test
with LiteSpeed Cache inactive and page caching off in W3 Total Cache 2.11.1.

```sh
wp plugin activate w3-total-cache
wp plugin deactivate w3-total-cache
wp eval-file tests/WordPress/feature-locks.php "W3 Total Cache" - html_cache,rest_cache,redis_cache,memcached_cache 0
```

Before the fix, deactivation removed the WordPress cache flag, leaving
the WPS reader on disk and three consecutive misses. WPS now checks the
final configuration on this hook. The reader resumed with MISS, HIT, HIT
without a settings save. The repair requires an existing enabled flag,
an owned reader and an effective WPS page policy.

For Redis, use the seed and verify commands in
[the object-cache fixture](../../tests/WordPress/object-cache.php).
Run once with PhpRedis and once with the extension disabled and the Predis
autoload file required before WordPress loads its drop-ins. Before the fix,
Predis persisted objects while the dashboard reported a failed connection.
The dashboard now asks the active WPS reader for its counters. The test
requires a local Redis instance that permits INFO.

Additional WP-CLI checks with the built-in WordPress object cache active
and disposable loopback services on the default ports are available below.

```sh
wp eval-file tests/WordPress/modules.php
wp eval-file tests/WordPress/runtime.php
```

## Preloading and limits

A cold dashboard preload failed on 17 of 38 URLs with eight OpenLiteSpeed
workers, ten shared PHP children and two parallel dashboard requests.
The PHP log reported worker exhaustion. Changing only the disposable
server to two web workers with the same ten PHP children let all 38 URLs
complete in about three seconds. This is a local capacity finding.
WPS Cache does not change server worker settings. Hosts with insufficient
PHP capacity can still time out during loopback requests.

The audit used local HTTP. No production credentials were supplied. Live
Cloudflare, QUIC.cloud, external S3 storage, OpenAI, Google PageSpeed,
external reverse proxies and third-party CDNs were outside the live run.
The integration fixtures exercise local behavior and simulated responses.
They do not certify external accounts, HTTPS or production load.
