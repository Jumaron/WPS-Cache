<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class ExperienceTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard('Page content', 'Reduce HTML size and delay rendering offscreen content, even with page caching off.', static function () use ($renderer): void {
            $renderer->renderToggle('html_minify', 'Minify HTML', 'Keep script, style, template, textarea and pre blocks intact.');
            $renderer->renderToggle('gravatar_local_cache', 'Cache Gravatars locally', 'Download avatars in the background. Until a local copy is ready, visitors load the original Gravatar URL. Copies refresh after seven days.');
            $renderer->renderTextarea('lazy_render_selectors', 'Elements to render later', 'Enter one class, ID or element selector per line to apply content-visibility to offscreen content.', ['placeholder' => ".site-footer\n#related-posts"]);
        }, 'experience');

        $renderer->renderCard('Web fonts', 'Choose where to serve fonts and what visitors see while they load.', static function () use ($renderer): void {
            $renderer->renderToggle('font_system_stack', 'Prefer system fonts', 'Use the device’s built-in fonts for body text across your site.');
            $renderer->renderToggle('font_display_swap', 'Use font-display: swap', 'Show text in a fallback font until the web font loads.');
            $renderer->renderToggle('font_localize_google', 'Host Google Fonts locally', 'Download supported fonts to your server and serve them from your site.');
            $renderer->renderConditionalGroup(['font_localize_google' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('font_auto_preload_localized', 'Preload locally hosted fonts', 'Preload up to four cached font files found in locally hosted CSS.');
                $renderer->renderInput('font_subset_text', 'Google Fonts subset text', 'Optional. Google receives this text and returns a WOFF2 file with only those characters.');
            }, 'all', 'Locally hosted Google Fonts');
            $renderer->renderTextarea('font_preload_urls', 'Additional fonts to preload', 'Enter one font URL per line. WPS Cache adds the as and crossorigin attributes.');
        }, 'tweaks');

        $renderer->renderCard('Resource hints', 'Tell browsers which connections and files to prepare early.', static function () use ($renderer): void {
            $renderer->renderTextarea('dns_prefetch_urls', 'DNS prefetch', 'Look up domain names in advance. Enter one full origin per line, such as https://cdn.example.com.');
            $renderer->renderTextarea('preconnect_urls', 'Preconnect origins', 'Open connections to important servers early. Enter one full origin per line, such as https://cdn.example.com.');
            $renderer->renderTextarea('resource_preload_urls', 'Files to preload', 'Enter one image, CSS, JavaScript, font or fetch URL per line.');
        }, 'cdn');

        $renderer->renderCard(
            "Link preloading",
            "WordPress 6.8+ already prefetches eligible links by default. Prerendering can use more bandwidth and server resources.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "speculative_loading",
                    "Prerender likely destinations",
                    "For signed-out visitors with pretty permalinks. Supported browsers prepare pages before a click. Others can prefetch on hover.",
                );
            },
            "bolt",
        );

        $renderer->formEnd();
    }
}
