<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class TweaksTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard('Scripts and styles', 'Enable one change at a time and check your theme and plugins after each change.', static function () use ($renderer): void {
            $renderer->renderToggle('bloat_disable_emojis', 'Use native emoji', 'Remove WordPress emoji scripts, styles and image replacements in feeds and email.');
            $renderer->renderToggle('bloat_disable_embeds', 'Remove WordPress embed helpers', 'Skip the WordPress post embed script and discovery links. Embedded posts may no longer resize correctly.');
            $renderer->renderToggle('bloat_remove_jquery_migrate', 'Remove jQuery Migrate', 'Skip the compatibility script on public pages. Older themes or plugins may need it.');
            $renderer->renderToggle('bloat_remove_dashicons', 'Remove Dashicons for visitors', 'Skip the WordPress icon font for signed-out visitors. Check menu and button icons.');
            $renderer->renderToggle('bloat_remove_query_strings', 'Strip local asset versions', 'Removing ver from public script and style URLs can leave visitors with stale files after updates.');
        }, 'css_js');

        $renderer->renderCard('Page metadata', 'Choose which discovery links and tags WordPress includes on public pages.', static function () use ($renderer): void {
            $renderer->renderToggle('bloat_hide_wp_version', 'Hide the WordPress generator tag', 'Omit the WordPress version from generator tags on pages and in feeds.');
            $renderer->renderToggle('bloat_remove_wlw_rsd', 'Hide the RSD link', 'Remove the discovery link that remote publishing tools use to find XML-RPC.');
            $renderer->renderToggle('bloat_remove_shortlink', 'Remove shortlinks', 'Omit the short URL from the page markup and HTTP headers.');
            $renderer->renderToggle('bloat_disable_rss', 'Hide RSS feed links', 'Remove feed discovery links from the page header. Feed URLs still work.');
        }, 'experience');

        $renderer->renderCard('Author pages and publishing', 'Check that your site and connected apps can work without these features.', static function () use ($renderer): void {
            $renderer->renderToggle('bloat_disable_user_enumeration', 'Restrict author lookups', 'Redirect author archives to the homepage and hide WordPress user REST routes from signed-out visitors.');
            $renderer->renderToggle('bloat_disable_xmlrpc', 'Disable XML-RPC authentication', 'Block authenticated publishing and hide the pingback header. Unauthenticated methods can still run.');
            $renderer->renderToggle('bloat_disable_self_pingbacks', 'Disable self-pingbacks', 'Skip pingbacks when one post links to another on your site.');
        }, 'tweaks');

        $renderer->renderCard('WooCommerce assets', 'Check product buttons, custom storefront templates and mini carts before leaving these options on.', static function () use ($renderer): void {
            $renderer->renderToggle('woo_unload_assets', 'Limit WooCommerce files to store pages', 'Skip common scripts and styles outside store pages and detected product blocks or shortcodes.');
            $renderer->renderToggle('woo_disable_cart_fragments', 'Disable classic cart fragments', 'WooCommerce 7.8+ already loads this script selectively. Removing it can stop the classic mini cart from updating.');
        }, 'tweaks');

        $renderer->renderCard('Heartbeat', 'WordPress uses these background requests for autosave, post locking and session checks.', static function () use ($renderer): void {
            $renderer->renderRadioGroup('heartbeat_frequency', 'Request interval', 'WordPress can adjust the interval while editing or when the tab is inactive.', [
                '15' => '15s',
                '30' => '30s',
                '60' => 'Default (60s)',
                '120' => '120s',
            ]);
            $renderer->renderToggle('heartbeat_disable_frontend', 'Disable on public pages', 'Plugins that use Heartbeat for live updates may stop refreshing.');
            $renderer->renderToggle('heartbeat_disable_admin', 'Disable across the admin area', 'Stops session expiry alerts across the admin area and can interrupt autosave and post locking.');
            $renderer->renderConditionalGroup(['heartbeat_disable_admin' => ['0']], static function () use ($renderer): void {
                $renderer->renderToggle('heartbeat_disable_dashboard', 'Disable on the dashboard', 'Stop automatic widget updates and session expiry alerts on the dashboard.');
                $renderer->renderToggle('heartbeat_disable_editor', 'Disable in the post editor', 'Stops session expiry alerts in the editor and can interrupt autosave and post locking.');
            }, 'all', 'Individual admin screens');
        }, 'monitoring');
        $renderer->formEnd();
    }
}
