=== WPS-Cache ===
Contributors: Jumaron
Tags: caching, performance, HTML, Redis, Varnish
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.4.0-dev.22
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cache WordPress pages, optimize images and frontend assets, and monitor performance from one dashboard.

== Description ==
WPS-Cache enhances your WordPress site's speed with local-first caching, frontend optimization, media delivery, and operations tooling:
- **HTML Cache:** Delivers pre-rendered static pages.
- **Object Cache:** Selectable Redis or Memcached drop-ins accelerate WordPress object access.
- **Varnish Cache:** Handles HTTP-level caching for improved scalability.
- **Frontend and media:** Browser-measured critical CSS, JavaScript strategies, responsive/adaptive images, local encoders, fonts, and facades.
- **Operations:** Database cleanup, anonymous RUM, PageSpeed lab tests, uptime checks, WP-CLI, multisite, and deterministic configuration transfer.

== External Services ==
This plugin connects to external caching services to optimize performance:

- **Varnish Cache:**
  Purges and connection checks send the site host and requested paths to the configured endpoint. Use a trusted server and check its access logging policy. See the [Varnish Cache documentation](https://varnish-cache.org/).

- **Cloudflare (optional):**
  When explicitly enabled with an API token and zone ID, the plugin sends cache-purge requests and can synchronize one identified full-page Cache Rule. Requests go to `api.cloudflare.com`; review Cloudflare's terms and privacy policy before enabling it.

- **Google Fonts and approved external assets (optional):**
  Localization downloads only Google Fonts styles/files and exact CSS/JavaScript URLs entered by an administrator. Cached copies are served from this WordPress installation.

- **Gravatar (optional):**
  Local Gravatar caching downloads avatar images from official Gravatar hosts and stores them for seven days.

- **Google PageSpeed Insights (optional):**
  When an API key is configured and an administrator runs a lab test, the tested public page URL, device strategy, and API key are sent to `www.googleapis.com`. Review Google's terms and privacy policy before enabling it.

- **OpenAI vision (optional):**
  When both missing-alt generation and the built-in OpenAI provider are explicitly enabled, supported image bytes and an alt-text instruction are sent to `api.openai.com` using the administrator's API key. Only empty attachment alt fields are updated; API usage may incur cost. Review OpenAI's terms and privacy policy before enabling it.

- **S3-compatible storage (optional):**
  When media offload and the built-in adapter are enabled, original/thumbnail media bytes, object keys, signed request metadata, and delete requests are sent to the administrator-configured HTTPS object-storage endpoint. Credentials may instead be supplied through wp-config.php constants.

- **External uptime heartbeat (optional):**
  After a local uptime check, the plugin can send a small JSON status payload to an administrator-configured HTTPS dead-man monitoring URL. The receiving service is selected and governed by the administrator.

Real-user performance monitoring, image statistics, and uptime history stay inside the WordPress database. The RUM beacon samples anonymous paths and timing values; it does not intentionally store IP addresses, cookies, user IDs, or full query strings.

== Installation ==
1. Upload the `WPS-Cache` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Navigate to the "WPS Cache" settings page and configure your caching options.

== Frequently Asked Questions ==
= How do I configure external caching? =
Ensure that your Varnish server is properly configured and that the server details are correctly set in the plugin settings.

= Can I use this plugin on a live site? =
This plugin is currently experimental. We recommend testing in a staging environment first.

== Screenshots ==
1. Admin panel settings for cache management.
2. Front-end cache status indicator.

== Changelog ==
= 0.4.0-dev.22 =
* Fixed a missing script dependency when loading the dashboard with admin Heartbeat disabled. The session expiry dialog loads again when Heartbeat is restored.

= 0.4.0-dev.21 =
* Review and apply dashboard recommendations in one click. Locked settings are skipped and the usual settings history supports rollback.

= 0.4.0-dev.20 =
* Added guidance beside selected switches in both themes. Existing choices and defaults stay the same.

= 0.4.0-dev.19 =
* Refresh Memcached generations on forced reads and runtime resets after another worker clears the cache.
* Check Redis when adding posts in bulk, including posts evicted by another request.
* Discard site-specific entries when a cache group becomes global on multisite.
* Keep the original homepage measurement if the verification request returns an HTTP error.

= 0.4.0-dev.18 =
* Let the homepage lab check use the page cache and show both requests after an initial miss.
* Reuse post status counts on WordPress 7.2+ admin lists with a WPS object cache. Respect private-post permissions and refresh counts on post changes.

= 0.4.0-dev.17 =
* Reuse WordPress user metadata for signed-in WooCommerce customers on warm frontend reads with WPS Redis. Keep cart cleanup and background checks live.

= 0.4.0-dev.16 =
* Reuse admin date and media type filters with the WPS object cache. Refresh them when WordPress invalidates post data. Reduce work on Redis in-memory hits.

= 0.4.0-dev.15 =
* Report Redis and Memcached object-cache hits and misses to Query Monitor. Separate persistent and in-memory hits for the current page load from server-wide statistics.

= 0.4.0-dev.14 =
* Reuse preload connections for sitemaps and device variants. Run short, sequential dashboard batches on LiteSpeed to reduce PHP worker contention.
* Avoid delayed acknowledgements during Memcached bulk reads, including on existing persistent connections.

= 0.4.0-dev.13 =
* Keep WPS page caching active when deactivating W3 Total Cache removes the WordPress cache flag.
* Read Redis dashboard statistics from the active WPS drop-in with either Predis or PhpRedis.

= 0.4.0-dev.12 =
* Restore the WordPress page-cache flag after LiteSpeed releases page caching or saves unrelated settings.
* Refresh LiteSpeed's page cache when WPS Cache changes frontend output. Preserve the object cache and generated assets.
* Use weak validators when LiteSpeed can compress a cached identity response after PHP sends it.
* Fix adaptive image resizing on hosts that rely on Imagick for AVIF.

= 0.4.0-dev.11 =
* Identify locked features with a padlock and provider name in both themes. Group related warnings on each settings card.

= 0.4.0-dev.10 =
* Switch between light and dark mode on WPS Cache screens. Follow the device theme until a preference is saved in this browser.

= 0.4.0-dev.9 =
* Pause only overlapping operations in LiteSpeed Cache, W3 Total Cache and other supported optimizers. Keep independent controls available and retain shared exclusions.

= 0.4.0-dev.8 =
* Keep page and object cache locks independent. Check the page-cache switch in WP Fastest Cache and the separate object-cache settings in LiteSpeed Cache and W3 Total Cache.

= 0.4.0-dev.7 =
* Speed up Redis bulk adds and writes with a shared expiry. Reuse verified flat arrays when a fresh bulk read returns identical bytes.

= 0.4.0-dev.6 =
* Pause overlapping page, asset, media, delivery and maintenance features when another provider manages them. Retain the saved profile and protect existing drop-ins.
* Speed up Redis reads, batched writes and repeated post priming. With PHP Sodium available, serialized entries use compact authentication tags. Existing signed entries remain readable. Update all PHP workers together and keep Sodium availability consistent across them to avoid extra cache misses.

= 0.4.0-dev.5 =
* Lock both object-cache controls when Redis Object Cache is active or another provider manages the WordPress object cache.
* Show the conflict on Cache and Dashboard, and block conflicting settings, installations and connection checks.

= 0.4.0-dev.4 =
* Read uncompressed pages from a single open file and send cached responses before updating traffic counters.
* Keep compressed response validation and separate validators for each encoding.
* Start a fresh object-cache namespace when the connection changes. Switching back to a server no longer revives its old WordPress options.

= 0.4.0-dev.3 =
* Reorganize the settings screens, improve mobile controls and load only the active screen's assets.
* Defer image codecs and scheduled workers on ordinary page requests.
* Sweep expired pages in batches and keep fresh entries during scheduled maintenance.
* Separate public entries by canonical origin, defer multisite reads to the selected site and purge old category URLs and archive pages.
* Signed-in caching now reuses eligible templates for up to five minutes per login session. Review opted-in roles and WPSC_PRIVATE_CACHE_DIR before upgrading.
* Refresh owned drop-ins and preserve pre-existing WP_CACHE configuration. Persistent object keys start cold. Old entries remain until expiry, eviction or scoped operator cleanup.
* Restrict anonymous REST caching, preserve route checks and batch invalidation.
* Rebuild measured CSS profiles with a signed preview for each page and device group. Google Fonts localization is opt-in on fresh installs.
* Regenerate image variants from verified originals. New files append an extension such as photo.jpg.webp. Ambiguous older files are left untouched and are no longer selected automatically.
* Preserve responsive image candidates, refresh dimensions after optimization or restore and move avatar downloads to a background queue.
* Improve script scheduling, cache purges, monitoring, settings transfers and recovery from interrupted work.

= 0.4.0-dev.2 =
* Preserve REST links, batch invalidation, and keep password, session and cart requests out of public cache.
* Fix old permalink invalidation, draft cleanup, admin rollback, image variants and Redis counter behavior.
* Use --target for WP-CLI page purges and --file for image processing.
* Load enabled frontend processors and the active admin screen on demand.
* Share device-aware preloading across cron, admin and WP-CLI. Traverse WordPress sitemap indexes once.
* Refresh owned drop-ins, batch object-cache reads and narrow page invalidation.
* Keep settings history, media manifests and existing third-party drop-ins intact during maintenance.

= 0.3.1 =
* Completely redesigned the WordPress admin experience with a polished responsive application shell, clearer navigation groups, modern setting cards, improved typography, and mobile drawer navigation.
* Added progressive disclosure throughout the settings UI so dependent controls appear only when their parent feature or mode is enabled, while preserving saved configuration when features are temporarily disabled.
* Added functional CSS and JavaScript combine exclusions, clearer setting guidance, accessible control states, reduced-motion support, and unsaved-change feedback.

= 0.3.0 =
* Completed the B-F market expansion: selectable Memcached, browser-measured critical/used CSS, fragment hole punching, JavaScript delay strategies, adaptive images, above-fold learning, CSS image-set delivery, and background image queues.
* Expanded local image/font processing with variant-only mode, smart compression/crop, jpegtran, Ghostscript, FontTools, automatic localized-font preloads, and Google Fonts glyph subsets.
* Added built-in S3-compatible media offload, opt-in OpenAI missing-alt generation, official PageSpeed/Lighthouse lab reports, and external uptime heartbeats with protected credentials and privacy disclosures.
* Added regression coverage and a complete 0.3.0 staging acceptance checklist.

= 0.2.0 =
* Added canonical query/device cache policies, per-URL purge, sitemap preload batches, stale rebuild locking, REST caching, and Nginx/Cloudflare integrations.
* Added HTML/resource delivery, responsive media, local image processing with backup/restore and WebP/AVIF, Script Manager rules, monitoring, WP-CLI, and multisite controls.
* Reorganized the admin application into capability-focused navigation with diagnostics, presets, safe preview mode, import/export, and rollback.

= 0.1.1 =
* Stopped writing Apache/LiteSpeed directives to `.htaccess` on activation.
* Added ownership-scoped cleanup for server rules created by older releases.
* Kept page-cache delivery portable through the existing PHP drop-in.

= 0.1.0 =
* Rebuilt the plugin around modular cache, optimization, lifecycle, and infrastructure services.
* Added independent frontend optimization, automated tests, static analysis, and deterministic release builds.
* Fixed cache lifetime propagation and early WooCommerce/session bypass rules.

= 0.0.4 =
* Full rework.

= 0.0.3 =
* Initial release with HTML, Redis, and Varnish caching support.
* Added real-time cache performance metrics.
* External services documentation added.

== Upgrade Notice ==
= 0.4.0-dev.5 =
Leave your existing object-cache provider in place. WPS Cache can serve cached pages independently. Review the 0.4.0-dev.4 upgrade notice when upgrading from earlier builds.

= 0.4.0-dev.4 =
The plugin refreshes its owned drop-ins. Expect a cold object cache. On multi-node sites share the same generated object-runtime.php across nodes. Review old persistent keys before scoped cleanup.

= 0.4.0-dev.3 =
Back up the site and original media. Review the changelog for object keys, private sessions, CSS profiles and image regeneration. Test this development build on staging.
= 0.4.0-dev.2 =
Development build. Test upgrades and cache invalidation on staging before deployment. Check the selected object-cache backend after upgrading.

= 0.3.1 =
Introduces the redesigned responsive admin interface and smart conditional settings. Existing saved configuration is preserved.
= 0.3.0 =
Adds optional external-service integrations and a selectable Memcached drop-in. Review privacy/cost settings and test object-cache switching on staging.
= 0.1.1 =
Prevents shared-host HTTP 500 errors caused by restricted `.htaccess` directives.
= 0.1.0 =
Architecture rebuild. Test on staging and clear all cache layers after upgrading.
= 0.0.4 =
Clear Cache on update!
= 0.0.3 =
This is the first release. Ensure you test thoroughly on a staging environment before deploying to production.
