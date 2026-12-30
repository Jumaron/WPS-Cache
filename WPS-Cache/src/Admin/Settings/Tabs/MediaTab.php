<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class MediaTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard('Image loading', 'Load important images first and wait to download images farther down the page.', static function () use ($renderer): void {
            $renderer->renderToggle('media_lcp_preload', 'Preload the main image', 'Preload the detected Largest Contentful Paint image or the first eligible image.');
            $renderer->renderToggle('media_lazy_load', 'Lazy-load images', 'Load images as visitors scroll. Exclude the main image and any others visible when the page opens.');
            $renderer->renderConditionalGroup(['media_lazy_load' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('media_lazy_load_exclude_count', 'Images to load immediately', 'Skip lazy loading for the first few images so the main content appears sooner. Start with 3.', 'number', ['min' => 0]);
            }, 'all', 'Image lazy-loading settings');
            $renderer->renderToggle('media_lazy_backgrounds', 'Lazy-load CSS backgrounds', 'Wait until the element approaches the screen to load inline background images.');
        }, 'images');

        $renderer->renderCard('Image display', 'Choose the right image size for each screen and reserve space while images load.', static function () use ($renderer): void {
            $renderer->renderToggle('media_responsive_images', 'Add missing srcset and sizes attributes', 'Use WordPress attachment data to help browsers choose the right image size.');
            $renderer->renderToggle('media_add_dimensions', 'Add missing image dimensions', 'Set image width and height when known to reduce layout shifts.');
            $renderer->renderToggle('media_lqip', 'Show image placeholders', 'Reserve a neutral background while lazy-loaded images appear.');
        }, 'experience');

        $renderer->renderCard('Video and embeds', 'Delay loading players and maps until visitors scroll near them or click to open them.', static function () use ($renderer): void {
            $renderer->renderToggle('media_lazy_load_video', 'Lazy-load HTML video', 'Ask the browser to wait before downloading video. Autoplay and existing loading preferences stay unchanged.');
            $renderer->renderToggle('media_lazy_load_iframes', 'Lazy-load iframes', 'Delay loading embedded content such as videos and maps.');
            $renderer->renderToggle('media_youtube_facade', 'Load YouTube on click', 'Show a thumbnail until the visitor starts the video.');
            $renderer->renderToggle('media_vimeo_facade', 'Load Vimeo on click', 'Wait until the visitor clicks before loading the video player.');
            $renderer->renderToggle('media_maps_facade', 'Load Google Maps on click', 'Show a button in place of each map until the visitor clicks.');
        }, 'media');

        $renderer->formEnd();
    }
}
