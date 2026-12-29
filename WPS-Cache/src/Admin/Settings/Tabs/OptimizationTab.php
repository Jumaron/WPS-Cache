<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class OptimizationTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard(
            "CSS Optimization",
            "Minify and clean up styles.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "css_minify",
                    "Minify CSS files",
                    "Remove comments and unnecessary whitespace from local stylesheets.",
                );
                $renderer->renderConditionalGroup(['css_minify' => ['1']], static function () use ($renderer): void {
                    $renderer->renderTextarea(
                        "excluded_css_minify",
                        "CSS file exclusions",
                        "Handles, filenames, or URL fragments to leave untouched, one per line.",
                        ["placeholder" => "theme-style\nlegacy.css"],
                    );
                }, 'all', 'CSS minification exclusions');

                $renderer->renderToggle(
                    "remove_unused_css",
                    "Prune unused inline CSS",
                    "Experimental selector pruning for inline style blocks; this is separate from rendered critical CSS.",
                );
                $renderer->renderConditionalGroup(['remove_unused_css' => ['1']], static function () use ($renderer): void {
                    $renderer->renderTextarea(
                        "css_safelist",
                        "Always keep these selectors",
                        "Protect dynamic classes and IDs that are added after page load.",
                        ["placeholder" => ".is-active\n#mobile-menu"],
                    );
                }, 'all', 'Unused CSS safelist');
            },
            "dashicons-art",
        );

        $renderer->renderCard(
            "JavaScript Optimization",
            "Manage script execution.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "js_minify",
                    "Minify JavaScript files",
                    "Remove comments and unnecessary whitespace from local scripts.",
                );
                $renderer->renderConditionalGroup(['js_minify' => ['1']], static function () use ($renderer): void {
                    $renderer->renderTextarea(
                        "excluded_js_minify",
                        "JavaScript file exclusions",
                        "Handles, filenames, or URL fragments to leave untouched, one per line.",
                        ["placeholder" => "legacy-script\ncheckout.js"],
                    );
                }, 'all', 'JavaScript minification exclusions');

                $renderer->renderToggle(
                    "js_defer",
                    "Defer JavaScript",
                    "Let HTML parsing finish before eligible scripts execute.",
                );
                $renderer->renderToggle(
                    "js_delay",
                    "Delay JavaScript",
                    "Wait for visitor interaction before running eligible scripts.",
                );
                $renderer->renderConditionalGroup(['js_defer' => ['1'], 'js_delay' => ['1']], static function () use ($renderer): void {
                    $renderer->renderTextarea(
                        "excluded_js_execution",
                        "Execution exclusions",
                        "Scripts that must run immediately, one handle or filename per line.",
                        ["placeholder" => "jquery.js\ncheckout.js"],
                    );
                }, 'any', 'JavaScript execution exclusions');
            },
            "dashicons-editor-code",
        );

        $renderer->renderCard(
            "Font Optimization",
            "Google Fonts handling.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "font_localize_google",
                    "Localize Google Fonts",
                    "Serve locally.",
                );
                $renderer->renderToggle(
                    "font_display_swap",
                    "Force Display Swap",
                    "Ensure text visibility.",
                );
            },
            "dashicons-editor-textcolor",
        );

        $renderer->formEnd();
    }
}
