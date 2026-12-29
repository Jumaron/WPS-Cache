<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class TweaksTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();
        $renderer->renderCard(
            "Cleanup",
            "Remove bloat.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "bloat_disable_emojis",
                    "Disable Emojis",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_disable_embeds",
                    "Disable Embeds",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_remove_jquery_migrate",
                    "Remove jQuery Migrate",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_remove_dashicons",
                    "Remove Dashicons",
                    "Frontend only.",
                );
                $renderer->renderToggle(
                    "bloat_remove_query_strings",
                    "Remove Query Strings",
                    "",
                );
            },
            "dashicons-trash",
        );
        $renderer->renderCard(
            "Security",
            "Hardening.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "bloat_disable_xmlrpc",
                    "Disable XML-RPC",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_disable_user_enumeration",
                    "Disable User Enumeration",
                    "Block author scans and user REST endpoints.",
                );
                $renderer->renderToggle(
                    "bloat_hide_wp_version",
                    "Hide WP Version",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_remove_wlw_rsd",
                    "Remove WLW & RSD",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_remove_shortlink",
                    "Remove Shortlinks",
                    "",
                );
                $renderer->renderToggle(
                    "bloat_disable_self_pingbacks",
                    "Disable Self Pingbacks",
                    "",
                );
                $renderer->renderToggle("bloat_disable_rss", "Disable RSS feeds", "Remove discovery links and feed endpoints.");
            },
            "dashicons-shield",
        );
        $renderer->renderCard(
            "WooCommerce assets",
            "Reduce storefront scripts on pages that do not need them.",
            static function () use ($renderer): void {
                $renderer->renderToggle("woo_disable_cart_fragments", "Disable cart fragments", "Removes the AJAX cart-fragments script.");
                $renderer->renderToggle("woo_unload_assets", "Unload WooCommerce assets elsewhere", "Dequeues common WooCommerce CSS/JS outside shop, cart, checkout, and account pages.");
            },
            "dashicons-cart",
        );
        $renderer->renderCard(
            "Heartbeat",
            "Server load.",
            static function () use ($renderer): void {
                $renderer->renderRadioGroup(
                    "heartbeat_frequency",
                    "Frequency",
                    "Interval in seconds.",
                    [
                        "15" => "15s",
                        "30" => "30s",
                        "60" => "60s",
                        "120" => "120s",
                    ],
                );
                echo '<p class="wpsc-setting-label wpsc-disable-locations">Disable Locations</p>';
                $renderer->renderToggle(
                    "heartbeat_disable_admin",
                    "Admin",
                    "",
                );
                $renderer->renderToggle(
                    "heartbeat_disable_dashboard",
                    "Dashboard",
                    "",
                );
                $renderer->renderToggle(
                    "heartbeat_disable_frontend",
                    "Frontend",
                    "",
                );
                $renderer->renderToggle(
                    "heartbeat_disable_editor",
                    "Post Editor",
                    "",
                );
            },
            "dashicons-heart",
        );
        $renderer->formEnd();
    }
}
