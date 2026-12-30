# Redis frontend checks for 0.4.0-dev.17

## What the four queries do

I traced the SQL on a signed-in request to /cache-article-01/ on dev.16.
The trace was removed before measuring. Query Monitor recorded all executed
queries. No SQL was rewritten or hidden.

| Caller | Work | dev.17 |
|---|---|---|
| Elementor custom task manager | Count queued option batches | Live. A stale empty queue could delay work. |
| WooCommerce customer store | Read ordered user metadata with row IDs | Reuse WordPress values on a warm match. |
| WooCommerce cart session | Find the saved-cart login flag for deletion | Live. A miss in the object cache cannot rule out a concurrent write. |
| Elementor event tracker | Check that the events table exists | Live. A cached answer could hide a schema change. |

WordPress groups raw values by key. WooCommerce also needs their original
order and row IDs to update or delete specific duplicates. The integration
records the ID-to-key mapping for 15 minutes only if the stock read matches
the WordPress cache exactly. It fetches the mapping, its generation and
the current WordPress values together from Redis. The separate index holds
no customer values. Core user metadata eviction invalidates the generation,
including single and bulk deletions. A late fill with the previous generation
cannot restore stale IDs. A missing or mismatched entry falls back to SQL.
The WooCommerce metadata filter runs on both paths.

The optimization targets the signed-in user's initial load during frontend
GET initialization with the default WooCommerce 11.x customer store, WooCommerce
support enabled and the matching WPS Redis drop-in. Other store providers,
the session store, forced reloads of an initialized customer, guests, other
users, and Memcached retain their normal reads. Use WordPress invalidation
after any direct database edits. Cold reads can still require all four queries.

## Local comparison

One disposable OpenLiteSpeed 1.9.6 installation served WordPress 7.2 on PHP
8.4.29, MariaDB 11.4, PhpRedis 6.3.0 and Redis 8.12.2 with Memcached 1.6.47
running alongside. WooCommerce 11.4.2, Elementor 4.4.5 and Query Monitor 4.2.0
were active. The fixture had 34 posts, 13 attachments and 12 products.
Requests were authenticated and bypassed full-page caching. Outbound WordPress
HTTP was blocked. The numbers cover the whole plugin configurations, including
differences in toolbar markup and Query Monitor output.

A was WPS Redis. B was Redis Object Cache 3.1.2 by Till Krüss with WPS active
but its object cache disabled. C was Redis Object Cache alone. Only one
object-cache drop-in was installed at a time. The order was A B C C B A,
with a flush before each block, three warm-ups per route per block and 15
samples per route per block. The [450 HTTP samples](frontend-redis.csv)
include all outliers. Times are in milliseconds. Each cell lists A / B / C.

| Page | Median queries | Median HTTP | Median PHP | p95 HTTP |
|---|---|---|---|---|
| Media list | 6 / 8 / 8 | 68.3 / 73.2 / 72.2 | 60.6 / 64.4 / 63.4 | 72.9 / 84.9 / 78.6 |
| Media grid | 5 / 6 / 6 | 64.4 / 70.2 / 69.6 | 56.8 / 61.3 / 60.9 | 70.0 / 74.9 / 79.0 |
| Posts | 8 / 9 / 9 | 85.8 / 91.0 / 90.1 | 78.4 / 82.5 / 82.0 | 90.1 / 94.5 / 105.9 |
| Products | 10 / 11 / 11 | 91.0 / 99.2 / 96.4 | 82.0 / 88.1 / 86.1 | 98.9 / 112.9 / 102.9 |
| Article | 3 / 4 / 4 | 73.5 / 75.1 / 75.2 | 67.4 / 68.3 / 68.3 | 87.0 / 81.3 / 81.0 |

Six early WPS Products requests had 13 queries. The trace showed three
additional Action Scheduler queries. One response took 1,100.9 ms with
86.0 ms reported PHP time. The reason for that delay was not established.
On the article, the WPS blocks had medians of 69.9 and 80.5 ms. The spread
is larger than the difference between providers.

## Article follow-up

With the same three warm-ups and 75 samples per block, a dedicated A C C A
[300-request run](frontend-article.csv) gave the following results. This
follow-up was prompted by the slower WPS article p95 above.

| Metric | WPS Redis | Redis Object Cache alone |
|---|---:|---:|
| Queries on every measured request | 3 | 4 |
| Median HTTP | 75.42 ms | 78.05 ms |
| Median PHP | 69.39 ms | 70.90 ms |
| p95 HTTP | 87.11 ms | 88.64 ms |

The browser runs used headless Chromium at 1440 × 1000, signed in to the
same article. Each block used a fresh browser, three unmeasured navigations
and warm assets. Navigation Timing measured loadEventEnd from navigation
start. The browser test checked the article title, response status and Query
Monitor query count.

| Run | WPS median load | Till median load | WPS p95 | Till p95 |
|---|---:|---:|---:|---:|
| [A C C A, 15 per block](frontend-browser.csv) | 140.75 ms | 136.05 ms | 154.2 ms | 152.4 ms |
| [C A A C, 45 per block](frontend-reverse.csv) | 138.8 ms | 143.0 ms | 146.3 ms | 148.3 ms |
| All 240 completed loads | 139.1 ms | 142.2 ms | 149.0 ms | 148.3 ms |

With WPS deactivated, the last C block timed out during article navigation,
then during login on retry. OpenLiteSpeed reported missing LSAPI request
delivery notifications. I restarted OpenLiteSpeed and PHP workers without
configuration changes and repeated the block from the start. Only complete
blocks appear in the CSVs. The timeout cause is unresolved. The order,
worker restart and small timing differences limit browser speed conclusions.
The query reduction held across every completed block. Browser timing varied
and WPS did not lead every metric.

## Reproducing the checks

Use a disposable local installation with post-name permalinks, the seeded
article titled Article 01 and the plugins above. Set WPSC_TEST_URL to the
loopback HTTP root without a trailing slash and set WPSC_TEST_USER and
WPSC_TEST_PASSWORD for its test administrator. The benchmark requires
Query Monitor output in the response.

- Run `php tests/WordPress/redis-pages.php 15` once per HTTP block. For the
  long article run select just the article in the pages array and use 75.
- Run `node tests/WordPress/redis-browser.cjs --article` for one 15-load
  browser block. For the reverse-order run use 45 measured navigations.
- Run `wp --require=tests/WordPress/customer-meta.php eval 'echo "Done";'`
  on WPS Redis with the default store. The fixture creates a temporary
  user and compares warm values, row order and IDs with the stock store.
  It also checks duplicate updates, a forced read, metadata deletion and
  reinsertion, a late fill after eviction, user changes and cache clearing.
- A separate HTTP check added a real product for a customer, verified it
  in WooCommerce cart fragments, signed in with a fresh cookie jar and
  verified the cart and removal of the saved-cart flag.

## Verification

- All 137 installed plugin files matched the ZIP. The installed Redis
  drop-in matched the packaged copy.
- All 50 customer metadata checks passed, including a rerun after switching
  back from Memcached. Both backends passed 16 admin filter checks each.
  Cross-process tests passed 75 Redis and 71 Memcached checks. Query Monitor
  and the dashboard displayed request statistics with both backends.
- Local tests passed 24 module and hook checks, 11 adapter checks, 20
  maintenance checks and 21 taxonomy checks with each of Redis and built-in
  caching. Purging 100 REST entries used three queries.
- All 69 HTTP checks passed using the stock OpenLiteSpeed `lsapi-gzip`
  fixture. The generic fixture initially expected unmodified identity bytes
  where the server chose dynamic gzip. The LSAPI checks verify decompressed
  bytes, weak ETags and conditional requests. The 26 media checks passed on
  retry after a loopback timeout accompanied by another LSAPI notice.
- The 314-test PHP suite passed with and without GD. PHPStan, lint and six
  JavaScript suites passed. No WPS PHP fatal errors were logged. The lab
  logged blocked update checks, an Elementor deprecation and a failed
  test credential read during fixture setup. I recreated the cart test
  credentials before checking login and cart restoration.

ZIP SHA-256 `195ed0a4de45d81a5f4f8162eff7a3fb7def06669fec3fe8b44fe39916f2aacc`.
