<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Config\Settings;

/** The badges, dashboard preview and server-side action use the same targets. */
final readonly class Recommendations
{
    /** @var array<string, array{bool, string}> Target switch state and short dashboard label. */
    public const array TARGETS = [
        'html_cache' => [true, 'Page cache'],
        'css_minify' => [true, 'CSS minification'],
        'js_minify' => [true, 'JavaScript minification'],
        'image_backup_originals' => [true, 'Original image backups'],
        'media_lazy_load' => [true, 'Image lazy loading'],
        'media_add_dimensions' => [true, 'Missing image dimensions'],
        'media_responsive_images' => [true, 'Responsive image attributes'],
        'media_lazy_load_iframes' => [true, 'Iframe lazy loading'],
        'css_combine' => [false, 'CSS combining'],
        'js_combine' => [false, 'JavaScript combining'],
        'bloat_remove_query_strings' => [false, 'Asset version removal'],
        'woo_disable_cart_fragments' => [false, 'Cart fragment removal'],
        'heartbeat_disable_admin' => [false, 'Admin Heartbeat blocking'],
        'heartbeat_disable_editor' => [false, 'Editor Heartbeat blocking'],
        'media_offload_delete_local' => [false, 'Local thumbnail deletion'],
    ];

    /** @var array<string, bool> */
    public array $changes;
    /** @var array<string, list<string>> Labels grouped by provider. */
    public array $skipped;

    public static function networkManaged(): bool
    {
        return is_multisite() && get_site_option('wpsc_network_settings_enabled', false);
    }

    /** @param array<string, bool> $changes */
    public static function summary(array $changes, bool $applied = false): string
    {
        $on = count(array_filter($changes));
        $off = count($changes) - $on;
        $verb = $applied ? 'Turned' : 'Turn';
        if ($on && $off) {
            return "$verb on $on " . ($on === 1 ? 'setting' : 'settings') . ' and ' . strtolower($verb) . " off $off.";
        }
        $count = $on + $off;
        return $verb . ($on ? ' on ' : ' off ') . $count . ($count === 1 ? ' setting.' : ' settings.');
    }

    /** @param array<string, array{string, string}> $locks */
    public function __construct(Settings $settings, array $locks)
    {
        $changes = $skipped = [];
        foreach (self::TARGETS as $key => [$target, $label]) {
            if (isset($locks[$key])) {
                $skipped[$locks[$key][1]][] = $label;
            } elseif ($settings->enabled($key) !== $target) {
                $changes[$key] = $target;
            }
        }
        $this->changes = $changes;
        $this->skipped = $skipped;
    }
}
