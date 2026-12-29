<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;

/** Writes the dependency-free configuration consumed by advanced-cache.php. */
final readonly class EarlyCacheConfig
{
    public function __construct(private string $file)
    {
    }

    /** @return array<string, mixed> */
    public static function policy(Settings $settings): array
    {
        $deniedQueries = $settings->strings('cache_query_denylist');
        if (!$settings->enabled('cache_search')) {
            $deniedQueries[] = 's';
        }
        return [
            'trailing_slash' => str_ends_with((string) get_option('permalink_structure', ''), '/'),
            'version' => WPSC_VERSION,
            'ttl' => $settings->cacheLifetime(),
            'bypass_cookies' => $settings->bypassCookies(),
            'bypass_user_agents' => $settings->strings('cache_bypass_user_agents'),
            'excluded_urls' => $settings->strings('excluded_urls'),
            'query_mode' => $settings->string('cache_query_mode'),
            'query_allowlist' => $settings->strings('cache_query_allowlist'),
            'query_denylist' => array_values(array_unique($deniedQueries)),
            'ignored_query_params' => $settings->strings('cache_ignored_query_params'),
            'device_mode' => $settings->string('cache_device_mode'),
            'cache_feeds' => $settings->enabled('cache_feeds'),
            'metrics_enabled' => $settings->enabled('enable_metrics'),
            'stale_ttl' => max(0, min(86400, $settings->integer('cache_stale_ttl'))),
            'regeneration_lock' => max(1, min(300, $settings->integer('cache_regeneration_lock'))),
        ];
    }

    public function write(Settings $settings): bool
    {
        // A shared WordPress drop-in cannot infer a subsite's settings before site resolution.
        $configuration = is_multisite() && !get_site_option('wpsc_network_settings_enabled', false)
            ? ['version' => WPSC_VERSION, 'defer_to_site' => true]
            : self::policy($settings);

        $content = "<?php\n\ndeclare(strict_types=1);\n\nreturn "
            . var_export($configuration, true)
            . ";\n";

        if (is_file($this->file) && file_get_contents($this->file) === $content) {
            return true;
        }

        return AtomicFileWriter::replace($this->file, $content, 0644);
    }
}
