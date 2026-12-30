# Posts and homepage lab check for 0.4.0-dev.18

## Posts

The preview site's signed-in Posts response showed 47 queries on the
first request and 37 on both reloads. A second check gave 38 and 37.
The first request took about 314 ms of PHP time. The supplied 47-query
sample spent 15.4 ms in SQL, about 4.9% of the page build. Its 97% hit
rate counts object-cache lookups. A plugin that reads its tables directly
can execute SQL even when all of its WordPress object lookups hit.

The repeated queries included live checks for SureContact and SureCart
jobs, Elementor queue and table checks, WooCommerce notes, plugin log
counts and role updates. WooCommerce's extra metadata write in the supplied
48-query breakdown did not recur on the inspected warm requests. Its
specific cause remains unconfirmed. No preview settings or files were changed.

## Local verification

The disposable environment used OpenLiteSpeed 1.9.6, PHP 8.4.29, WordPress
7.2, MariaDB 11.4, Redis 8.12.2 and Memcached 1.6.47. The active plugins
included Elementor 4.4.5, WooCommerce 11.4.2, Query Monitor 4.2.0, Astra
Sites 4.7.15, SureCart 5.0.3, SureContact 1.6.2, SureCookie 1.10.0,
SureMails 2.0.5 and SureRank 1.11.4. These were local fixtures with
external HTTP and automatic cron disabled. The preview site's data and
service connections were not copied.

Each [block](posts-lab.csv) measured 20 authenticated requests to
/wp-admin/edit.php after three warm-ups. Query Monitor supplied the counts.
The browser page cache was bypassed. All blocks used WPS Redis.

| Block | Change | Median queries | Median HTTP |
|---|---|---:|---:|
| old18 | dev.17 | 37 | 179.6 ms |
| new18 | dev.18 with Action Scheduler migration pending | 58 | 180.0 ms |
| new18steady | dev.18 after the migration ran | 36 | 168.2 ms |
| stock18 | dev.18 repeat | 36 | 159.9 ms |
| astra18 | Separate Astra Sites patch | 31 | 158.6 ms |
| both18 | Both separate patches | 27 | 159.0 ms |
| back18 | Both patches reverted | 36 | 171.2 ms |

The pending migration produced extra reads against both legacy posts and
the Action Scheduler tables. I ran its scheduled migration action locally.
The first five Astra-only samples still showed 36 queries during the file
changeover. Timing varied across runs, so these results establish the
query reduction more clearly than a speed improvement.

WPS uses WordPress 7.2's pre_wp_count_posts filter on edit.php and stores
the raw core post counts for at most 15 minutes. Entries are scoped by
user and the native permission-aware count key and checked against the
posts last-changed value. Core's display filters still run. The ordinary
counts group remains request-local. Existing custom count providers win.

## Separate upstream proposals

Neither patch is included in the WPS ZIP or installed on the preview site.
They are version-specific diffs for review by the respective plugin authors.
The paths are relative to wp-content/plugins. Plugin updates may replace
local changes.

- [Astra Sites 4.7.15](astra-sites-4.7.15.patch) avoids removing the Zip AI
  grant from the editor only to restore it immediately. This removed two
  writes, two autoload lookups and one schema lookup. Local checks verified
  no repeat role writes, a custom list of roles and restoration of defaults.
- [SureContact 1.6.2](surecontact-1.6.2.patch) checks job existence using
  as_has_scheduled_action when available and keeps the previous API as a
  fallback. This saved four queries on the local Posts screen. The checks
  still read live queue state. All four recurring hooks were recreated
  after removal on the disposable site and repeat checks made no duplicates.

## Homepage lab

A warm homepage returned HIT to a normal request while the old lab sent
Cache-Control: no-cache and returned MISS twice. The new lab sends a
normal anonymous GET. After a successful WPS MISS, it verifies once if time
remains in the 20-second budget. The main measurement is from the repeat
with the first observation retained in initial. If verification fails,
the first result and repeat_error remain available. No header is reported
as "Not reported". PageSpeed Insights still uses its own path.

A desktop browser check after a purge showed MISS at 192 ms then HIT at
2 ms. Subsequent desktop and mobile checks showed a single HIT at 2 ms.
These loopback times are not browser rendering times.

## Regression checks

- 316 PHP tests in both configurations, PHPStan, 224-file PHP lint and six JavaScript suites passed.
- Redis and Memcached each passed 24 post count and 16 admin filter checks.
  The two backends passed 75 and 71 cross-process cache checks respectively.
- 50 WooCommerce metadata checks and 69 OpenLiteSpeed HTTP checks passed.
  The lab fixture passed the cold, warm and failed verification cases.
- All 137 installed plugin files matched the ZIP.

Run `wp eval-file tests/WordPress/post-counts.php --user=1` on a disposable
local installation with each WPS backend. Run `wp wps-cache purge` then
`wp eval-file tests/WordPress/lab.php` with homepage caching enabled.

ZIP SHA-256 `10bee81a26bb86d2e191639049ae0b17145ecbb26a465d6c09f2bde347e6bfff`.
