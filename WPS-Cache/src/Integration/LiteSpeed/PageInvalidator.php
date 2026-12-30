<?php

declare(strict_types=1);

namespace WPSCache\Integration\LiteSpeed;

use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\Settings;

final class PageInvalidator
{
    /** @param array<string, mixed> $values */
    public static function settingsUpdated(Settings $before, array $values): void
    {
        if (!self::changesOutput($before, new Settings($values))
            || (FeatureConflicts::owners()['html_cache'][1] ?? '') !== 'LiteSpeed Cache') {
            return;
        }

        // LiteSpeed Cache 7.7+ exposes a page-only purge. Its general purge
        // action also clears object storage, generated files and OPcache.
        $purge = ['LiteSpeed\Purge', 'purge_all_lscache'];
        if (is_callable($purge)) {
            $purge('WPS Cache frontend settings changed');
        }
    }

    private static function changesOutput(Settings $before, Settings $after): bool
    {
        foreach ($after->all() as $key => $value) {
            if ($before->get($key) !== $value && preg_match(
                '/^(?:css_|js_|excluded_(?:css|js)_|remove_unused_css|speculative_loading|html_minify|lazy_render_|'
                . 'asset_unload_|dns_prefetch_|preconnect_|resource_preload_|self_host_|optimization_safe_mode|'
                . 'media_|image_(?:generate_|adaptive_)|font_|gravatar_|cdn_|bloat_|woo_|heartbeat_|rum_enable)/',
                $key
            )) {
                return true;
            }
        }
        return false;
    }
}
