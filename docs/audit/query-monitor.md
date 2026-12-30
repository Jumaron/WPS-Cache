# Query Monitor verification for 0.4.0-dev.15

## Reproduction and fix

Query Monitor 4.2.0 reported “No stats available” alongside “Persistent
object cache in use” with the dev.14 WPS Redis drop-in. That drop-in did
not expose WordPress's public cache_hits and cache_misses properties.
Persistent reads already worked. In an early Media Library comparison
with WooCommerce and Elementor, repeat requests took 165 SQL queries with
the default WordPress cache and 21 with the dev.14 Redis drop-in.

Both WPS drop-ins now count each valid single read and each distinct valid
key in a bulk result. A stored false or null counts as a hit. Forced reads
are counted even when Redis can reuse the decoded data. Statistics are
request-local integers and generate no extra backend operations. A runtime
flush clears items and preserves the request counters.

The dashboard snapshots these counters when it renders. It separates
persistent hits from hits in PHP memory and displays server-wide totals
separately. The server percentage covers all clients, can be up to five
minutes old, and is omitted if no server reads are available. Query Monitor
collects its own snapshot later in the request and can show different
counts. Neither percentage measures SQL statements avoided.

## Final test

A disposable OpenLiteSpeed 1.9.6 installation ran WordPress 7.2, PHP
8.4.29, MariaDB 11.4, Redis 8.12.2 and Memcached 1.6.47. Query Monitor
4.2.0, WooCommerce 11.4.2 and Elementor 4.4.5 were active. The Media
Library contained twelve attachments. All 135 installed plugin files
matched the ZIP. Updating the plugin replaced its own Redis drop-in.

Four successive authenticated requests to the Media Library list view
after purging each configuration gave these Query Monitor counts.

| Configuration | First | Second | Third | Fourth |
| --- | ---: | ---: | ---: | ---: |
| WordPress in-memory cache | 149 | 149 | 149 | 149 |
| WPS Redis | 18 | 8 | 8 | 8 |

The last Redis request showed 5,482 hits and 148 misses in Query Monitor.
The default WordPress cache itself showed 5,622 hits and 354 misses
on its fourth load. A high in-memory hit rate alone does not demonstrate
cross-request caching. Separate checks with Memcached also reported
hits and misses and reached eight queries on the second load.

After evicting a test post, get_post() issued one SQL query in the first
process and recorded one Redis hit with zero SQL queries in the next.
Updating the post in another process returned the new title on the next
read. The real backend fixtures passed 75 checks for Redis and 71 for
Memcached. The 314-test PHP suite passed twice. PHPStan, lint, JavaScript
checks and the browser tests passed. A login attempt timed out while
OpenLiteSpeed logged PHP worker saturation. After a local service restart
the browser runs completed without changing worker settings.

In the local SQL trace, Elementor checked its background queue and event
table directly. Other queries included Action Scheduler, WooCommerce
notes, WordPress media type and month filters, and pending comments.
Object caching cannot safely substitute stale data for arbitrary SQL.
Background jobs change between runs, so compare like-for-like under
similar load. These measurements cover the local site only. The user's
host and full set of plugins were not tested.

## Repeat the checks

Use a disposable English loopback WordPress with the plugins above,
dashboard metrics enabled and the chosen WPS drop-in active. Provide
WPSC_TEST_URL, WPSC_TEST_USER and WPSC_TEST_PASSWORD for a local
administrator and make playwright-core available to Node. Run the
matching command after each backend switch.

```sh
node tests/WordPress/query-monitor.cjs Redis
node tests/WordPress/query-monitor.cjs Memcached --list
```

The test checks the dashboard arithmetic, phone layout and Query Monitor's
visible summary. The seed and verify phases of tests/WordPress/object-cache.php
exercise cross-request reads, mixed local and remote results, expiration
and bulk reads across the 512-key boundary.
