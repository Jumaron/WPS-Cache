# Function index for 0.4.0-dev.3

[Feature review](README.md) · [Verification](verification.md)

The 121 PHP files in the distributable contain 813 named declarations and 171 anonymous functions or arrows. This inventory uses PHP tokens and includes contracts, wrappers and repeated method names in separate classes. The feature links cover how the declarations work together, which principles still apply and what changed. Execution coverage was not measured per declaration. Standalone file bodies and inline scripts are covered with their owning feature.

## [Page cache, configuration and lifecycle](page-cache.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [autoload.php](../../WPS-Cache/autoload.php) | File body | 1 |
| [includes/advanced-cache-template.php](../../WPS-Cache/includes/advanced-cache-template.php) | File body | 3 |
| [Bootstrap/Application.php](../../WPS-Cache/src/Bootstrap/Application.php) | `__construct`, `boot`, `services`, `registerHooks`, `registerFeatures`, `registerCacheModules` | 13 |
| [Bootstrap/RuntimeServices.php](../../WPS-Cache/src/Bootstrap/RuntimeServices.php) | `__construct`, `lifecycle`, `bootAdmin`, `bootActions` | 0 |
| [Cache/CacheManager.php](../../WPS-Cache/src/Cache/CacheManager.php) | `register`, `boot`, `initializeCache`, `clearContentCaches`, `clearAllCaches`, `errors`, `get`, `getDriver`, `clearHtmlCache`, `clearRedisCache`, `clearVarnishCache`, `clearUrl`, `postKey`, `rememberPermalink`, `clearPreviousPermalink`, `rememberTerms`, `termsChanged`, `beforeDeletePost`, `commentCountChanged`, `commentEdited`, `clearPost`, `purge`, `purgeOne`, `invalidateDropInOpcache` | 0 |
| [Cache/Page/DeviceClassifier.php](../../WPS-Cache/src/Cache/Page/DeviceClassifier.php) | `suffix` | 0 |
| [Cache/Page/PageCache.php](../../WPS-Cache/src/Cache/Page/PageCache.php) | `__construct`, `id`, `cachesFeeds`, `boot`, `requestFile`, `canonicalQuery`, `relativeDirectory`, `containsSetting`, `isVariant`, `privateDirectory`, `bypassResponse`, `processOutput`, `writeCacheFile`, `recordMiss`, `sendMissHeaders`, `purge`, `purgePrivate`, `purgePagination`, `purgeUrl` | 0 |
| [Cache/Page/PrivateTemplateCache.php](../../WPS-Cache/src/Cache/Page/PrivateTemplateCache.php) | `__construct`, `render`, `eligible`, `insideRoot` | 1 |
| [Cache/Page/QueryPolicy.php](../../WPS-Cache/src/Cache/Page/QueryPolicy.php) | `__construct`, `shouldBypass`, `canonical`, `sortRecursive` | 0 |
| [Cache/PatternSet.php](../../WPS-Cache/src/Cache/PatternSet.php) | `__construct`, `matches` | 0 |
| [Cache/ResponsePolicy.php](../../WPS-Cache/src/Cache/ResponsePolicy.php) | `hasCredentials`, `restrictedHeaders`, `restrictsSharing`, `supportsPageHeader` | 0 |
| [Config/Settings.php](../../WPS-Cache/src/Config/Settings.php) | `__construct`, `defaults`, `all`, `get`, `enabled`, `integer`, `string`, `cacheLifetime`, `bypassCookies`, `strings` | 0 |
| [Config/SettingsRepository.php](../../WPS-Cache/src/Config/SettingsRepository.php) | `ownsSharedFiles`, `canManageSharedFiles`, `load`, `onUpdated`, `installDefaults` | 0 |
| [Contracts/HtmlProcessor.php](../../WPS-Cache/src/Contracts/HtmlProcessor.php) | `process` | 0 |
| [Contracts/Module.php](../../WPS-Cache/src/Contracts/Module.php) | `id`, `boot` | 0 |
| [Contracts/Purgeable.php](../../WPS-Cache/src/Contracts/Purgeable.php) | `purge` | 0 |
| [Infrastructure/Filesystem/AtomicFileWriter.php](../../WPS-Cache/src/Infrastructure/Filesystem/AtomicFileWriter.php) | `replace`, `cache`, `publish` | 0 |
| [Infrastructure/Filesystem/CacheDirectory.php](../../WPS-Cache/src/Infrastructure/Filesystem/CacheDirectory.php) | `__construct`, `prepare`, `ensure`, `removeTree`, `removeLegacyHtaccess`, `normalize` | 0 |
| [Infrastructure/Filesystem/WriteAccess.php](../../WPS-Cache/src/Infrastructure/Filesystem/WriteAccess.php) | `allows`, `canReplace` | 0 |
| [Infrastructure/Http/SameOriginUrlGuard.php](../../WPS-Cache/src/Infrastructure/Http/SameOriginUrlGuard.php) | `__construct`, `allows`, `parseOrigin` | 0 |
| [Infrastructure/WordPress/DropInManager.php](../../WPS-Cache/src/Infrastructure/WordPress/DropInManager.php) | `__construct`, `installAdvancedCache`, `advancedCacheInstallationIssue`, `installObjectCache`, `objectCacheInstallationIssue`, `installedObjectCacheBackend`, `removeAdvancedCache`, `removeObjectCache`, `removeAllOwned`, `owns`, `owner`, `installationIssue`, `install`, `removeOwned` | 0 |
| [Infrastructure/WordPress/EarlyCacheConfig.php](../../WPS-Cache/src/Infrastructure/WordPress/EarlyCacheConfig.php) | `__construct`, `origin`, `policy`, `write` | 1 |
| [Infrastructure/WordPress/WpConfigManager.php](../../WPS-Cache/src/Infrastructure/WordPress/WpConfigManager.php) | `__construct`, `path`, `enableCache`, `disableCache`, `isWritable`, `update` | 0 |
| [Integration/WooCommerce/CacheBypass.php](../../WPS-Cache/src/Integration/WooCommerce/CacheBypass.php) | `__construct`, `shouldBypass`, `isCommercePage` | 0 |
| [Lifecycle/LifecycleManager.php](../../WPS-Cache/src/Lifecycle/LifecycleManager.php) | `__construct`, `activate`, `maybeUpgrade`, `deactivate`, `settingsUpdated`, `applyRuntimeConfiguration`, `reconcileObjectCache`, `reconcilePageCache` | 0 |
| [Support/AbstractFilesystemModule.php](../../WPS-Cache/src/Support/AbstractFilesystemModule.php) | `__construct`, `generateCacheKey`, `logError`, `ensureDirectory`, `atomicWrite`, `recursiveDelete` | 0 |
| [uninstall.php](../../WPS-Cache/uninstall.php) | File body | 0 |
| [wps-cache.php](../../WPS-Cache/wps-cache.php) | File body | 1 |

## [Persistent object caching](object-cache.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [includes/object-cache-memcached.php](../../WPS-Cache/includes/object-cache-memcached.php) | `wp_cache_supports`, `wp_cache_init`, `wp_cache_add`, `wp_cache_replace`, `wp_cache_set`, `wp_cache_get`, `wp_cache_delete`, `wp_cache_flush`, `wp_cache_flush_runtime`, `wp_cache_flush_group`, `wp_cache_get_multiple`, `wp_cache_set_multiple`, `wp_cache_add_multiple`, `wp_cache_delete_multiple`, `wp_cache_incr`, `wp_cache_decr`, `wp_cache_switch_to_blog`, `wp_cache_add_global_groups`, `wp_cache_add_non_persistent_groups`, `wp_cache_close`, `__construct`, `add`, `replace`, `set`, `store`, `get`, `delete`, `flush`, `flushRuntime`, `flushGroup`, `getMultiple`, `setMultiple`, `addMultiple`, `deleteMultiple`, `increment`, `decrement`, `switchToBlog`, `addGlobalGroups`, `addNonPersistentGroups`, `close`, `key`, `groupHash`, `version`, `group`, `persistent`, `expiration`, `encode`, `load`, `copy` | 0 |
| [includes/object-cache.php](../../WPS-Cache/includes/object-cache.php) | `wp_cache_supports`, `wp_cache_init`, `wp_cache_add`, `wp_cache_replace`, `wp_cache_set`, `wp_cache_get`, `wp_cache_delete`, `wp_cache_flush`, `wp_cache_flush_runtime`, `wp_cache_flush_group`, `wp_cache_get_multiple`, `wp_cache_set_multiple`, `wp_cache_add_multiple`, `wp_cache_delete_multiple`, `wp_cache_incr`, `wp_cache_decr`, `wp_cache_switch_to_blog`, `wp_cache_add_global_groups`, `wp_cache_add_non_persistent_groups`, `wp_cache_close`, `__construct`, `get`, `getMultiple`, `load`, `encode`, `add`, `replace`, `set`, `store`, `options`, `setMultiple`, `addMultiple`, `storeMultiple`, `delete`, `deleteMultiple`, `increment`, `decrement`, `flush_runtime`, `flush`, `flush_group`, `purgePrefix`, `addGlobalGroups`, `addNonPersistentGroups`, `switchToBlog`, `close`, `persistent`, `key`, `copy`, `signingKey`, `connect`, `failed` | 0 |
| [Cache/Object/MemcachedObjectCache.php](../../WPS-Cache/src/Cache/Object/MemcachedObjectCache.php) | `__construct`, `id`, `boot`, `isSupported`, `isConnected`, `purge`, `stats`, `connection`, `scopedPrefix` | 0 |
| [Cache/Object/RedisObjectCache.php](../../WPS-Cache/src/Cache/Object/RedisObjectCache.php) | `__construct`, `id`, `boot`, `isSupported`, `getConnection`, `getConnectionError`, `connection`, `redact`, `usesDropIn`, `get`, `set`, `delete`, `purge`, `scopedPrefix`, `removeKeys`, `signingKey` | 0 |
| [Infrastructure/WordPress/ObjectCacheCheck.php](../../WPS-Cache/src/Infrastructure/WordPress/ObjectCacheCheck.php) | `__construct`, `compatible`, `message` | 0 |
| [Infrastructure/WordPress/ObjectCacheCompatibility.php](../../WPS-Cache/src/Infrastructure/WordPress/ObjectCacheCompatibility.php) | `__construct`, `inspect`, `connectionIssue`, `redisConnectionIssue`, `memcachedConnectionIssue`, `redisConfiguration` | 1 |
| [Infrastructure/WordPress/ObjectCacheConfig.php](../../WPS-Cache/src/Infrastructure/WordPress/ObjectCacheConfig.php) | `__construct`, `write`, `matches`, `content`, `matchesContent`, `remove` | 0 |

## [Proxies, edge and server configuration](proxies.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Cache/ReverseProxy/NginxCache.php](../../WPS-Cache/src/Cache/ReverseProxy/NginxCache.php) | `__construct`, `id`, `boot`, `purge`, `purgeUrl`, `request` | 0 |
| [Cache/ReverseProxy/PurgeEndpoint.php](../../WPS-Cache/src/Cache/ReverseProxy/PurgeEndpoint.php) | `__construct`, `sitePath`, `send` | 0 |
| [Cache/ReverseProxy/VarnishCache.php](../../WPS-Cache/src/Cache/ReverseProxy/VarnishCache.php) | `__construct`, `id`, `boot`, `addCacheHeaders`, `shouldBypass`, `categoryTags`, `purgePost`, `purgeUrl`, `purgeAll`, `purge` | 0 |
| [Infrastructure/Server/ApacheConfigManager.php](../../WPS-Cache/src/Infrastructure/Server/ApacheConfigManager.php) | `__construct`, `applyConfiguration`, `removeConfiguration`, `sendSecurityHeaders`, `cleanHtaccess` | 0 |
| [Infrastructure/Server/ServerConfigGenerator.php](../../WPS-Cache/src/Infrastructure/Server/ServerConfigGenerator.php) | `nginx`, `mapRules`, `apacheStaticAssets` | 1 |
| [Integration/Cloudflare/CloudflarePurger.php](../../WPS-Cache/src/Integration/Cloudflare/CloudflarePurger.php) | `__construct`, `id`, `boot`, `queueUrl`, `flush`, `purgeUrl`, `purge`, `syncEdgeRule`, `reconcile`, `request`, `accepted`, `apiRequest`, `configured`, `edgeExpression`, `expressionString` | 0 |

## [REST responses and dynamic fragments](rest-fragments.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Cache/Fragment/FragmentCache.php](../../WPS-Cache/src/Cache/Fragment/FragmentCache.php) | `remember`, `forget`, `placeholder`, `token` | 0 |
| [Cache/Fragment/FragmentEndpoint.php](../../WPS-Cache/src/Cache/Fragment/FragmentEndpoint.php) | `__construct`, `id`, `boot`, `registerRoute`, `render`, `renderLoader` | 0 |
| [Cache/Rest/RestResponseCache.php](../../WPS-Cache/src/Cache/Rest/RestResponseCache.php) | `__construct`, `id`, `boot`, `read`, `capture`, `write`, `generation`, `purge`, `purgeDatabaseEntries`, `anonymousGet`, `digest`, `shareable` | 1 |

## [Maintenance and scheduling](scheduling.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Maintenance/DatabaseOptimizer.php](../../WPS-Cache/src/Maintenance/DatabaseOptimizer.php) | `__construct`, `availableItems`, `getStats`, `transientPrefixes`, `orphanTables`, `tableStatus`, `getTableOverhead`, `processCleanup`, `clean`, `deleteContent`, `deleteTransients`, `deleteOrphans`, `checkRead`, `execute`, `runScheduledCleanup` | 1 |
| [Maintenance/ExpiredPages.php](../../WPS-Cache/src/Maintenance/ExpiredPages.php) | `__construct`, `sweep`, `walk` | 0 |
| [Scheduling/CronHooks.php](../../WPS-Cache/src/Scheduling/CronHooks.php) | File body | 0 |
| [Scheduling/Intervals.php](../../WPS-Cache/src/Scheduling/Intervals.php) | `id`, `boot`, `schedule`, `addIntervals` | 0 |
| [Scheduling/MaintenanceScheduler.php](../../WPS-Cache/src/Scheduling/MaintenanceScheduler.php) | `__construct`, `id`, `boot`, `scheduleCacheCleanup`, `cleanupCache`, `updateDatabaseSchedule`, `unschedule` | 1 |
| [Scheduling/PreloadClient.php](../../WPS-Cache/src/Scheduling/PreloadClient.php) | `__construct`, `canWarm`, `warm` | 0 |
| [Scheduling/PreloadScheduler.php](../../WPS-Cache/src/Scheduling/PreloadScheduler.php) | `__construct`, `provider`, `id`, `boot`, `updateSchedule`, `unschedule`, `runPreload`, `processBatch`, `run`, `warmBatch` | 0 |
| [Scheduling/PreloadUrlProvider.php](../../WPS-Cache/src/Scheduling/PreloadUrlProvider.php) | `__construct`, `client`, `discover`, `fromSitemap` | 0 |

## [Local styles and scripts](assets.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Assets/AssetCombiner.php](../../WPS-Cache/src/Optimization/Assets/AssetCombiner.php) | `__construct`, `id`, `boot`, `styles`, `scripts`, `purge`, `combine`, `bundle`, `prepare`, `isExcluded` | 3 |
| [Optimization/Assets/AssetMinifier.php](../../WPS-Cache/src/Optimization/Assets/AssetMinifier.php) | `__construct`, `minify`, `registerQueueHook`, `boot`, `isConnected`, `get`, `set`, `delete`, `purge`, `cacheFile`, `processQueue`, `optimizedSource`, `compact`, `minifiedFile` | 0 |
| [Optimization/Assets/CssMinifier.php](../../WPS-Cache/src/Optimization/Assets/CssMinifier.php) | `id`, `registerQueueHook`, `processStyles`, `minify` | 2 |
| [Optimization/Assets/JsMinifier.php](../../WPS-Cache/src/Optimization/Assets/JsMinifier.php) | `id`, `registerQueueHook`, `processScripts`, `canMove`, `minify`, `isRegexStart`, `needsSpace` | 2 |
| [Optimization/Assets/LocalAssetPath.php](../../WPS-Cache/src/Optimization/Assets/LocalAssetPath.php) | `__construct`, `exclusions`, `excluded`, `resolve`, `read` | 0 |
| [Optimization/Assets/ScriptManager.php](../../WPS-Cache/src/Optimization/Assets/ScriptManager.php) | `__construct`, `id`, `boot`, `applyRules`, `matches` | 0 |
| [Optimization/Assets/StylesheetUrls.php](../../WPS-Cache/src/Optimization/Assets/StylesheetUrls.php) | `rebase`, `rewrite`, `relocate` | 1 |

## [HTML delivery and CSS measurement](html.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Html/CssDeliveryOptimizer.php](../../WPS-Cache/src/Optimization/Html/CssDeliveryOptimizer.php) | `__construct`, `process`, `eligible` | 1 |
| [Optimization/Html/FrontendOptimizer.php](../../WPS-Cache/src/Optimization/Html/FrontendOptimizer.php) | `__construct`, `fromSettings`, `id`, `boot`, `startBuffer`, `process` | 11 |
| [Optimization/Html/HtmlDocument.php](../../WPS-Cache/src/Optimization/Html/HtmlDocument.php) | `rewrite`, `attributes`, `inlineScript`, `transform` | 1 |
| [Optimization/Html/HtmlMinifier.php](../../WPS-Cache/src/Optimization/Html/HtmlMinifier.php) | `__construct`, `process` | 0 |
| [Optimization/Html/InlineCssPruner.php](../../WPS-Cache/src/Optimization/Html/InlineCssPruner.php) | `__construct`, `processDom`, `process`, `record`, `treeShakeCss`, `shouldKeep` | 1 |
| [Optimization/Html/JavaScriptOptimizer.php](../../WPS-Cache/src/Optimization/Html/JavaScriptOptimizer.php) | `__construct`, `processDom`, `process`, `processScriptNode`, `mode`, `bootloader`, `isExcluded` | 1 |
| [Optimization/Html/LazyRenderOptimizer.php](../../WPS-Cache/src/Optimization/Html/LazyRenderOptimizer.php) | `__construct`, `process` | 1 |
| [Optimization/Html/RenderedCssOptimizer.php](../../WPS-Cache/src/Optimization/Html/RenderedCssOptimizer.php) | `__construct`, `id`, `boot`, `registerRoutes`, `process`, `recordProfile`, `storeProfile`, `prepareSheets`, `loadProfile`, `replaceProfiledStylesheets`, `captureScript`, `requestPath`, `normalizePath`, `sameOriginPath`, `device`, `profileKey`, `token`, `sanitizeCss`, `safeInlineCss` | 3 |
| [Optimization/OptimizationMode.php](../../WPS-Cache/src/Optimization/OptimizationMode.php) | `allows` | 0 |

## [Fonts, hints and asset delivery](fonts-cdn.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Html/CdnRewriter.php](../../WPS-Cache/src/Optimization/Html/CdnRewriter.php) | `__construct`, `process`, `candidates`, `assetUrl`, `origin` | 2 |
| [Optimization/Html/ExternalAssetLocalizer.php](../../WPS-Cache/src/Optimization/Html/ExternalAssetLocalizer.php) | `__construct`, `process`, `localize` | 1 |
| [Optimization/Html/FontOptimizer.php](../../WPS-Cache/src/Optimization/Html/FontOptimizer.php) | `__construct`, `process`, `localizeGoogleFont`, `available`, `formatCss`, `downloadAndProcessFont`, `swapDisplay`, `downloadFontFile`, `extension`, `processWithFontTools`, `canonicalizeUrl` | 3 |
| [Optimization/Html/ResourceHintOptimizer.php](../../WPS-Cache/src/Optimization/Html/ResourceHintOptimizer.php) | `__construct`, `process`, `origin`, `lines` | 2 |

## [Image codecs and local files](image-processing.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Media/ImageProcessor.php](../../WPS-Cache/src/Optimization/Media/ImageProcessor.php) | `__construct`, `optimizeFile`, `openState`, `writeState`, `fingerprint`, `owned`, `removeVariants`, `deleteGeneratedFiles`, `restore`, `backupPath`, `validBackup`, `backup`, `transfer`, `capabilities`, `binary`, `optimizeExternal`, `run`, `temporary`, `publish`, `withinBudget`, `animated`, `encodeImage`, `writeImagick`, `writeGd`, `hasExif`, `orientation`, `orientGd`, `configureImagick`, `resizeImagick`, `resizeGd`, `applyWatermark`, `smartQuality`, `smartImagickQuality`, `detectFocus`, `imagickAvailable`, `allowed`, `recordStats` | 0 |
| [Optimization/Media/ImageVariants.php](../../WPS-Cache/src/Optimization/Media/ImageVariants.php) | `generatedFiles`, `matches` | 0 |

## [Media queues and visitor delivery](media-delivery.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Html/MediaOptimizer.php](../../WPS-Cache/src/Optimization/Html/MediaOptimizer.php) | `__construct`, `loadImageHints`, `process`, `processImage`, `responsiveImageAttributes`, `processIframe`, `lazyLoadVideos`, `lazyLoadBackgrounds`, `addDimensions`, `isLocal`, `urlToPath`, `primeDimensionCache`, `getFacadeAssets` | 4 |
| [Optimization/Html/NextGenImageDelivery.php](../../WPS-Cache/src/Optimization/Html/NextGenImageDelivery.php) | `__construct`, `process`, `variants` | 3 |
| [Optimization/Media/AdaptiveImageService.php](../../WPS-Cache/src/Optimization/Media/AdaptiveImageService.php) | `__construct`, `id`, `boot`, `process`, `candidates`, `transformUrl`, `version`, `signedUrl`, `serve`, `generate`, `generateImagick`, `generateGd`, `preferredFormat`, `imagickFormat`, `canTransform`, `animated`, `signingKey`, `base64UrlEncode`, `base64UrlDecode` | 2 |
| [Optimization/Media/AttachmentBatch.php](../../WPS-Cache/src/Optimization/Media/AttachmentBatch.php) | `after`, `total` | 0 |
| [Optimization/Media/GravatarCache.php](../../WPS-Cache/src/Optimization/Media/GravatarCache.php) | `__construct`, `id`, `boot`, `accepts`, `localize`, `enqueue`, `fetch` | 0 |
| [Optimization/Media/ImageOptimizer.php](../../WPS-Cache/src/Optimization/Media/ImageOptimizer.php) | `__construct`, `id`, `boot`, `updateBackgroundSchedule`, `scheduleBackgroundBatch`, `optimizeBackgroundBatch`, `processBackgroundBatch`, `optimizeAttachment`, `refreshMetadata`, `refreshAttachment`, `deleteGeneratedFiles`, `processor`, `optimizeFile`, `restore`, `capabilities` | 0 |
| [Optimization/Media/ImagePreload.php](../../WPS-Cache/src/Optimization/Media/ImagePreload.php) | `link` | 0 |
| [Optimization/Media/UploadPaths.php](../../WPS-Cache/src/Optimization/Media/UploadPaths.php) | `__construct`, `relative`, `path`, `mediaUrl` | 0 |

## [Media providers](providers.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Integration/Media/AltTextProvider.php](../../WPS-Cache/src/Integration/Media/AltTextProvider.php) | `__construct`, `id`, `boot`, `onMetadata`, `generate`, `generateWithOpenAI`, `extractResponseText`, `normalize`, `animatedGif` | 0 |
| [Integration/Media/MediaOffloadProvider.php](../../WPS-Cache/src/Integration/Media/MediaOffloadProvider.php) | `__construct`, `id`, `boot`, `offloadAttachment`, `attachmentUrl`, `imageSource`, `srcset`, `deleteRemote`, `filename`, `urlFor`, `manifest` | 0 |
| [Integration/Media/S3Storage.php](../../WPS-Cache/src/Integration/Media/S3Storage.php) | `__construct`, `delete`, `upload`, `readable`, `validBase`, `s3Request`, `encodePath` | 0 |
| [Integration/Media/UploadFile.php](../../WPS-Cache/src/Integration/Media/UploadFile.php) | `resolve` | 0 |

## [WordPress features and navigation](wordpress-tweaks.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Optimization/Navigation/SpeculativeLoader.php](../../WPS-Cache/src/Optimization/Navigation/SpeculativeLoader.php) | `__construct`, `id`, `boot`, `injectSmartSpeculation`, `blockedPaths`, `patterns`, `printHoverFallback` | 4 |
| [Optimization/WordPress/BloatOptimizer.php](../../WPS-Cache/src/Optimization/WordPress/BloatOptimizer.php) | `__construct`, `id`, `boot`, `runTweaks`, `unloadAssets`, `isCommercePage`, `configureHeartbeat`, `removeQueryString` | 12 |

## [Monitoring and diagnostics](monitoring.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Admin/Analytics/MetricsCollector.php](../../WPS-Cache/src/Admin/Analytics/MetricsCollector.php) | `__construct`, `getStats`, `getHtmlStats`, `hitStats`, `pageTraffic`, `objectStats`, `disconnected`, `getSystemStats`, `monitoringSummary`, `getRumStats`, `getUptimeStats` | 0 |
| [Monitoring/PageSpeedInsights.php](../../WPS-Cache/src/Monitoring/PageSpeedInsights.php) | `__construct`, `run`, `parse` | 2 |
| [Monitoring/PerformanceMonitor.php](../../WPS-Cache/src/Monitoring/PerformanceMonitor.php) | `__construct`, `id`, `boot`, `updateSchedule`, `registerRoutes`, `renderBeacon`, `recordRum`, `checkUptime`, `runLabTest`, `parsePageSpeedResult`, `rumToken` | 1 |
| [Monitoring/RumStore.php](../../WPS-Cache/src/Monitoring/RumStore.php) | `__construct`, `record`, `imagePath`, `remember` | 0 |

## [Settings and transfers](settings.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Admin/Settings/SettingValues.php](../../WPS-Cache/src/Admin/Settings/SettingValues.php) | `withoutSecrets`, `populatedSecrets`, `canReuseCredentials`, `sanitize`, `text`, `origin`, `validated`, `lines` | 2 |
| [Admin/Settings/SettingsController.php](../../WPS-Cache/src/Admin/Settings/SettingsController.php) | `__construct`, `boot`, `register`, `refreshStats` | 2 |
| [Admin/Settings/SettingsHistory.php](../../WPS-Cache/src/Admin/Settings/SettingsHistory.php) | `isRestoring`, `snapshots`, `snapshot`, `record`, `restoreLatest` | 0 |
| [Admin/Settings/SettingsRenderer.php](../../WPS-Cache/src/Admin/Settings/SettingsRenderer.php) | `__construct`, `purgeButton`, `formStart`, `actionNonce`, `formEnd`, `renderCard`, `renderConditionalGroup`, `renderToggle`, `renderRadioGroup`, `renderInput`, `renderTextarea`, `attributes` | 0 |
| [Admin/Settings/SettingsValidator.php](../../WPS-Cache/src/Admin/Settings/SettingsValidator.php) | `__construct`, `sanitizeSettings`, `validateCaching`, `validateEncoders`, `touched`, `validateIntegrations`, `objectCacheChanged`, `wasEnabled`, `reject`, `settingsError`, `imageFormatAvailable`, `privateCacheDirectoryAvailable`, `label` | 0 |
| [Admin/SettingsTransferController.php](../../WPS-Cache/src/Admin/SettingsTransferController.php) | `boot`, `export`, `import`, `decode`, `preset`, `rollback`, `authorizeChange`, `save`, `redirect` | 0 |

## [Administration and WP-CLI](admin-cli.md)

| Plugin source | Named declarations in source order | Anonymous |
|---|---|---:|
| [Admin/AdminPanelManager.php](../../WPS-Cache/src/Admin/AdminPanelManager.php) | `__construct`, `registerAdminMenu`, `registerAdminBarNode`, `enqueueStyles`, `enqueueAssets`, `renderAdminPage`, `settings`, `tab` | 0 |
| [Admin/AdminRequest.php](../../WPS-Cache/src/Admin/AdminRequest.php) | `authorize`, `authorizeAjax`, `url`, `redirectBack` | 0 |
| [Admin/CacheActionController.php](../../WPS-Cache/src/Admin/CacheActionController.php) | `__construct`, `boot`, `clear`, `installObjectCache`, `removeObjectCache`, `purgeUrl`, `getPreloadUrls`, `preloadUrl`, `provider` | 0 |
| [Admin/DatabaseCleanupController.php](../../WPS-Cache/src/Admin/DatabaseCleanupController.php) | `__construct`, `boot`, `handle` | 0 |
| [Admin/ImageActionController.php](../../WPS-Cache/src/Admin/ImageActionController.php) | `__construct`, `boot`, `batch`, `optimize`, `restore`, `attachment` | 0 |
| [Admin/NetworkController.php](../../WPS-Cache/src/Admin/NetworkController.php) | `boot`, `menu`, `render`, `save` | 1 |
| [Admin/Settings/Tabs/CacheTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/CacheTab.php) | `render` | 6 |
| [Admin/Settings/Tabs/CdnTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/CdnTab.php) | `render` | 4 |
| [Admin/Settings/Tabs/DashboardTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/DashboardTab.php) | `__construct`, `render`, `overview`, `performance`, `optimizations`, `objectCache` | 0 |
| [Admin/Settings/Tabs/DatabaseTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/DatabaseTab.php) | `__construct`, `render` | 2 |
| [Admin/Settings/Tabs/DeliveryTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/DeliveryTab.php) | `__construct`, `render`, `codeBox` | 13 |
| [Admin/Settings/Tabs/ExperienceTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/ExperienceTab.php) | `render` | 5 |
| [Admin/Settings/Tabs/ImagesTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/ImagesTab.php) | `render` | 15 |
| [Admin/Settings/Tabs/MediaTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/MediaTab.php) | `render` | 4 |
| [Admin/Settings/Tabs/MonitoringTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/MonitoringTab.php) | `render` | 6 |
| [Admin/Settings/Tabs/OptimizationTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/OptimizationTab.php) | `render` | 11 |
| [Admin/Settings/Tabs/SettingsTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/SettingsTab.php) | `render` | 0 |
| [Admin/Settings/Tabs/ToolsTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/ToolsTab.php) | `render` | 6 |
| [Admin/Settings/Tabs/TweaksTab.php](../../WPS-Cache/src/Admin/Settings/Tabs/TweaksTab.php) | `render` | 6 |
| [Admin/UI/Icon.php](../../WPS-Cache/src/Admin/UI/Icon.php) | `svg` | 0 |
| [Admin/UI/NoticeManager.php](../../WPS-Cache/src/Admin/UI/NoticeManager.php) | `key`, `add`, `renderNotices` | 0 |
| [Admin/UI/TabManager.php](../../WPS-Cache/src/Admin/UI/TabManager.php) | `__construct`, `getCurrentTab`, `heading`, `url`, `renderSidebar` | 0 |
| [Cli/Commands.php](../../WPS-Cache/src/Cli/Commands.php) | `__construct`, `id`, `boot`, `purge`, `legacyPurgeTarget`, `preload`, `images`, `imageFiles`, `database`, `status` | 0 |

## Browser scripts

The [administration review](admin-cli.md) covers these five entry points, their event handlers and their asynchronous callbacks. HTML processors and monitoring modules also generate inline browser code.

| Source | Helpers and callbacks |
|---|---|
| [admin.js](../../WPS-Cache/assets/js/admin.js) | byId, ajax, setLabel, showPending, announce, initNavigation, isOpen, setOpen, filter, updateSwitch, initConditions, update, initForms, changed, revealField, sync, restore, initConfirmButtons, togglePassword, copy, initTools and their input, navigation and lifecycle handlers |
| [dashboard.js](../../WPS-Cache/assets/js/dashboard.js) | byId, confirmExit, worker, cancellation, progress and preload callbacks |
| [database.js](../../WPS-Cache/assets/js/database.js) | byId, selected, refresh, confirmation, selection and cleanup callbacks |
| [images.js](../../WPS-Cache/assets/js/images.js) | byId, setBusy, batch, stop and restore callbacks |
| [monitoring.js](../../WPS-Cache/assets/js/monitoring.js) | byId, lab request, presentation and error callbacks |
