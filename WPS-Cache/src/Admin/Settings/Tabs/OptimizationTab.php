<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class OptimizationTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard('CSS files', 'Check the layout on desktop and mobile after changing these settings.', static function () use ($renderer): void {
            $renderer->renderToggle('css_minify', 'Minify CSS files', 'Remove comments and extra whitespace. Skip this if your theme or CDN already minifies CSS.');
            $renderer->renderToggle('css_combine', 'Combine local stylesheets', 'On HTTP/2 and HTTP/3, browsers can load stylesheets in parallel and cache them separately. Only combine files if testing shows faster page loads.');
            $renderer->renderConditionalGroup(['css_minify' => ['1'], 'css_combine' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('excluded_css_minify', 'CSS file exclusions', 'Skip minification and combining for these stylesheets. Enter one handle, filename or URL fragment per line.', ['placeholder' => "theme-style\nlegacy.css"]);
            }, 'any', 'CSS file exclusions');
        }, 'css_js');

        $renderer->renderCard('CSS delivery', 'Choose which styles the browser needs for the first visible part of each page.', static function () use ($renderer): void {
            $renderer->renderToggle('css_async', 'Load non-critical CSS asynchronously', 'Styles marked data-wpsc-critical and styles with media conditions keep their normal load order.');
            $renderer->renderToggle('remove_unused_css', 'Remove unused inline CSS', 'Experimental. Remove unused selectors from inline style blocks.');
            $renderer->renderConditionalGroup(['remove_unused_css' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('css_safelist', 'Always keep these selectors', 'Enter one class or ID per line to protect styles applied after page load.', ['placeholder' => ".is-active\n#mobile-menu"]);
            }, 'all', 'Unused CSS safelist');
            $renderer->renderToggle('css_rendered_profiles', 'Collect rendered CSS profiles', 'Open a signed administrator preview to record the styles used on that page and device.');
            $renderer->renderConditionalGroup(['css_rendered_profiles' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('css_critical_rendered', 'Inline critical CSS', 'Embed the recorded styles for the first visible part of each page, with a browser-generated fallback.', ['data-requires-parent' => 1]);
                $renderer->renderToggle('css_linked_prune', 'Remove unused CSS from stylesheets', 'Replace profiled local stylesheets with a file containing only the styles each page uses.', ['data-requires-parent' => 1]);
                $renderer->renderInput('css_profile_retention', 'Profile lifetime (days)', 'Open the preview again when a profile expires or the page design changes.', 'number', ['min' => 1, 'max' => 365]);
                $preview = wp_nonce_url(home_url('/'), 'wpsc_optimization_preview', 'wpsc_preview');
                echo '<div class="wpsc-context-action"><p>Save your changes before opening the preview.</p><a class="wpsc-btn-secondary" target="_blank" rel="noopener" href="' . esc_url($preview) . '">Preview homepage <span class="dashicons dashicons-external" aria-hidden="true"></span></a></div>';
            }, 'all', 'Rendered CSS profile settings');
        }, 'experience');

        $renderer->renderCard('JavaScript files', 'Check menus and forms after changing these settings.', static function () use ($renderer): void {
            $renderer->renderToggle('js_minify', 'Minify JavaScript files', 'Remove comments and extra whitespace. Skip this if your theme or CDN already minifies scripts.');
            $renderer->renderToggle('js_combine', 'Combine local scripts', 'Changing one script can force visitors to download the whole bundle again. Only combine files if testing shows faster page loads.');
            $renderer->renderConditionalGroup(['js_minify' => ['1'], 'js_combine' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('excluded_js_minify', 'JavaScript file exclusions', 'Skip minification and combining for these scripts. Enter one handle, filename or URL fragment per line.', ['placeholder' => "legacy-script\ncheckout.js"]);
            }, 'any', 'JavaScript file exclusions');
        }, 'css_js');

        $renderer->renderCard('JavaScript execution', 'Choose when scripts run. Delay takes priority over both defer settings.', static function () use ($renderer): void {
            $renderer->renderToggle('js_defer', 'Defer JavaScript files', 'Let the browser finish parsing HTML before running eligible scripts.');
            $renderer->renderToggle('js_defer_inline', 'Defer inline JavaScript', 'Run eligible inline scripts after the browser fires DOMContentLoaded.');
            $renderer->renderToggle('js_delay', 'Delay JavaScript', 'Wait for a visitor action or another trigger before running eligible scripts.');
            $renderer->renderConditionalGroup(['js_delay' => ['1']], static function () use ($renderer): void {
                $renderer->renderRadioGroup('js_delay_strategy', 'Script trigger', 'The consent option waits for the wpsc:consent event or the fallback timeout.', ['interaction' => 'First interaction', 'idle' => 'Browser idle', 'consent' => 'Consent event']);
                $renderer->renderInput('js_delay_timeout', 'Fallback timeout (ms)', 'Run scripts after this delay even without the trigger. Set to 0 to wait for the trigger, including consent.', 'number', ['min' => 0, 'max' => 30000]);
            }, 'all', 'JavaScript delay settings');
            $renderer->renderConditionalGroup(['js_defer' => ['1'], 'js_defer_inline' => ['1'], 'js_delay' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('excluded_js_execution', 'Scripts to run immediately', 'Enter one filename, URL fragment or inline code fragment per line to skip both defer and delay.', ['placeholder' => "jquery.js\ncheckout.js"]);
            }, 'any', 'JavaScript execution exclusions');
        }, 'clock');

        $renderer->renderCard('File loading rules', 'Control where scripts and styles come from and which pages load them.', static function () use ($renderer): void {
            $renderer->renderTextarea('self_host_asset_urls', 'Host external CSS and JavaScript locally', 'Enter one approved HTTPS stylesheet or script URL per line. Your server caches each file for seven days.');
            $renderer->renderTextarea('asset_unload_rules', 'Rules to skip scripts and styles', 'Enter one rule per line in the format handle|script/style|URL wildcard|role wildcard.', ['placeholder' => "wc-cart-fragments|script|*|visitor\ncontact-form-7|style|/blog/*|*"]);
        }, 'tweaks');

        $renderer->formEnd();
    }
}
