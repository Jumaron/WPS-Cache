# OpenLiteSpeed verification for 0.4.0-dev.12

## Local environment

The test used a disposable WordPress 7.2 single site with post-name permalinks,
a default theme and 34 sample posts. Docker published only 127.0.0.1:18183.
OpenLiteSpeed 1.9.6 served HTTP through LiteSpeed PHP 8.4.29. The virtual host
loaded WordPress rewrite rules and used the native cache module. LiteSpeed Cache
7.9.6 was active during the compatibility runs. MariaDB, Redis 8.12.2 and
Memcached 1.6.47 ran in separate local containers. Both object services stayed
up while WordPress used one object cache at a time.

The installed plugin matched all 135 files in the release ZIP. Its SHA-256
was `6b915d8702f8aac8ccad35497c6b39abe416eb6718be38b38a7c3678caa95672`.

## Ownership and delivery

| Page cache | Object cache | Observed behavior |
| --- | --- | --- |
| LiteSpeed | WPS Redis, then WPS Memcached | Native miss followed by hits. WPS released its early reader. Each backend passed 67 persistence, expiry, grouping and bulk-operation checks. |
| WPS | LiteSpeed Memcached | Only the object controls were locked. WPS served page hits and passed 69 HTTP checks. |
| LiteSpeed | LiteSpeed Redis, then LiteSpeed Memcached | Both controls were locked. A direct stale settings write preserved the page preference, left both WPS object switches off and preserved the LiteSpeed drop-in checksum and cached marker. |
| WPS | WPS Redis, then WPS Memcached | Each backend passed 67 object, 69 HTTP and 21 taxonomy checks. |
| WPS | WordPress built-in | 69 HTTP, 21 taxonomy, 20 maintenance and 26 media checks passed. A database-backed purge removed 100 REST entries in three queries. |

Enabling LiteSpeed CSS minification and lazy images increased the protected
settings from 23 to 26. CSS combination, asynchronous CSS, JavaScript
minification, video and background lazy loading remained available.

The browser suite passed 2,016 layouts across Chromium, WebKit and Firefox.
Each run covered 12 tabs, 14 viewport widths from 320 to 1,920 pixels and
both themes, once with both modules unlocked and once with LiteSpeed
handling page caching, object caching, CSS minification and lazy images.
One concurrent Chromium run timed out looking for the initial theme switch
before the unlocked layout checks started. All three engines shared a test
account. An isolated Chromium rerun passed all 336 unlocked layouts. The
cause of the timeout was not confirmed.

Four successive WPS backend changes (Redis, Memcached, Redis, Memcached)
kept the drop-in, runtime configuration, cached options and database in
sync. The page reader also remained active through a LiteSpeed plugin
deactivation and reactivation with its page module off.

The local PHP suite passed 306 tests in each of two PHP configurations.
PHP lint, PHPStan, JavaScript syntax and the JavaScript regression tests passed.

## Reproducing the fixes

Use a disposable local site with WP-CLI and the browser environment in
[WordPress tests](../WORDPRESS_TESTS.md). Reload OpenLiteSpeed when changing
its rewrite rules. Do not run these tests on a production site.

### Returning page caching to WPS

LiteSpeed removed the WordPress cache flag after WPS had restored its
early reader. The current request still saw the old constant, but new
requests repeatedly returned misses. A WPS settings save could mask the bug.
WPS now rechecks the flag after the provider finishes writing its files.
Repair requires a previously enabled declaration on disk, an active WPS
page policy and a WPS-owned reader. It reuses the existing ownership marker
and leaves explicit host overrides in place.

Start with WPS page and REST caching enabled and LiteSpeed object caching
off. Use LiteSpeed's own settings commands and check each state in a new
process before saving any WPS settings.

```sh
wp litespeed-option set cache 1
wp eval-file tests/WordPress/feature-locks.php "LiteSpeed Cache" html_cache,rest_cache,preload_interval redis_cache,memcached_cache,css_minify 0
wp litespeed-option set cache 0
wp eval-file tests/WordPress/feature-locks.php "LiteSpeed Cache" - html_cache,rest_cache,css_minify 0
```

After reloading the server, fetch the same published post three times as a
guest. With LiteSpeed caching enabled, check for `X-LiteSpeed-Cache` miss,
hit and hit. With it disabled, check for `X-WPS-Cache` MISS, HIT and HIT.
Repeat after changing only LiteSpeed's object settings.

### Stale guest HTML

With LiteSpeed page caching on, changing the WPS native emoji setting used
to leave the old scripts in the next guest response. WPS now asks LiteSpeed
to invalidate pages when a frontend setting changes. This requires the
page-only method available in LiteSpeed Cache 7.7 and later. WPS skips the
request if the method is unavailable or LiteSpeed does not own page caching.
The general LiteSpeed purge would also clear object storage and OPcache.

Run `node tests/WordPress/litespeed.cjs` with a loopback root URL and a
theme that emits WordPress emoji markup. The test warms the homepage, saves
the opposite setting, checks the very first anonymous response, then restores
the setting and checks again. It allows 250 ms before checking reuse of
each streamed response. Check a temporary marker with `wp cache get` before
and after the saves to confirm object persistence.

### Compressed responses

With LiteSpeed page caching off, WPS serves the HTML cache. Stock OpenLiteSpeed
dynamic compression turned an identity response into gzip when the client sent
`identity;q=1, gzip;q=0.4`. PHP had already assigned the strong identity ETag.
WPS now uses a weak validator when LSAPI can transform the selected identity
response. Plain identity and precompressed gzip hits retain distinct strong
validators. Run `wp eval-file tests/WordPress/http.php lsapi-gzip` with WPS REST
caching enabled to check decoded bytes, weak revalidation and the other HTTP cases.

The server still controls the final encoding. For strict identity preference
we separately tested the following optional rule before the WordPress rules
in the disposable virtual host. The plugin does not edit site rewrite rules
to add it. The rule suppresses server compression whenever a request explicitly
mentions identity, including requests where it has a low weight. PHP can
still send a precompressed variant. Check the impact on other routes before use.

```apache
RewriteEngine On
RewriteCond %{HTTP:Accept-Encoding} identity [NC]
RewriteRule .* - [E=no-gzip:1,E=no-brotli:1]
```

With this rule and a server reload, the standard
`wp eval-file tests/WordPress/http.php` passed all 67 checks.

### Adaptive images

GD on the test host lacked an AVIF encoder. Imagick supported AVIF but
rejected a zero-height resize with fill mode enabled, returning HTTP 415
from the adaptive image endpoint. Width-only thumbnailing now preserves
aspect ratio. Run `wp eval-file tests/WordPress/media.php` to check AVIF,
WebP and JPEG at 160 by 90 pixels, signatures, restore and cleanup.

## Scope

Testing used local HTTP. The Docker image logged a missing localhost TLS
certificate on restart. No HTTPS port was published. QUIC.cloud, external
CDNs, multisite and production traffic were outside this run. Outbound
WordPress update checks were blocked in the lab. No production settings
were changed.
