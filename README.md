# WPS-Cache

WPS-Cache is an experimental, dependency-free WordPress performance plugin with
canonical static HTML caching, selectable Redis/Memcached object caching,
Varnish/Nginx/Cloudflare purging, browser-measured frontend optimization,
adaptive/local image processing, optional S3/OpenAI integrations, database
maintenance, monitoring, and WordPress bloat controls.

The plugin separates WordPress bootstrap, configuration, cache layers,
HTML processing, infrastructure mutations, integrations, schedules, maintenance,
and admin code. See [the architecture guide](docs/ARCHITECTURE.md) for the object
graph and contribution boundaries.

With Redis Object Cache already active, leave it in place. WPS Cache
0.4.0-dev.5 locks its own Redis and Memcached controls and keeps page
caching available. See [conflict checks](docs/WORDPRESS_TESTS.md#object-cache-ownership)
and [0.4.0-dev.4 HTTP performance and live backend results](docs/audit/http-hits.md).
The earlier [0.4.0-dev.3 feature review](docs/audit/README.md) includes the
[function index](docs/audit/functions.md), upgrade considerations and
[local WordPress results](docs/audit/verification.md).

See the [developer API](docs/DEVELOPER_API.md) for hooks, fragments and WP-CLI,
the [staging checklist](docs/STAGING.md) for acceptance testing and the
[historical market comparison](docs/MARKET_COMPARISON.md) for the 0.3.0 audit.

> This plugin is experimental. Test releases on staging before production use.
> Upgrading to 0.4.0-dev.4 refreshes owned drop-ins and starts a cold object
> cache. Use one shared generated `object-runtime.php` across web nodes.
> Back up the site and verify exclusions, backend selection and purging.

## Requirements

- WordPress 6.3 or newer
- PHP 8.3 or newer
- Optional: phpredis for persistent Redis caching
- Optional: php-memcached for persistent Memcached caching
- Optional: Varnish for reverse-proxy caching
- Imagick/GD and server codecs support image processing. Optional jpegtran, Ghostscript and pyftsubset
  unlock exact lossless JPEG, vector-preserving PDF, and WOFF2 subsetting paths
- Any web server supported by WordPress. Page-cache hits are served by the
  dependency-free PHP drop-in without changing server configuration

## Repository layout

```text
WPS-Cache/   Distributable WordPress plugin
docs/        Architecture documentation
tests/       Unit and integration tests
tools/       Lint, performance measurement and deterministic builds
dist/        Versioned release ZIPs and checksums
```

## Development

The runtime uses its own small PSR-4 autoloader and ships without dependencies.
These commands run without Composer.

```bash
php tools/lint.php
php tests/run.php
php tools/benchmark.php
php tools/build.php
```

Optional static analysis uses Composer development dependencies.

```bash
composer install
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=2G
```

To run one group, pass a name such as `php tests/run.php Preload`. Tests use
WordPress doubles and isolated PHP processes for plugin startup, uninstall and
standalone drop-ins. Test archives are built under `tests/.tmp/`.

For a before/after comparison, run `php tools/benchmark.php /path/to/previous-checkout`.
It alternates fresh PHP processes and reports the median of 15 samples per
checkout after warmup. Timing starts before `Application::boot()` and stops
after `plugins_loaded`. A separate sample loads the standalone drop-in with
metrics enabled, serves a precompressed page and checks the exact response
bytes. PHP startup, WordPress core, the database and network are excluded.
See [local WordPress tests](docs/WORDPRESS_TESTS.md) for the HTTP comparison,
the database results, and instructions to rerun both sites on loopback.

The release builder validates version consistency and creates a
byte-for-byte reproducible ZIP plus SHA-256 checksum in `dist/`.

## Installation

1. Build or download `dist/wps-cache-<version>.zip`.
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Upload and activate the ZIP.
4. Configure **WPS Cache** in the WordPress admin.

Activation prepares the runtime cache directories, safely installs the owned
`advanced-cache.php` drop-in, and enables `WP_CACHE` when possible. It does not
write `.htaccess`; upgrades remove blocks created by older WPS-Cache releases.
Existing third-party drop-ins are never overwritten.

## License

GPL-2.0-or-later.
