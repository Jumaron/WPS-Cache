# Redis bulk performance in 0.4.0-dev.7

On the local WordPress site, reading 64 unchanged arrays took **21.5% less
time at the median** and **28.5% less at p95** than Redis Object Cache 3.1.2
by Till Krüss. Adding 64 new arrays took **39.5% less at the median** and
**35.8% less at p95**. Both were slower at p95 in
[the previous comparison](compatibility-redis.md).

WPS Cache recorded lower pooled medians for all 19 original measurements
and lower p95 for 18 of them. Single-key deletion was 6.1% slower at p95.
Using 5% as a practical margin for small differences, WPS led on 17 medians
and 16 p95 measurements. Treat smaller differences as close on this host.

To check timing variation, pair adjacent passes within each series. WPS had
lower median times for both target operations in all 12 pairs and lower p95
in 11 of 12 pairs for each. The median of the per-pair time savings was
22.5% for repeated reads and 38.9% for adds. The full article rendered in
138.457 ms versus 148.247 ms at the pooled median with page caching bypassed.

## Original 19 measurements

Times are in microseconds per API call except for HTTP in milliseconds.
ROC means Redis Object Cache 3.1.2. The [raw 24-pass results](redis-bulk-samples.csv)
include the full measured series. The last row of each pass has only an HTTP
sample. P95 for a repeated operation is the 95th percentile of round averages,
which can hide variation within a round.

| Operation | WPS p50 | ROC p50 | Time saved | WPS p95 | ROC p95 | Time saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Request-local read | 0.304 | 0.842 | +63.9% | 0.325 | 0.980 | +66.8% |
| Request-local read ×64 | 5.580 | 45.998 | +87.9% | 5.796 | 52.490 | +89.0% |
| Get string | 133.572 | 141.235 | +5.4% | 180.970 | 187.202 | +3.3% |
| Get array | 138.458 | 143.105 | +3.2% | 172.488 | 184.885 | +6.7% |
| Miss | 134.395 | 139.553 | +3.7% | 166.922 | 179.135 | +6.8% |
| Get arrays ×64 | 287.408 | 366.142 | +21.5% | 340.833 | 476.892 | +28.5% |
| Set string | 132.405 | 146.623 | +9.7% | 182.498 | 200.257 | +8.9% |
| Set array | 136.560 | 145.340 | +6.0% | 178.267 | 197.863 | +9.9% |
| Replace | 136.393 | 147.328 | +7.4% | 182.550 | 191.603 | +4.7% |
| Set strings ×64 | 340.833 | 636.883 | +46.5% | 492.917 | 732.400 | +32.7% |
| Get strings ×64 | 278.267 | 303.000 | +8.2% | 347.092 | 368.100 | +5.7% |
| Set arrays ×64 | 403.142 | 643.992 | +37.4% | 464.083 | 731.125 | +36.5% |
| Increment | 146.745 | 279.623 | +47.5% | 193.555 | 346.323 | +44.1% |
| Decrement | 143.450 | 270.028 | +46.9% | 191.558 | 339.100 | +43.5% |
| Delete ×64 | 402.000 | 458.500 | +12.3% | 486.300 | 539.600 | +9.9% |
| Add arrays ×64 | 498.200 | 823.400 | +39.5% | 603.200 | 939.700 | +35.8% |
| Add | 142.500 | 151.500 | +5.9% | 231.500 | 269.100 | +14.0% |
| Delete | 122.100 | 144.800 | +15.7% | 210.700 | 198.500 | -6.1% |
| Article HTTP (ms) | 138.457 | 148.247 | +6.6% | 158.405 | 183.591 | +13.7% |

## Additional bulk measurements

The original 64-array read repeats the same rows within a request, and the
original add starts with every key absent. These [additional individual
calls](redis-bulk-individual.csv) distinguish the first decode and the cost
of an unexpected key collision. Times are in microseconds per 64-key call.

| Operation | WPS p50 | ROC p50 | Time saved | WPS p95 | ROC p95 | Time saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Add 64 new keys | 556.400 | 877.000 | +36.6% | 819.000 | 1139.200 | +28.1% |
| First read after runtime flush | 540.400 | 439.500 | -23.0% | 709.400 | 808.900 | +12.3% |
| Revalidate unchanged arrays | 331.100 | 403.000 | +17.8% | 452.800 | 500.400 | +9.5% |
| Add 32 new and 32 existing | 1002.300 | 745.900 | -34.4% | 1368.300 | 935.300 | -46.3% |

The first read after a runtime flush was **23.0% slower at the median**.
It includes authentication and decoding, plus checking which arrays can be
safely reused. Revalidation of unchanged values was faster. A batch with
32 existing keys unknown to the caller was **34.4% slower at the median**.
Preserving separate add results in that case requires another request after
the atomic add is rejected. Sites with many such collisions may see less
benefit. These results rule out a blanket speed claim.

## Single-key delete check

The original suite times one deletion per round. Each twelve-pass series
separately had a slightly lower WPS p95, yet the pooled p95 was higher
(210.7 versus 198.5 µs). That discrepancy prompted a separate larger check.
Eight passes in W R R W R W W R order each used 50 warm-ups and 500 timed
deletes, with the same array added before each individual delete. Both
return values were checked and only the delete was timed using `hrtime(true)`.
Across [2,000 individual deletes per provider](redis-delete-samples.csv),
WPS measured 127.8 versus 139.5 µs at the median and 206.9 versus 217.0 µs
at p95. The small p95 difference changed direction between tests. These
additional samples are excluded from the original table.

## How the paths work

- **Adds and sets.** For groups of at least eight valid entries with the same
  positive expiry, phpredis can send one MSETEX request per chunk of up to
  512 entries. Redis introduced this command in 8.4. Its NX option succeeds
  only when every key is absent. [Redis command reference](https://redis.io/docs/latest/commands/msetex/)
- **Collisions.** WPS Cache skips the group command when a local entry suggests
  a collision. If Redis reports a collision on a previously unseen key, no
  keys have been added. WPS Cache then sends individual conditional writes
  through a pipeline, including for any remaining chunks. That preserves
  per-key results and avoids replacing the existing values. A remote-only
  collision can cost one additional round trip. Requests without an expiry,
  smaller groups and Predis use the existing pipeline.
- **Compatibility.** A server that rejects MSETEX as unknown or unauthorized
  uses the usual per-key commands. The client remembers the rejection for
  the rest of the request. An ambiguous response or timeout fails the batch
  without replay. No server version lookup or extra connection is needed.
- **Reads.** Forced reads always send MGET. The PHP worker can reuse a flat
  array when the entire signed byte string exactly matches one it already
  authenticated and decoded in this request. Nested objects, arrays and
  references are excluded. Changed rows must pass verification. Missing or
  corrupted rows invalidate the local entry. The lookup holds at most 256
  entries, 64 KiB of wire bytes and up to 32 fields per entry, plus PHP
  array overhead. Runtime and group flushes and multisite switches clear it.
  The serialized format and Redis namespace are unchanged from 0.4.0-dev.6.

## Reproduction and limits

The comparison used a disposable WordPress 7.2 single site on Windows, Apache,
PHP 8.3.36 with OPcache and Sodium, phpredis 6.4.0 and Redis 8.12.2 on loopback.
Memcached 1.6.8 and the PHP Memcached extension 3.4.0 were running as well.
Only one object-cache drop-in was enabled per pass. The local harness checked
the loaded provider and the file against the installed package on each switch.

The [same procedure as 0.4.0-dev.6](compatibility-redis.md#how-to-repeat-the-comparison)
used two series of twelve passes with the provider order reversed in the
second series. Each provider has 132 measured rounds per operation, with two
warm-up rounds discarded per pass. API samples are round averages, and each
64-row batch counts as one call. The HTTP row uses 144 individual article
requests per provider, bypassing page caching and checking content and status.
The host varied in speed. Compare providers within this run. Absolute timings
from the previous release used separate runs.

For the additional test, run `wp eval-file /path/to/tests/WordPress/redis-bulk.php wps`
on the same loopback installation, or substitute `roc` for the other provider.
The eight-pass sequence is W R R W R W W R. Each pass discards the first ten
rounds, then measures 100 individual calls for each case. The first read
clears PHP runtime state and leaves Redis populated. The mixed batch has no
prior local knowledge of the existing keys. The harness validates the result
of each operation and deletes its own temporary keys.

Both tables use nearest-rank percentiles. Positive percentages show less
elapsed time with WPS Cache, calculated as `100 × (1 − WPS / ROC)`. These
measurements do not cover concurrent traffic, remote Redis, TLS, or cluster
topologies. Small differences can vary between runs.

## Verification

- 299 PHP tests in both configurations, PHPStan, 211 PHP files linted,
  JavaScript syntax checks and the five Node regression suites.
- Redis and Memcached running simultaneously on loopback. Each provider
  separately passed 67 object-cache checks on a single site and 68 on a
  two-site network. The [live fixture](../../tests/WordPress/object-cache.php)
  checks expiry across processes, a partial add with an existing key and
  63 missing keys, changed data during revalidation, isolation and purge.
- [Drop-in tests](../../tests/Integration/ObjectCacheDropInSafetyTest.php)
  cover tampering, references, nested objects, a collision across a
  1,024-key operation, ACL rejection, unsupported commands and ambiguous
  network failures.
- With Redis, Memcached and both internal backends off, each configuration
  passed 67 HTTP, 21 taxonomy, 26 media and seven multisite checks. Additional
  exercises covered signed-in session separation, targeted purge, 20 database
  maintenance checks and removal of 100 REST transients.
- Verified deactivation, uninstall, fresh activation, network profile sharing,
  import, export, rollback, signed previews, cancellation and preloading.
  Tested the normal interface, the Redis Object Cache lock and simultaneous
  page and object cache locks at 14 widths across all 12 admin tabs in
  Chromium, Firefox and WebKit. Touch and mobile devices were emulated.
- The guest run covered 640 warm requests across 32 articles, evenly split
  by desktop and mobile user agents and by gzip and identity encoding.
  Each response was a HIT with the expected article and encoding.
  Desktop medians were 15.02 ms for identity and 16.09 ms for gzip.
  Mobile medians were 15.26 ms for identity and 16.29 ms for gzip.
- Tested conflict handling with Cache Enabler, Redis Object Cache, Autoptimize,
  CDN Enabler, EWWW Image Optimizer, WP REST Cache and other local plugins.
  Existing cache files and data survived purge and WPS Cache reactivation.
  These tests use no external service accounts or production websites.
- An additional isolated Redis process with MSETEX unavailable verified
  phpredis fallback, conditional writes and changed data. This simulates
  an unavailable command on the installed server version.
- The test sites block outbound WordPress updates. Those checks logged
  warnings. Heartbeat Control logged an early translation notice during
  the compatibility tests.
