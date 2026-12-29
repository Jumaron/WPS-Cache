<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use Throwable;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Infrastructure\WordPress\ObjectCacheConfig;
use WPSCache\Scheduling\PreloadUrlProvider;

final readonly class CacheActionController
{
    public function __construct(
        private CacheManager $cacheManager,
        private DropInManager $dropIns,
        private NoticeManager $notices,
        private SameOriginUrlGuard $urlGuard,
        private ?PreloadUrlProvider $preloadUrls = null,
        private ?ObjectCacheCompatibility $objectCacheCompatibility = null,
        private ?ObjectCacheConfig $objectCacheConfig = null,
    ) {
    }

    public function boot(): void
    {
        add_action('admin_post_wpsc_clear_cache', [$this, 'clear']);
        add_action('admin_post_wpsc_install_object_cache', [$this, 'installObjectCache']);
        add_action('admin_post_wpsc_remove_object_cache', [$this, 'removeObjectCache']);
        add_action('admin_post_wpsc_purge_url', [$this, 'purgeUrl']);
        add_action('wp_ajax_wpsc_get_preload_urls', [$this, 'getPreloadUrls']);
        add_action('wp_ajax_wpsc_process_preload_url', [$this, 'preloadUrl']);
    }

    public function clear(): void
    {
        AdminRequest::authorize('wpsc_clear_cache');
        $success = $this->cacheManager->clearAllCaches();
        $this->notices->add($success ? 'Cache cleared.' : 'Some cache layers could not be cleared.', $success ? 'success' : 'error');
        AdminRequest::redirectBack();
    }

    public function installObjectCache(): void
    {
        AdminRequest::authorize('wpsc_install_object_cache');
        if (!SettingsRepository::canManageSharedFiles()) {
            wp_die('Manage this drop-in from the main site as a network administrator.', 'Unauthorized', ['response' => 403]);
        }
        $settings = (new SettingsRepository())->load();
        if ($this->objectCacheCompatibility === null || $this->objectCacheConfig === null) {
            $this->notices->add('Object-cache preflight is unavailable, so no drop-in was installed.', 'error');
            AdminRequest::redirectBack();
        }
        $check = $this->objectCacheCompatibility->inspect($settings, true);
        if (!$check->compatible() || $check->backend === null) {
            $this->notices->add($check->message(), 'error');
            AdminRequest::redirectBack();
        }
        if (!$this->objectCacheConfig->write($settings)) {
            $this->notices->add('The verified object-cache configuration could not be written. No drop-in was installed.', 'error');
            AdminRequest::redirectBack();
        }

        $backend = $check->backend;
        $success = $this->dropIns->installObjectCache($backend);
        $this->notices->add(
            $success ? ucfirst($backend) . ' object-cache drop-in installed after a successful health check.' : 'Object-cache drop-in could not be installed; the previous file was preserved when possible.',
            $success ? 'success' : 'error',
        );
        AdminRequest::redirectBack();
    }

    public function removeObjectCache(): void
    {
        AdminRequest::authorize('wpsc_remove_object_cache');
        if (!SettingsRepository::canManageSharedFiles()) {
            wp_die('Manage this drop-in from the main site as a network administrator.', 'Unauthorized', ['response' => 403]);
        }
        if (is_file(WP_CONTENT_DIR . '/object-cache.php') && !$this->dropIns->owns('object-cache.php')) {
            $this->notices->add('The object-cache drop-in belongs to another plugin.', 'error');
            AdminRequest::redirectBack();
        }

        $success = $this->dropIns->removeObjectCache();
        if ($success) {
            $this->objectCacheConfig?->remove();
            try {
                if (defined('WP_Object_Cache::WPSC_BACKEND')) {
                    wp_cache_flush();
                }
            } catch (Throwable) {
                $this->notices->add('The drop-in was removed, but the old in-memory cache could not be flushed during this request.', 'warning');
            }
        }
        $this->notices->add($success ? 'Object-cache drop-in removed.' : 'Object-cache drop-in could not be removed.', $success ? 'success' : 'error');
        AdminRequest::redirectBack();
    }

    public function purgeUrl(): void
    {
        AdminRequest::authorize('wpsc_purge_url');
        $submitted = AdminRequest::url();
        if (!$this->urlGuard->allows($submitted)) {
            $this->notices->add('Only URLs on this WordPress site can be purged.', 'error');
            AdminRequest::redirectBack();
        }
        $success = $this->cacheManager->clearUrl($submitted);
        $this->notices->add($success ? 'URL cache purged.' : 'The page-cache layer is unavailable.', $success ? 'success' : 'error');
        AdminRequest::redirectBack();
    }

    public function getPreloadUrls(): void
    {
        AdminRequest::authorizeAjax();
        wp_send_json_success($this->provider()->discover());
    }

    public function preloadUrl(): void
    {
        AdminRequest::authorizeAjax();
        $url = AdminRequest::url();
        if (!$this->urlGuard->allows($url)) {
            wp_send_json_error('Invalid URL', 400);
        }

        $codes = $this->provider()->client()->warm($url, 10);
        $failures = [];
        foreach ($codes as $device => $code) {
            if ($code < 200 || $code >= 300) {
                $failures[] = ucfirst($device) . ($code === 0 ? ' did not respond' : " returned HTTP {$code}");
            }
        }
        if ($failures !== [] || $codes === []) {
            wp_send_json_error($failures === [] ? 'No request was made.' : implode('. ', $failures) . '.');
        }
        wp_send_json_success('Preloaded.');
    }

    private function provider(): PreloadUrlProvider
    {
        return $this->preloadUrls ?? new PreloadUrlProvider((new SettingsRepository())->load(), $this->urlGuard);
    }
}
