# Administration and WP-CLI

Keep one server-rendered screen per request, standard WordPress forms and shared services for browser and command-line actions. The [settings audit](settings.md) covers validation, transfers, presets and rollback. The [monitoring audit](monitoring.md) covers analytics, reporting and lab endpoints.

## Screens and controls

| Code | Decision and implementation |
|---|---|
| `AdminPanelManager::__construct`, `registerAdminMenu`, `registerAdminBarNode`, `renderAdminPage`, `settings`, `tab` | Retain `manage_options`, the toolbar shortcut and confirmed purge link. Instantiate only the requested tab. Dashboard reports effective network settings. Site forms edit the saved local profile and show a warning while a network override is active. |
| `enqueueStyles`, `enqueueAssets` | Scope assets to the [current admin screen](https://developer.wordpress.org/reference/hooks/admin_enqueue_scripts/). Load base CSS plus Dashboard or settings CSS, deferred `admin.js` and at most one action script. Send AJAX or REST configuration only where needed. |
| `TabManager::__construct`, `getCurrentTab`, `heading`, `url`, `renderSidebar`, `Icon::svg` | Keep stable tab keys and direct URLs. Use one navigation list for headings, search terms and active-page state. Unknown and malformed keys fall back to Dashboard. Use local decorative SVGs. |
| `NoticeManager::key`, `add`, `renderNotices` | Retain at most ten notices per administrator for 60 seconds. Consume them on display, filter message markup and announce errors separately from routine status. |
| `SettingsRenderer::__construct`, `purgeButton`, `formStart`, `actionNonce`, `formEnd`, `renderCard`, `renderConditionalGroup` | Preserve `options.php` submission and separate action forms. Avoid duplicate nonce IDs, render initial visibility on the server and keep valid hidden preferences. |
| `renderToggle`, `renderRadioGroup`, `renderInput`, `renderTextarea`, `attributes` | Associate labels and help text with controls. Preserve switch off values, escape output and leave saved password values out of the markup. |
| `SettingsTab::render` and tab implementations | Keep a single owner for each form setting. Cache groups preloading and object storage. Cache delivery groups variants, proxies, URL purge and copyable server rules. CDN & edge covers asset origins and Cloudflare. CSS & JavaScript shares exclusions across minification and combining. HTML & fonts groups rendering and hints. Separate Media loading from Image processing. Keep WordPress tweaks, Database, Monitoring and Tools focused on their respective tasks. |
| `DashboardTab::__construct`, `render`, `overview`, `performance`, `optimizations`, `objectCache` | Distinguish no traffic from zero hits and incomplete counts from an empty cache. Show setup when caching is off. Keep manual preloading available when metrics are off. Link to exact controls and defer the live installation check until requested. |

## Actions and scripts

- `AdminRequest::authorize`, `authorizeAjax`, `url` and `redirectBack` keep nonce and capability checks, scalar URL input and safe redirects. `CacheActionController` retains `clear`, `purgeUrl`, `installObjectCache` and `removeObjectCache` with outcome notices, same-origin checks, [ownership and preflight](object-cache.md). `provider`, `getPreloadUrls` and `preloadUrl` reuse discovery and report failed device requests.
- `ImageActionController::batch` returns up to 100 IDs with a cursor. `attachment` checks upload and per-item edit permissions before `optimize` or `restore` refreshes metadata on success. `DatabaseCleanupController::handle` deduplicates recognized tasks and rejects empty selections. `NetworkController::boot`, `menu`, `render` and `save` restrict network changes to network administrators. Explicit profile copying includes credentials.
- `admin.js` handles navigation search, mobile focus, section jumps, conditional fields, exclusive switches, reset, unsaved changes, confirmations, clipboard fallback, notices and AJAX errors. Invalid hidden fields cannot block submission. Browser history restores pending controls.
- `dashboard.js` uses a shared URL cursor, 1–10 workers and ten failure details. `images.js` processes one attachment at a time. Stop lets active requests finish. These manual jobs depend on the open page. `database.js` confirms irreversible cleanup and preserves pending edits. `monitoring.js` shows local or Lighthouse results with expandable JSON.

## Command scope and checks

`Commands::__construct`, `id` and `boot` retain shared services and register only five public subcommands. `status` reports configuration flags. `purge` uses `--target` for a single page. `legacyPurgeTarget` recognizes a trailing `--url=` while a leading [global site selector](https://developer.wordpress.org/cli/commands/help/) leaves a full purge intact. `preload` counts device responses and reports failures. `images` and `imageFiles` stream library batches or an explicit `--file` path and support restore. `database` requires recognized task names or explicit `--all`.

`tests/Unit/Admin/AdminScreensTest.php` checks field ownership, screen assets, secrets, notices and dashboard states. `tests/Unit/Cli/CommandsTest.php` covers registration, purge scope and negated cleanup flags. `tests/WordPress/admin.cjs` checks layouts, IDs, mobile navigation, switch exclusivity, reset and hidden-field validation. These checks do not establish live service availability or recovery from destructive operations.
