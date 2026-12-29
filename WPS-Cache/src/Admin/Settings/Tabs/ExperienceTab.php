<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class ExperienceTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();
        $renderer->renderCard('CSS delivery', 'Aggregation and async delivery are opt-in because theme compatibility varies.', static function () use ($renderer): void {
            $renderer->renderToggle('css_combine', 'Combine simple local CSS', 'Complex handles and inline data are kept separate.');
            $renderer->renderConditionalGroup(['css_combine' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('excluded_css_minify', 'CSS combine exclusions', 'Handles, filenames, or URL fragments that must remain separate, one per line.', ['placeholder' => "checkout-style\nlegacy.css"]);
            }, 'all', 'CSS combine exclusions');
            $renderer->renderToggle('css_async', 'Load non-critical CSS asynchronously', 'Styles tagged data-wpsc-critical and media styles remain blocking.');
            $renderer->renderToggle('css_rendered_profiles', 'Collect rendered CSS profiles', 'A same-origin browser audit records selectors used by each URL and desktop/mobile/tablet viewport.');
            $renderer->renderConditionalGroup(['css_rendered_profiles' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('css_critical_rendered', 'Inline rendered critical CSS', 'Use the collected above-the-fold profile with a browser-generated fallback.');
                $renderer->renderToggle('css_linked_prune', 'Remove unused linked CSS', 'Replace profiled same-origin stylesheets with a generated per-page used-CSS file.');
                $renderer->renderInput('css_profile_retention', 'Profile retention', 'Days before an expired profile is collected again.', 'number', ['min' => 1, 'max' => 365]);
            }, 'all', 'Rendered CSS profile settings');
        }, 'dashicons-art');
        $renderer->renderCard('JavaScript delivery', 'Tune parsing and interaction delay behavior.', static function () use ($renderer): void {
            $renderer->renderToggle('js_combine', 'Combine simple local JavaScript', 'Scripts with inline data or conditionals remain separate.');
            $renderer->renderConditionalGroup(['js_combine' => ['1']], static function () use ($renderer): void {
                $renderer->renderTextarea('excluded_js_minify', 'JavaScript combine exclusions', 'Handles, filenames, or URL fragments that must remain separate, one per line.', ['placeholder' => "checkout-script\nlegacy.js"]);
            }, 'all', 'JavaScript combine exclusions');
            $renderer->renderToggle('js_defer_inline', 'Defer inline JavaScript', 'Eligible blocks run after DOMContentLoaded.');
            $renderer->renderConditionalGroup(['js_delay' => ['1']], static function () use ($renderer): void {
                $renderer->renderRadioGroup('js_delay_strategy', 'Delay strategy', 'Run after interaction, during idle time, or after a consent event.', ['interaction' => 'First interaction', 'idle' => 'Browser idle', 'consent' => 'Consent event']);
                $renderer->renderInput('js_delay_timeout', 'Fallback timeout', 'Milliseconds before delayed scripts run even without interaction.', 'number', ['min' => 0, 'max' => 30000]);
            }, 'all', 'JavaScript delay settings');
        }, 'dashicons-editor-code');
        $renderer->renderCard('HTML and rendering', 'Optimize markup and below-fold rendering without coupling to page caching.', static function () use ($renderer): void {
            $renderer->renderToggle('html_minify', 'Minify HTML', 'Preserves script, style, template, textarea, and pre blocks.');
            $renderer->renderTextarea('lazy_render_selectors', 'Lazy-render selectors', 'Simple class, ID, or element selectors receive content-visibility.', ['placeholder' => ".site-footer\n#related-posts"]);
            $renderer->renderTextarea('asset_unload_rules', 'Script Manager rules', 'handle|script/style|URL wildcard|role wildcard', ['placeholder' => "wc-cart-fragments|script|*|visitor\ncontact-form-7|style|/blog/*|*"]);
        }, 'dashicons-layout');
        $renderer->renderCard('Resource hints', 'Add explicit connection and preload hints.', static function () use ($renderer): void {
            $renderer->renderTextarea('dns_prefetch_urls', 'DNS prefetch origins', 'Absolute origins, one per line.');
            $renderer->renderTextarea('preconnect_urls', 'Preconnect origins', 'Absolute origins, one per line.');
            $renderer->renderTextarea('resource_preload_urls', 'Resource preloads', 'Images, CSS, JS, fonts, or fetch URLs.');
            $renderer->renderTextarea('font_preload_urls', 'Font preloads', 'Font URLs receive the correct as and crossorigin attributes.');
            $renderer->renderToggle('font_auto_preload_localized', 'Auto-preload localized fonts', 'Preloads up to four locally cached font files discovered in localized CSS.');
            $renderer->renderTextarea('self_host_asset_urls', 'Self-host external CSS/JS', 'Exact administrator-approved stylesheet or script URLs, cached locally for seven days.');
            $renderer->renderToggle('font_system_stack', 'System-font-first mode', 'Opt-in global system stack for fastest text rendering.');
            $renderer->renderInput('font_subset_text', 'Google Fonts subset text', 'Optional glyph set such as your brand alphabet; Google returns a smaller subsetted WOFF2 file.');
            $renderer->renderToggle('gravatar_local_cache', 'Cache Gravatars locally', 'Downloads trusted Gravatar responses for seven days.');
        }, 'dashicons-networking');
        $renderer->renderCard('Expanded media delivery', 'Responsive and below-fold delivery controls.', static function () use ($renderer): void {
            $renderer->renderToggle('media_responsive_images', 'Generate missing srcset/sizes', 'Uses WordPress attachment metadata when an image can be identified.');
            $renderer->renderToggle('media_lcp_preload', 'Preload leading/LCP image', 'Emits an image preload for the first eager candidate.');
            $renderer->renderToggle('media_lqip', 'Lightweight placeholder styling', 'Adds a neutral placeholder while lazy images load.');
            $renderer->renderToggle('media_lazy_backgrounds', 'Lazy-load CSS backgrounds', 'Inline background URLs load through IntersectionObserver.');
            $renderer->renderToggle('media_lazy_load_video', 'Lazy-load native video', 'Defers source loading until near the viewport.');
            $renderer->renderToggle('media_vimeo_facade', 'Vimeo click facade', 'Replaces embeds with a lightweight consent-friendly loader.');
            $renderer->renderToggle('media_maps_facade', 'Google Maps click facade', 'Replaces maps with a lightweight click-to-load surface.');
        }, 'dashicons-format-video');
        $renderer->formEnd();
    }
}
