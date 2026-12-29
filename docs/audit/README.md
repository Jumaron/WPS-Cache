# WPS-Cache 0.4.0-dev.3 feature review

[Function index](functions.md) · [Local verification](verification.md) · [Staging checklist](../STAGING.md)

For changes since this review see [0.4.0-dev.4 HTTP profiling, live Redis and Memcached tests](http-hits.md).

The review covers the distributable plugin, including drop-ins, lifecycle files, PHP callbacks, admin scripts and scripts emitted into public pages. Each feature note describes where the technique helps, how its implementation changed or why it was kept, and what still depends on the host. A synthetic timing is local to the fixture and cannot establish a universal fastest implementation.

## Choosing features

| Area | Recommendation |
|---|---|
| [Public pages, private templates and lifecycle](page-cache.md) | Cache public responses by default. Share one device variant only if the theme serves identical markup. Leave session reuse off until the exact signed-in templates have been reviewed. |
| [Persistent object caches](object-cache.md) | Use one verified Redis or Memcached service for repeat object reads. Measure the effect of network latency. Keep the existing backend if another plugin owns it. |
| [Proxies, edge and headers](proxies.md) | Enable only the actual infrastructure and mirror origin exclusions there. Invalidation at the origin alone cannot recall downstream entries. |
| [REST responses and fragments](rest-fragments.md) | Opt in for public, predictable reads. Keep authenticated or dynamic data outside shared responses. |
| [Preloading, expiry and database cleanup](scheduling.md) | Warm the working set within the host's capacity. Sweep expired pages in batches. Review data retention before enabling deletion. |
| [Local CSS and JS](assets.md) | Keep dependencies and script execution attributes. Measure the effect of minification. Combine only on a demonstrated benefit. |
| [HTML and measured CSS](html.md) | Start conservatively. Test delayed scripts, dynamic UI and measured CSS against actual themes and device groups. |
| [Fonts, hints and CDN](fonts-cdn.md) | Prioritize a small set of important resources. Localize only approved assets and verify CDN availability. |
| [Image processing](image-processing.md) | Back up originals. Prefer additional formats when keeping originals unchanged is important. Verify codecs and memory budgets. |
| [Media delivery](media-delivery.md) | Preserve browser width choices and loading hints. Use adaptive generation only when existing sizes are insufficient. |
| [Storage and alt-text providers](providers.md) | Enable explicitly with appropriate credentials. Check storage availability and review generated text. |
| [WordPress features and navigation](wordpress-tweaks.md) | Keep core behavior until an unused feature or workflow has been identified. Evaluate speculative requests against server load. |
| [Monitoring](monitoring.md) | Distinguish cached traffic, synthetic tests and visitor samples. Set sampling and retention for the site's traffic. |
| [Settings and transfer](settings.md) | Use the safer preset first. Review service endpoints, redacted values and any network override before rollback. |
| [Admin screens and WP-CLI](admin-cli.md) | Use the dashboard for individual actions and scheduled or CLI workflows for longer jobs. |

## Upgrading from an earlier development build

1. Back up the database, configuration, drop-ins and originals. Use a disposable staging copy. Verify the canonical scheme, host, port and proxy setup.
2. Allow the upgrade to refresh owned drop-ins. Check the owner and contents of `WP_CACHE` if earlier releases changed the configuration without a marker. Foreign drop-ins stay in place. Shared WordPress networks defer public reads until WordPress resolves the site.
3. Check signed-in roles and `WPSC_PRIVATE_CACHE_DIR`. This version actually reuses eligible templates for up to five minutes per login session. Disable reuse for time-sensitive or personalized templates. [Developer controls](../DEVELOPER_API.md#signed-in-templates).
4. Plan for a cold object-cache namespace. Old keys can persist until their TTL, eviction or a scoped cleanup by the operator. Avoid flushing shared stores.
5. Regenerate needed image variants from verified originals. New names retain the full original extension. Earlier sibling files can be independent uploads. Keep those files until ownership has been established.
6. Re-run signed previews for measured CSS on each page and device group. Check fonts, exclusions and endpoint credentials after import. Clear affected caches including upstream copies, then warm representative URLs and test both signed-out and signed-in traffic.
