# Contributing to WPS-Cache

Use PHP 8.3 or later and keep runtime code dependency-free. The
[architecture guide](docs/ARCHITECTURE.md) maps the modules and hook order.

## Local checks

```bash
php tools/lint.php
php tests/run.php
for script in WPS-Cache/assets/js/*.js; do node --check "$script" || exit 1; done
```

With Composer development dependencies installed, run `composer check` for
lint, tests and PHPStan level 5. A test name filters the suite, for example
`php tests/run.php DropIn`. Build tests use isolated directories.

## Changes to caching and performance

- Add a regression test for behavior changes. For page keys, exercise the
  writer and the standalone early reader together.
- Preserve drop-in ownership checks. Keep configuration and credentials out
  of logs, exports and generated public assets.
- Compare startup and standalone gzip hits with `php tools/benchmark.php /path/to/previous-checkout`.
  Record the PHP version and hosting environment for any HTTP measurements.
- Build with `php tools/build.php` and follow the [staging checklist](docs/STAGING.md)
  before deploying. Only the contents of `WPS-Cache/` ship in the ZIP.
