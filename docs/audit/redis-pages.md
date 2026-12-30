# Redis page benchmarks for 0.4.0-dev.16

## Scope

I compared WPS Cache with Till Krüss’s Redis Object Cache 3.1.2 on the same
local, single-site installation. OpenLiteSpeed 1.9.6 ran eight web workers
and ten PHP children with WordPress 7.2, PHP 8.4.29, PhpRedis 6.3.0, MariaDB
11.4 and Redis 8.12.2 over loopback. WooCommerce 11.4.2, Elementor 4.4.5
and Query Monitor 4.2.0 were active throughout. The site had 34 published
posts, 13 attachments (12 images plus the WooCommerce placeholder)
and 12 simple products. Both providers used the same
Redis instance and database. Other tenants and external traffic were absent.

- **WPS** uses the WPS Redis drop-in.
- **Till** uses Redis Object Cache with WPS Cache deactivated.
- **Till with WPS** keeps WPS Cache active for other features while Redis
  Object Cache owns the only object-cache drop-in. WPS object caching and
  its admin filter cache are off in this configuration.

The dev.15 pilot with both plugins available tied on query count for all
five pages. With WPS Redis, Posts took a median 104.7 ms compared with
98.8 ms for Till with WPS in that short run. Individual timings varied
between runs. These are end-to-end plugin comparisons, including differences
in admin bar markup, Query Monitor integration, and other plugin work.
They cannot isolate the time saved by one line of code.

## Changes

The Redis drop-in handles known valid request-local hits before checking
for blank keys. The admin integration reuses the attachment MIME types and
date selector data through WordPress filters with the WPS object cache.
This covers Media Library list and grid views and the month selector on
other post list tables. It does not intercept arbitrary SQL. Live
WooCommerce scheduler work, Elementor queue checks, comment moderation
and WooCommerce notes still run.

Entries use separate users, post types, list, trash and media modal keys.
The WordPress posts change timestamp invalidates old results, with a
15-minute expiration as a fallback. The cache respects earlier filter
overrides and keeps localized month labels out of the stored data.
Separate Redis and Memcached tests exercised creation, editing, deletion, trash,
user separation, localized labels, other plugin overrides, and empty
results. The warm-list test clears request memory first so it reads from the backend.

## Results

WPS had lower median HTML response times on all five pages in this lab.
The four admin screens issued fewer queries. The article tied. These
figures describe warm requests on a local machine. They do not predict
an individual production site's response time.

| Page | WPS queries | Till queries | WPS ms | Till ms | Till with WPS ms | WPS time reduction vs Till |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Media Library list | 6 | 8 | 74.45 | 80.77 | 81.10 | 7.8% |
| Media Library grid | 5 | 6 | 70.96 | 73.59 | 75.32 | 3.6% |
| Posts | 8 | 9 | 90.31 | 97.84 | 99.91 | 7.7% |
| Products | 10 | 11 | 97.52 | 104.65 | 107.75 | 6.8% |
| Article | 4 | 4 | 75.24 | 80.73 | 82.05 | 6.8% |

The query columns use the stable second series. Both configurations using
Till's plugin had identical query counts in that series. Timings use all
60 measured responses per page and configuration. Comparing only the
second series gives the same ordering between WPS and Till on all five
pages.

| Page | WPS median PHP ms | Till median PHP ms | WPS p95 HTTP ms | Till p95 HTTP ms |
| --- | ---: | ---: | ---: | ---: |
| Media Library list | 66.36 | 70.94 | 83.51 | 102.81 |
| Media Library grid | 62.96 | 64.40 | 80.96 | 82.79 |
| Posts | 82.83 | 89.11 | 96.57 | 103.81 |
| Products | 88.11 | 93.68 | 103.06 | 117.24 |
| Article | 69.22 | 73.24 | 82.77 | 88.65 |

## Media Library browser test

In a separate [Chromium comparison](redis-browser.csv), median load time
through the browser load event fell from 341.55 ms with Till alone to
322.55 ms with WPS, a 5.6% reduction. The p95s were 351.6 and 331.4 ms
respectively. All 30 WPS requests returned 13 items and six queries, and
all 30 Till requests returned the same number of items and eight queries.

The [browser runner](../../tests/WordPress/redis-browser.cjs) uses a
1440 × 1000 desktop window, a fresh browser session per block, and three
warm-up navigations followed by 15 measured visits. Block order was
WPS, Till, Till, WPS. External hostnames were blocked. Each sample
measures the time through loadEventEnd, including local scripts and styles
with a warm browser cache. This does not include work that runs later,
such as background AJAX requests.

## Method and limitations

The [HTTP runner](../../tests/WordPress/redis-pages.php) signs in as a local
administrator and times serial GETs with identity encoding, using a fresh
cURL cookie session per block. It requires HTTP 200, complete HTML,
Query Monitor data, persistent object caching and no page-cache hit or
database error. HTTP time is cURL's total response time through the last
byte of the HTML. PHP time and query count come from Query Monitor. Static
asset downloads, JavaScript execution, browser paint, and subsequent AJAX
requests are outside the measurement.

Each block used one provider. After switching I checked the active drop-in,
ran any pending Action Scheduler migration, and cleared the object cache
on this isolated site. Each route received three unmeasured warm-ups and
15 measured requests. List and grid requests were grouped to avoid writing
the user's view preference on every request. The first six blocks ran WPS,
Till with WPS, Till, Till, Till with WPS, WPS. The next six reversed the
provider order. The [raw results](redis-pages.csv) keep every measured
request, including slow outliers. Each provider has 60 samples per page,
300 total. All 900 measured responses are included.

Two scheduled WooCommerce jobs completed during block five. From then on
the Products page issued three fewer job queries whichever provider was
active. For comparable query counts use the stable second series, blocks
7–12. That series gives 30 samples per provider per page. The first series
is retained so that the effect of this change is visible. Medians use the
average of the two middle observations and p95 uses the nearest rank.

To repeat, use a disposable loopback installation with the same plugins,
fixtures, post-name permalinks, and an English administrator. Seed articles
with tests/WordPress/seed.php and include products so WooCommerce displays
its product list. Make sure setup redirects and data migrations have
finished. Choose one provider and verify its Redis connection. With
WPSC_TEST_URL set to the HTTP root on 127.0.0.1 without a trailing slash,
set WPSC_TEST_USER and WPSC_TEST_PASSWORD for the local administrator.
Run `php tests/WordPress/redis-pages.php 15` for one block. The test
prints only timing, size and count fields. Run
`wp eval-file tests/WordPress/admin-lists.php --user=1` for the
invalidation fixture with a WPS object cache active.

## Verification

- All 136 installed plugin files matched the release ZIP.
- Redis and Memcached each passed 16 admin list correctness checks.
- Separate-process cache fixtures passed 75 Redis checks and 71 Memcached
  checks. The Query Monitor browser test confirmed active request statistics.
- The 314-test PHP suite passed in both local configurations. PHPStan, lint
  and all six JavaScript suites passed.

The lab blocked external requests. WordPress update checks logged warnings
about that restriction. A temporary read profiler had a type error on an
integer key in an exploratory run. It was corrected and removed before any
release measurements. No profiler code is present in the ZIP.

ZIP SHA-256 `d6c731620876b08e7e0c51d42d7e999187e6572770afe9c55f405862d2b9f9f5`.
