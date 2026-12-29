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
            "Content delivery network",
            "Choose which CDN serves your stylesheets, scripts and media.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "cdn_enable",
                    "Rewrite asset URLs",
                    "Replace local asset URLs with URLs on your CDN.",
                );
                $renderer->renderConditionalGroup(['cdn_enable' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput(
                        "cdn_url",
                        "Default CDN origin",
                        "Use this URL for all supported assets unless you set an override below.",
                        "url",
                        ["placeholder" => "https://cdn.example.com"],
                    );
                    $renderer->renderInput("cdn_css_url", "CSS origin", "Optional URL for stylesheets only.", "url", ["placeholder" => "https://css.example.com"]);
                    $renderer->renderInput("cdn_js_url", "JavaScript origin", "Optional URL for scripts only.", "url", ["placeholder" => "https://js.example.com"]);
                    $renderer->renderInput("cdn_media_url", "Media origin", "Optional URL for images, fonts and other media.", "url", ["placeholder" => "https://media.example.com"]);
                }, 'all', 'CDN origin settings');
            },
            "cdn",
        );
        $renderer->renderCard(
            "Cloudflare",
            "Clear Cloudflare’s cache when you update your site.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "cf_enable",
                    "Connect Cloudflare",
                    "Send purge requests to the Cloudflare zone you specify.",
                );
                $renderer->renderConditionalGroup(['cf_enable' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("cf_api_token", "API token", "Allow cache purges for this zone. Managing the edge rule also requires edit access to Cache Rules. Leave blank to keep the saved token.", "password");
                    $renderer->renderInput("cf_zone_id", "Zone ID", "The 32-character identifier shown in the Cloudflare dashboard.");
                    $renderer->renderToggle("cf_edge_cache", "Manage full-page edge caching", "Requires one shared cache for all devices and a public cache lifetime from your origin. Requests with cookies or query strings bypass this rule.", ['data-requires-parent' => 1]);
                }, 'all', 'Cloudflare connection settings');
            },
            "cdn",
        );
        $renderer->formEnd();
    }
}
