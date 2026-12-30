<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Config\Settings;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\SettingsRepository;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Infrastructure\Filesystem\WriteAccess;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Infrastructure\WordPress\WpConfigManager;

final readonly class SettingsValidator
{
    private const array OBJECT_CACHE_KEYS = [
        'redis_cache', 'redis_host', 'redis_port', 'redis_db', 'redis_password', 'redis_prefix', 'redis_tls',
        'memcached_cache', 'memcached_host', 'memcached_port', 'memcached_prefix', 'memcached_persistent_id',
    ];

    public function __construct(
        private ?ObjectCacheCompatibility $objectCacheCompatibility = null,
        private ?DropInManager $dropIns = null,
        private ?string $wpConfigFile = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function sanitizeSettings(mixed $input): array
    {
        $defaults = Settings::defaults();
        $stored = get_option(Settings::OPTION, []);
        $current = is_array($stored) ? array_replace($defaults, array_intersect_key($stored, $defaults)) : $defaults;
        $submitted = is_array($input) ? array_intersect_key($input, $defaults) : [];
        if ($submitted === []) {
            return $current;
        }
        $clean = $current;
        $locks = FeatureConflicts::detect();
        $blocked = [];
        // An empty field on a form or import is a placeholder. A stored
        // snapshot can intentionally restore the absence of a credential.
        $keepBlankSecrets = !SettingsHistory::isRestoring();
        foreach ($submitted as $key => $value) {
            $clean[$key] = SettingValues::sanitize($key, $value, $defaults[$key], $current[$key], $keepBlankSecrets);
            if (isset($locks[$key]) && $clean[$key] !== $current[$key]) {
                $blocked[$locks[$key]] = $key;
                $clean[$key] = $current[$key];
            }
        }
        foreach ($blocked as $message => $key) {
            $this->settingsError($key, $message);
        }

        // WordPress supports one persistent object-cache drop-in.
        if (!empty($clean['memcached_cache']) && (isset($submitted['redis_cache']) || isset($submitted['memcached_cache']))) {
            $clean['redis_cache'] = false;
        }
        $editable = array_diff_key($submitted, $locks);
        $this->validateCaching($clean, $current, $editable);
        $this->validateEncoders($clean, $current, $editable);
        $this->validateIntegrations($clean, $editable);
        $clean = array_replace($clean, array_intersect_key($current, $locks));
        if (SettingsHistory::isRestoring() && $clean !== $submitted) {
            // A partial rollback would consume a snapshot without restoring its settings.
            $this->settingsError('rollback', 'The previous settings are incompatible with this environment. No changes were made.');
            return $current;
        }
        return $clean;
    }

    /**
     * Reject environment-dependent features when their prerequisites are not
     * present. Existing unchanged remote integrations are not disabled merely
     * because a service has a temporary outage.
     *
     * @param array<string, mixed> $clean
     * @param array<string, mixed> $current
     * @param array<string, mixed> $submitted
     */
    private function validateCaching(array &$clean, array $current, array $submitted): void
    {
        $conflict = array_intersect_key($submitted, array_flip(self::OBJECT_CACHE_KEYS)) !== []
            ? $this->dropIns?->objectCacheConflict()
            : null;
        if (!SettingsRepository::canManageSharedFiles() || $conflict !== null) {
            $changed = false;
            foreach (self::OBJECT_CACHE_KEYS as $key) {
                $changed = $changed || $clean[$key] !== $current[$key];
                $clean[$key] = $current[$key];
            }
            if ($conflict !== null && $changed) {
                $this->settingsError('object_cache', $conflict->message());
            }
        } elseif ($this->objectCacheCompatibility !== null && $this->objectCacheChanged($clean, $current)) {
            $check = $this->objectCacheCompatibility->inspect(new Settings($clean), true);
            if (!$check->compatible()) {
                foreach (self::OBJECT_CACHE_KEYS as $key) {
                    $clean[$key] = $current[$key];
                }
                $this->settingsError('object_cache', $check->message() . ' The previous object-cache settings were retained.');
            }
        }

        if (SettingsRepository::ownsSharedFiles() && $this->wasEnabled('html_cache', $clean, $current, $submitted)) {
            $issue = $this->dropIns?->advancedCacheInstallationIssue();
            if ($issue !== null) {
                $this->reject($clean, 'html_cache', $issue);
            } elseif ($this->wpConfigFile !== null && !(defined('WP_CACHE') && WP_CACHE) && !(new WpConfigManager($this->wpConfigFile))->isWritable()) {
                $this->reject($clean, 'html_cache', 'Page caching was not enabled because wp-config.php is not writable.');
            } elseif (defined('WPSC_CACHE_DIR') && !WriteAccess::canReplace(WPSC_CACHE_DIR . 'runtime.php')) {
                $this->reject($clean, 'html_cache', 'Page caching was not enabled because its cache directory cannot be written.');
            }
        }

        $cacheDependent = [
            'css_minify', 'css_combine', 'js_minify', 'js_combine',
            'css_rendered_profiles', 'css_critical_rendered', 'css_linked_prune',
            'gravatar_local_cache', 'image_adaptive_delivery',
        ];
        $writable = null;
        foreach ($cacheDependent as $feature) {
            if (defined('WPSC_CACHE_DIR') && $this->wasEnabled($feature, $clean, $current, $submitted)) {
                $writable ??= WriteAccess::canReplace(WPSC_CACHE_DIR . 'capability-check.tmp');
                if (!$writable) {
                    $this->reject($clean, $feature, $this->label($feature) . ' requires a writable WPS Cache directory.');
                }
            }
        }

        if (!empty($clean['css_critical_rendered']) && empty($clean['css_rendered_profiles'])
            && $this->touched($submitted, 'css_critical_rendered', 'css_rendered_profiles')) {
            $this->reject($clean, 'css_critical_rendered', 'Rendered critical CSS requires rendered CSS profiles.');
        }
        if (!empty($clean['css_linked_prune']) && empty($clean['css_rendered_profiles'])
            && $this->touched($submitted, 'css_linked_prune', 'css_rendered_profiles')) {
            $this->reject($clean, 'css_linked_prune', 'Linked CSS pruning requires rendered CSS profiles.');
        }

        if (isset($submitted['cache_logged_in_roles']) && $clean['cache_logged_in_roles'] !== [] && !$this->privateCacheDirectoryAvailable()) {
            $clean['cache_logged_in_roles'] = [];
            $this->settingsError('private_cache', 'Logged-in page caching requires WPSC_PRIVATE_CACHE_DIR to point to a writable directory outside the public web root.');
        }
    }

    private function validateEncoders(array &$clean, array $current, array $submitted): void
    {
        $hasImagick = extension_loaded('imagick') && class_exists('Imagick');
        $hasGd = extension_loaded('gd');
        foreach (['image_optimize_upload', 'image_background_optimization', 'image_adaptive_delivery'] as $feature) {
            if (!$hasImagick && !$hasGd && $this->wasEnabled($feature, $clean, $current, $submitted)) {
                $this->reject($clean, $feature, $this->label($feature) . ' requires Imagick or GD.');
            }
        }
        if ($this->wasEnabled('image_generate_webp', $clean, $current, $submitted)
            && !$this->imageFormatAvailable('WEBP', 'imagewebp')) {
            $this->reject($clean, 'image_generate_webp', 'WebP generation requires WebP support in Imagick or GD.');
        }
        if ($this->wasEnabled('image_generate_avif', $clean, $current, $submitted)
            && !$this->imageFormatAvailable('AVIF', 'imageavif')) {
            $this->reject($clean, 'image_generate_avif', 'AVIF generation requires AVIF support in Imagick or GD.');
        }
    }

    private function touched(array $submitted, string ...$keys): bool
    {
        foreach ($keys as $key) {
            if (isset($submitted[$key])) {
                return true;
            }
        }
        return false;
    }

    private function validateIntegrations(array &$clean, array $submitted): void
    {
        $checkEdge = !empty($clean['cf_edge_cache']) && $this->touched($submitted, 'cf_edge_cache', 'cf_enable', 'cache_device_mode');
        if ($checkEdge && empty($clean['cf_enable'])) {
            $this->reject($clean, 'cf_edge_cache', 'Cloudflare edge-cache management requires the Cloudflare integration.');
        } elseif ($checkEdge && $clean['cache_device_mode'] !== 'shared') {
            $this->reject($clean, 'cf_edge_cache', 'Cloudflare edge caching requires a shared cache for all devices.');
        }
        if (!empty($clean['cf_enable']) && $this->touched($submitted, 'cf_enable', 'cf_api_token', 'cf_zone_id')
            && ((string) $clean['cf_api_token'] === '' || (string) $clean['cf_zone_id'] === '')) {
            $this->reject($clean, 'cf_enable', 'Cloudflare requires both an API token and a valid zone ID.');
            $clean['cf_edge_cache'] = false;
        }
        if (!empty($clean['cdn_enable']) && $this->touched($submitted, 'cdn_enable', 'cdn_url') && (string) $clean['cdn_url'] === '') {
            $this->reject($clean, 'cdn_enable', 'CDN rewriting requires a valid CDN URL.');
        }

        if (!empty($clean['image_ai_alt_openai']) && empty($clean['image_ai_alt_provider'])
            && $this->touched($submitted, 'image_ai_alt_openai', 'image_ai_alt_provider')) {
            $this->reject($clean, 'image_ai_alt_openai', 'The built-in OpenAI provider requires alt-text generation to be enabled.');
        }
        $openAiKey = defined('WPSC_OPENAI_API_KEY') ? (string) WPSC_OPENAI_API_KEY : (string) $clean['openai_api_key'];
        if (!empty($clean['image_ai_alt_openai']) && $this->touched($submitted, 'image_ai_alt_openai', 'openai_api_key') && $openAiKey === '') {
            $this->reject($clean, 'image_ai_alt_openai', 'The built-in OpenAI alt-text provider requires an API key.');
        }

        if (!empty($clean['media_offload_delete_local']) && empty($clean['media_offload_provider'])
            && $this->touched($submitted, 'media_offload_delete_local', 'media_offload_provider')) {
            $this->reject($clean, 'media_offload_delete_local', 'Deleting local offloaded files requires an enabled offload provider.');
        }
        if (!empty($clean['media_offload_s3']) && empty($clean['media_offload_provider'])
            && $this->touched($submitted, 'media_offload_s3', 'media_offload_provider')) {
            $this->reject($clean, 'media_offload_s3', 'The S3 adapter requires media offload to be enabled.');
        }
        if (!empty($clean['media_offload_s3']) && $this->touched($submitted, 'media_offload_s3', 'media_offload_bucket',
            'media_offload_access_key', 'media_offload_secret_key', 'media_offload_endpoint')) {
            $access = defined('WPSC_S3_ACCESS_KEY') ? (string) WPSC_S3_ACCESS_KEY : (string) $clean['media_offload_access_key'];
            $secret = defined('WPSC_S3_SECRET_KEY') ? (string) WPSC_S3_SECRET_KEY : (string) $clean['media_offload_secret_key'];
            if ((string) $clean['media_offload_bucket'] === '' || $access === '' || $secret === '' || !str_starts_with((string) $clean['media_offload_endpoint'], 'https://')) {
                $this->reject($clean, 'media_offload_s3', 'The S3 adapter requires an HTTPS endpoint, bucket, access key, and secret key.');
            }
        }

        // A partial save can turn off one tweak while the other is dormant.
        $woo = array_intersect_key($submitted, array_flip(['woo_disable_cart_fragments', 'woo_unload_assets']));
        if (array_filter(array_intersect_key($clean, $woo)) && !class_exists('WooCommerce')) {
            foreach ($woo as $key => $_) {
                $clean[$key] = false;
            }
            $this->settingsError('woocommerce', 'WooCommerce-specific optimizations were not enabled because WooCommerce is inactive.');
        }
    }

    private function objectCacheChanged(array $clean, array $current): bool
    {
        if (empty($clean['redis_cache']) && empty($clean['memcached_cache'])) {
            return false;
        }
        $active = !empty($clean['memcached_cache']) ? 'memcached_' : 'redis_';
        foreach (self::OBJECT_CACHE_KEYS as $key) {
            if (str_starts_with($key, $active) && $clean[$key] !== $current[$key]) {
                return true;
            }
        }
        return false;
    }

    private function wasEnabled(string $key, array $clean, array $current, array $submitted): bool
    {
        return !empty($clean[$key]) && array_key_exists($key, $submitted) && empty($current[$key]);
    }

    /** @param array<string, mixed> $clean */
    private function reject(array &$clean, string $key, string $message): void
    {
        $clean[$key] = false;
        $this->settingsError($key, $message);
    }

    private function settingsError(string $key, string $message): void
    {
        if (function_exists('add_settings_error')) {
            add_settings_error(Settings::OPTION, 'wpsc_dependency_' . $key, $message, 'error');
        }
    }

    private function imageFormatAvailable(string $format, string $gdFunction): bool
    {
        if (function_exists($gdFunction)) {
            return true;
        }
        if (!extension_loaded('imagick') || !class_exists('Imagick')) {
            return false;
        }
        try {
            return in_array($format, array_map('strtoupper', \Imagick::queryFormats($format)), true);
        } catch (\Throwable) {
            return false;
        }
    }

    private function privateCacheDirectoryAvailable(): bool
    {
        $private = PageCache::privateDirectory();
        return $private !== null && WriteAccess::allows($private);
    }

    private function label(string $key): string
    {
        return ucwords(str_replace('_', ' ', $key));
    }
}
