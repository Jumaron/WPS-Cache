<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use Closure;
use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Contracts\Module;
use WPSCache\Optimization\Media\AdaptiveImageService;
use WPSCache\Optimization\OptimizationMode;

/**
 * Runs frontend HTML transformations independently from page caching.
 *
 * The buffer starts during template_redirect, inside the page-cache buffer. This
 * means transformed HTML is cached when page caching is enabled and is still
 * delivered when page caching is disabled.
 */
final class FrontendOptimizer implements Module
{
    /** @param list<HtmlProcessor|Closure(): HtmlProcessor> $processors */
    public function __construct(private array $processors, private readonly Settings|array $settings = [])
    {
    }

    /**
     * Keep processor order explicit. Only the two modules with REST/AJAX hooks
     * need to exist before WordPress sends a complete HTML document.
     */
    public static function fromSettings(Settings $settings): self
    {
        $options = $settings->all();
        $processors = [];
        if ($settings->enabled('remove_unused_css')) {
            $processors[] = static fn() => new InlineCssPruner($options);
        }
        if ($settings->enabled('css_rendered_profiles')) {
            $processors[] = new RenderedCssOptimizer($settings);
        }
        if ($settings->enabled('css_async')) {
            $processors[] = static fn() => new CssDeliveryOptimizer($options);
        }
        if ($settings->enabled('js_defer') || $settings->enabled('js_delay') || $settings->enabled('js_defer_inline')) {
            $processors[] = static fn() => new JavaScriptOptimizer($options);
        }
        if ($settings->enabled('self_host_asset_urls')) {
            $processors[] = static fn() => new ExternalAssetLocalizer($options);
        }
        if ($settings->enabled('font_localize_google') || $settings->enabled('font_display_swap') || $settings->enabled('font_system_stack')) {
            $processors[] = static fn() => new FontOptimizer($options);
        }
        foreach ([
            'media_lazy_load', 'media_add_dimensions', 'media_responsive_images', 'media_lcp_preload',
            'media_lazy_load_video', 'media_lazy_backgrounds', 'media_lazy_load_iframes',
            'media_youtube_facade', 'media_vimeo_facade', 'media_maps_facade',
        ] as $key) {
            if ($settings->enabled($key)) {
                $processors[] = static fn() => new MediaOptimizer($options);
                break;
            }
        }
        // Adaptive URLs negotiate the format themselves. A static <source>
        // placed first would bypass the requested responsive width.
        if ($settings->enabled('image_adaptive_delivery')) {
            $processors[] = new AdaptiveImageService($settings);
        }
        if ($settings->enabled('image_generate_webp') || $settings->enabled('image_generate_avif')) {
            $processors[] = static fn() => new NextGenImageDelivery($options);
        }
        if ($settings->enabled('cdn_enable') && $settings->string('cdn_url') !== '') {
            $processors[] = static fn() => new CdnRewriter($settings);
        }
        if ($settings->enabled('lazy_render_selectors')) {
            $processors[] = static fn() => new LazyRenderOptimizer($options);
        }
        if ($settings->enabled('dns_prefetch_urls') || $settings->enabled('preconnect_urls')
            || $settings->enabled('resource_preload_urls') || $settings->enabled('font_preload_urls')) {
            $processors[] = static fn() => new ResourceHintOptimizer($options);
        }
        if ($settings->enabled('html_minify')) {
            $processors[] = static fn() => new HtmlMinifier($options);
        }

        return new self($processors, $settings);
    }

    public function id(): string
    {
        return 'frontend-html';
    }

    public function boot(): void
    {
        foreach ($this->processors as $processor) {
            if ($processor instanceof Module) {
                $processor->boot();
            }
        }
        if ($this->processors !== []) {
            add_action('template_redirect', [$this, 'startBuffer'], PHP_INT_MIN);
        }
    }

    public function startBuffer(): void
    {
        if (
            $this->processors === [] ||
            ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' ||
            is_admin() ||
            !OptimizationMode::allows($this->settings) ||
            (is_user_logged_in() && empty($_GET['wpsc_preview']))
        ) {
            return;
        }

        ob_start([$this, 'process']);
    }

    public function process(string $html): string
    {
        if ($html === '' || stripos($html, '</html>') === false) {
            return $html;
        }

        foreach ($this->processors as $index => $processor) {
            try {
                if ($processor instanceof Closure) {
                    $processor = $this->processors[$index] = $processor();
                }
                $html = $processor->process($html);
            } catch (Throwable $exception) {
                error_log(sprintf(
                    '[WPS-Cache] HTML processor %s failed: %s',
                    $processor::class,
                    $exception->getMessage(),
                ));
            }
        }

        return $html;
    }
}
