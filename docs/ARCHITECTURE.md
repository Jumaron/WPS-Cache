# WPS-Cache architecture

## Design goals

The runtime remains dependency-free and compatible with WordPress drop-in
loading. Development tools may use Composer, but no `vendor/` directory is
required or shipped. Components receive configuration and collaborators through
constructors. Bootstrap owns request-level wiring and each subsystem owns its internal factories.

## Source layout

```text
WPS-Cache/
├── assets/                         Admin CSS and JavaScript
├── includes/                       Standalone WordPress drop-in templates
├── src/
│   ├── Admin/                      Admin page, actions, settings, metrics
│   ├── Bootstrap/                  Application and on-demand runtime services
│   ├── Cli/                        WP-CLI command boundary
│   ├── Cache/                      Cache registry and concrete cache layers
│   │   ├── Fragment/               PHP fragments and signed hole-punch endpoint
│   │   ├── Object/                 Redis and Memcached integrations
│   │   ├── Page/                   Static HTML page cache
│   │   ├── Rest/                   Anonymous REST response caching
│   │   └── ReverseProxy/           Varnish and Nginx integrations
│   ├── Config/                     Immutable settings and repository
│   ├── Contracts/                  Small module/processor contracts
│   ├── Infrastructure/             Filesystem, server headers, drop-in, wp-config I/O
│   ├── Integration/                Third-party compatibility boundaries
│   ├── Lifecycle/                  Activation, settings changes, deactivation
│   ├── Maintenance/                Database maintenance
│   ├── Monitoring/                 Local RUM, lab timing, and uptime checks
│   ├── Optimization/               Asset, HTML, navigation, and WP optimizers
│   ├── Scheduling/                 Preload and maintenance schedules
│   └── Support/                    Shared low-level implementation helpers
├── autoload.php                    Shared PSR-4 autoloader
├── uninstall.php                   Dependency-free uninstall routine
└── wps-cache.php                   Metadata, constants and bootstrap
```

Repository-only concerns live outside the distributable plugin:

```text
docs/       Architecture and engineering documentation
tests/      Zero-dependency unit and integration tests
tools/      Lint and deterministic build commands
dist/       Versioned ZIP archives and SHA-256 checksums
```

## Runtime flow

1. `wps-cache.php` validates PHP, defines paths/version, registers the PSR-4
   fallback autoloader, and invokes `Bootstrap\Application`.
2. `Application` loads one immutable `Settings` instance and registers the
   request hooks. `RuntimeServices` is created only for admin, WP-CLI, cron,
   settings changes and lifecycle work. The option-specific update callback
   resolves the effective multisite settings before notifying subscribers.
3. `CacheManager` boots and purges only modules that own cache state. CSS and
   JavaScript minifiers own their generated files. The Redis and Memcached
   adapters reuse the active drop-in for invalidation. Redis scans matching
   prefixes in batches, and Memcached advances namespace generations.
4. `PageCache` starts the outer response buffer. `FrontendOptimizer` starts an
   inner buffer during `template_redirect`. `FrontendOptimizer::fromSettings()`
   selects processors in execution order and delays creation until it receives
   an HTML document. REST and AJAX handlers register earlier. Page caching can
   be disabled without losing frontend optimization.
5. Activation and settings updates generate `runtime.php` for the standalone
   page-cache drop-in. Redis and Memcached share a selectable, mode-restricted
   early configuration boundary because `object-cache.php` loads before plugins
   and cannot read normal options safely. Only one persistent backend is active.
6. Filesystem, drop-in, and `wp-config.php` mutations are isolated in
   infrastructure services and guarded by ownership checks. The plugin does not
   write web-server configuration; upgrades only remove legacy owned blocks.
7. The lifecycle reconciler refreshes owned drop-ins once per version upgrade
   and removes early page-cache serving when that layer is disabled.
8. The page writer and standalone reader share a cache key format. The reader
   mirrors the runtime policies using generated scalar and list settings.
   Integration tests pass real files from the writer to the early reader.
   A targeted URL purge removes only matching variants. A post save also
   clears numbered pages of affected archives, preserving unrelated children.
9. Rendered-CSS and adaptive-image endpoints use same-origin paths, bounded
   payloads, daily HMAC signatures, immutable generated assets, and cache-owned
   directories. Browser profiles are split by page and device class.
10. Image work is local-first and provider-extensible. Encoder diagnostics report
   actual Imagick/GD/jpegtran/Ghostscript support rather than assuming codecs.
   Background work is bounded and resumable; the source-preserving mode creates
   delivery variants without rewriting originals.
11. External integrations are explicit adapters. S3-compatible media offload and
   OpenAI missing-alt generation are disabled by default, retain secrets on blank
   saves, omit credentials from exports, and permit wp-config.php constants.
12. Local RUM feeds learned above-fold media into delivery. PageSpeed provides
   optional Lighthouse lab data, while the local uptime job can emit a dead-man
   heartbeat so complete origin failure is externally observable.
13. Admin settings are split by screen in `Admin/Settings/Tabs`. Only the
    selected tab renders and requests its metrics. `SettingValues` normalizes
    submitted fields and `SettingsValidator` checks feature prerequisites.
14. `PreloadUrlProvider` traverses up to 250 sitemaps and deduplicates URLs
    before applying the limit. `PreloadClient` warms the same set of device
    variants for cron, admin and WP-CLI. Deactivation cancels queued batches.
15. `AtomicFileWriter` verifies configuration before a same-directory rename.
    Regenerable assets use a length-checked write. Failed replacements keep
    the existing target intact. Uninstall reuses the ownership and cleanup
    code used during activation and upgrades.

## Architectural rules

- Do not call the application singleton from feature code.
- Do not read `wpsc_settings` outside `Config` or narrowly scoped admin display
  code; pass `Settings` or normalized arrays through constructors.
- A `Module` registers hooks; a `Purgeable` owns cache state; an
  `HtmlProcessor` transforms a document. Implement only the contracts that
  describe real behavior.
- Drop-ins must remain procedural and dependency-free because WordPress loads
  them before normal plugin bootstrap.
- New filesystem writes belong in `Infrastructure` or a tested filesystem
  helper and should use atomic replacement.
- Every bug fix or module should include a unit or integration regression test.

## Quality and release commands

```bash
php tools/lint.php
php tests/run.php
php tools/benchmark.php
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=2G
php tools/build.php
```

The build is rejected if the plugin header, `WPSC_VERSION`, and WordPress.org
`Stable tag` do not match. ZIP entries are sorted and use a fixed timestamp,
making repeated builds byte-for-byte reproducible.
