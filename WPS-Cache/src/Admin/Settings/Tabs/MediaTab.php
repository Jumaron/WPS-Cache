<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class MediaTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();
        $renderer->renderCard(
            "Lazy Loading",
            "Load media only when visible.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "media_lazy_load",
                    "Lazy Load Images",
                    "Native lazy loading.",
                );
                $renderer->renderToggle(
                    "media_lazy_load_iframes",
                    "Lazy-load iframes",
                    "Use native browser lazy loading for embeds.",
                );
                $renderer->renderConditionalGroup(['media_lazy_load' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput(
                        "media_lazy_load_exclude_count",
                        "Leading image exclusions",
                        "Keep this many early images eager to protect Largest Contentful Paint. Recommended: 3.",
                        "number",
                        ["min" => "0"],
                    );
                }, 'all', 'Image lazy-loading settings');
            },
            "dashicons-images-alt2",
        );
        $renderer->renderCard(
            "Optimization",
            "Layout shifts & Facades.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "media_add_dimensions",
                    "Add Missing Dimensions",
                    "Fixes CLS.",
                );
                $renderer->renderToggle(
                    "media_youtube_facade",
                    "YouTube Facade",
                    "Static thumbnail for videos.",
                );
            },
            "dashicons-video-alt3",
        );
        $renderer->formEnd();
    }
}
