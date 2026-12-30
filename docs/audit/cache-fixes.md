# Cache regression checks for 0.4.0-dev.19

## Findings

| Scenario | dev.18 | dev.19 |
|---|---|---|
| A second Redis client evicts a post, then the first client adds a fresh copy using wp_cache_add_multiple | Add returned false. The first client saw the old post and Redis had no entry. | Add returned true. Both clients read the new post. |
| A second Memcached client flushes a group and replaces one of two entries | Forced single and bulk reads still returned the old values. | The updated key returned the new value and the deleted key missed. |
| Another client clears the Memcached namespace | A forced read could use an obsolete prefix. A runtime reset also retained old prefixes. | Forced reads and runtime resets pick up the current generation. |
| A plugin declares a previously populated site-local group global, then switches blogs | The first site's in-memory value was available after the switch. | Both drop-ins discard the old local copy. Explicitly shared entries remain available after switching back. |
| The homepage first returns HTTP 200 MISS and the repeat returns HTTP 503 HIT | The error response replaced the original measurement and showed HIT. | The original measurement remains visible with an HTTP 503 warning and the repeat details. |

The Redis path now asks the server to perform conditional adds for all
posts in the batch. Memcached uses one extra metadata lookup on forced
reads to check both generation keys. Ordinary request-local reads retain
their fast path. No comparative speed benchmark was run for this build.

## Environment and checks

Docker did not respond to its status check. Verification used a fresh
loopback installation of WordPress 7.2 on Apache 2.4.58, PHP 8.3.36,
MariaDB 10.4.32, Redis 8.12.2 and Memcached 1.6.8. The local site was
upgraded from dev.18 using the new ZIP. All 137 packaged files matched
both the installed plugin and the workspace sources.

- The PHP suite passed all 317 tests in each of two PHP configurations.
  PHPStan, 224-file PHP lint, JavaScript syntax checks and six JS suites passed.
- Separate WordPress processes passed 75 Redis checks and 71 Memcached
  checks. Each backend passed 24 post-count checks and 16 admin list checks.
  The WooCommerce metadata fixture passed 50 checks.
- The homepage fixture verified a cold request, a warm hit and simulated
  failures for a transport timeout and HTTP 503. Chromium verified a real
  homepage hit and the simulated error display at 1440 and 390 pixels.
  The WordPress HTTP fixture passed 67 checks.
- After single-site testing, the disposable installation was converted to
  a two-site network. Each object cache passed 12 multisite checks,
  including late group registration and forced reads across site switches.

The test services were stopped. No preview site changes were made.

ZIP SHA-256 `82e7a3128c78be0ac9e5d28c27e3917333bedbba0b6f15a493a400d173e61a42`.
