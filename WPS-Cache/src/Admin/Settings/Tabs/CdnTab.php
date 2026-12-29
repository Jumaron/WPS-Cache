<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class CdnTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();
        $renderer->renderCard(
            "CDN",
            "Global content delivery.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "cdn_enable",
                    "Enable CDN rewriting",
                    "Serve eligible assets from your CDN origin.",
                );
                $renderer->renderConditionalGroup(['cdn_enable' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput(
                        "cdn_url",
                        "Default CDN origin",
                        "Used for every supported asset type unless overridden below.",
                        "url",
                        ["placeholder" => "https://cdn.example.com"],
                    );
                    $renderer->renderInput("cdn_css_url", "CSS origin", "Optional origin used only for stylesheets.", "url", ["placeholder" => "https://css.example.com"]);
                    $renderer->renderInput("cdn_js_url", "JavaScript origin", "Optional origin used only for scripts.", "url", ["placeholder" => "https://js.example.com"]);
                    $renderer->renderInput("cdn_media_url", "Media origin", "Optional origin used for images, fonts, and media.", "url", ["placeholder" => "https://media.example.com"]);
                }, 'all', 'CDN origin settings');
            },
            "dashicons-earth",
        );
        $renderer->renderCard(
            "Cloudflare",
            "Edge Cache.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "cf_enable",
                    "Connect Cloudflare",
                    "Purge the configured zone when WordPress content changes.",
                );
                $renderer->renderConditionalGroup(['cf_enable' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("cf_api_token", "API token", "Use a scoped token with cache-purge permissions. Leave blank to keep it.", "password");
                    $renderer->renderInput("cf_zone_id", "Zone ID", "The 32-character identifier shown in the Cloudflare dashboard.");
                    $renderer->renderToggle("cf_edge_cache", "Manage full-page edge caching", "Synchronize an anonymous HTML cache rule through the Cloudflare API.");
                }, 'all', 'Cloudflare connection settings');
            },
            "dashicons-cloud-saved",
        );
        $renderer->formEnd();
    }
}
