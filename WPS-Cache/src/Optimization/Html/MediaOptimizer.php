<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Optimization\Media\ImagePreload;

/** Native loading hints, responsive image metadata and lightweight embed facades. */
final class MediaOptimizer implements HtmlProcessor
{
    private int $imageCount = 0;
    private readonly string $siteUrl;
    private readonly string $contentPath;
    private readonly ?string $regexPattern;
    /** @var array<string, array|false> False marks a missing or invalid file. */
    private array $dimensionCache = [];
    /** @var array<string, true> Transients already checked by the bulk fetch. */
    private array $dimensionMisses = [];
    /** @var array<string, string> */
    private array $responsiveAttributes = [];
    private ?string $lcpUrl = null;
    private ?string $detectedLcpPath = null;
    /** @var array<string, true> */
    private array $detectedAboveFoldPaths = [];

    public function __construct(private readonly array $settings)
    {
        $this->siteUrl = rtrim(site_url(), '/') . '/';
        $this->contentPath = rtrim((string) parse_url(content_url('/'), PHP_URL_PATH), '/');
        $tags = [];
        if (!empty($settings['media_lazy_load']) || !empty($settings['media_add_dimensions'])
            || !empty($settings['media_responsive_images']) || !empty($settings['media_lcp_preload'])) {
            $tags[] = 'img';
        }
        if (!empty($settings['media_lazy_load_iframes']) || !empty($settings['media_youtube_facade'])
            || !empty($settings['media_vimeo_facade']) || !empty($settings['media_maps_facade'])) {
            $tags[] = 'iframe';
        }
        $this->regexPattern = $tags === [] ? null : '~<(' . implode('|', $tags) . ')\s+([^>]+)>(?:\s*</iframe\s*>)?~i';
    }

    private function loadImageHints(): void
    {
        $requestPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        $lcpMap = get_option('wpsc_lcp_images', []);
        $aboveFoldMap = get_option('wpsc_above_fold_images', []);
        $lcp = $lcpMap[$requestPath]['image'] ?? null;
        $this->detectedLcpPath = is_string($lcp) ? $lcp : null;
        $images = (array) ($aboveFoldMap[$requestPath]['images'] ?? []);
        $this->detectedAboveFoldPaths = array_fill_keys(array_filter($images, 'is_string'), true);
    }

    public function process(string $html): string
    {
        $this->imageCount = 0;
        $this->lcpUrl = null;
        $this->responsiveAttributes = [];
        $hasImages = $this->regexPattern !== null && stripos($html, '<img') !== false;
        if ($this->regexPattern !== null && ($hasImages || stripos($html, '<iframe') !== false)) {
            if ($hasImages) {
                if (!empty($this->settings['media_lazy_load']) || !empty($this->settings['media_lcp_preload'])) {
                    $this->loadImageHints();
                }
                if (!empty($this->settings['media_add_dimensions'])) {
                    $this->primeDimensionCache($html);
                }
            }
            $html = preg_replace_callback($this->regexPattern, function (array $match): string {
                return strcasecmp($match[1], 'img') === 0
                    ? $this->processImage($match[0], $match[2])
                    : $this->processIframe($match[0], $match[2]);
            }, $html) ?? $html;
        }

        if (!empty($this->settings['media_lazy_load_video']) && stripos($html, '<video') !== false) {
            $html = $this->lazyLoadVideos($html);
        }
        if (!empty($this->settings['media_lazy_backgrounds']) && stripos($html, 'background') !== false) {
            $html = $this->lazyLoadBackgrounds($html);
        }
        if (!empty($this->settings['media_youtube_facade']) && str_contains($html, 'wpsc-youtube-wrapper')) {
            $html = str_replace('</body>', $this->getFacadeAssets() . '</body>', $html);
        }
        if ((!empty($this->settings['media_vimeo_facade']) || !empty($this->settings['media_maps_facade']))
            && str_contains($html, 'wpsc-embed-facade')) {
            $html = str_replace('</body>', $this->getGenericFacadeAssets() . '</body>', $html);
        }
        if (!empty($this->settings['media_lcp_preload']) && $this->lcpUrl !== null) {
            $preload = ImagePreload::link($this->lcpUrl);
            $html = str_replace('</head>', $preload . '</head>', $html);
        }

        return $html;
    }

    private function processImage(string $tag, string $attrs): string
    {
        $isAboveFold = ++$this->imageCount <= (int) ($this->settings['media_lazy_load_exclude_count'] ?? 3);
        $sourceUrl = null;
        if (preg_match('/(?:^|\s)src=["\']([^"\']+)["\']/i', $attrs, $source) === 1) {
            $sourceUrl = html_entity_decode($source[1], ENT_QUOTES | ENT_HTML5);
            if ($this->detectedAboveFoldPaths !== [] || $this->detectedLcpPath !== null) {
                $path = (string) parse_url($sourceUrl, PHP_URL_PATH);
                $isAboveFold = $isAboveFold || isset($this->detectedAboveFoldPaths[$path]);
                if ($path === $this->detectedLcpPath) {
                    $this->lcpUrl = $sourceUrl;
                    $isAboveFold = true;
                }
            }
            if ($isAboveFold) {
                $this->lcpUrl ??= $sourceUrl;
            }
        }

        if (!empty($this->settings['media_add_dimensions']) && $sourceUrl !== null
            && (stripos($attrs, 'width=') === false || stripos($attrs, 'height=') === false)) {
            $tag = $this->addDimensions($tag, $attrs, $sourceUrl);
        }

        $attributes = '';
        if (!empty($this->settings['media_lazy_load']) && !$isAboveFold
            && stripos($attrs, 'data-no-lazy') === false && stripos($attrs, 'loading=') === false) {
            $attributes .= ' loading="lazy"';
            if (stripos($attrs, 'decoding=') === false) {
                $attributes .= ' decoding="async"';
            }
            if (!empty($this->settings['media_lqip']) && stripos($attrs, 'style=') === false) {
                $placeholder = 'background:#f0f2f5;';
                if ($sourceUrl !== null && $this->isLocal($sourceUrl)) {
                    $path = $this->urlToPath($sourceUrl);
                    $lqip = preg_replace('/\.[^.]+$/', '.wps-lqip.jpg', $path);
                    if (is_string($lqip) && $lqip !== $path && is_file($lqip)) {
                        $url = preg_replace('/\.[^.?]+(?=\?.*|$)/', '.wps-lqip.jpg', $sourceUrl, 1);
                        $placeholder = 'background-image:url(&quot;' . esc_url((string) $url) . '&quot;);';
                    }
                }
                $attributes .= ' style="' . $placeholder . 'background-size:cover;background-position:center;"';
            }
        } elseif ($isAboveFold && (!empty($this->settings['media_lazy_load']) || !empty($this->settings['media_lcp_preload']))) {
            if (stripos($attrs, 'loading=') === false) {
                $attributes .= ' loading="eager"';
            }
            if (stripos($attrs, 'fetchpriority=') === false && !preg_match('/\bloading=["\']lazy/i', $attrs)) {
                $attributes .= ' fetchpriority="high"';
            }
        }

        if ($sourceUrl !== null && !empty($this->settings['media_responsive_images'])
            && stripos($attrs, 'srcset=') === false && function_exists('attachment_url_to_postid')) {
            $attributes .= $this->responsiveAttributes[$sourceUrl] ??= $this->responsiveImageAttributes($sourceUrl);
        }
        return $attributes === '' ? $tag : substr_replace($tag, $attributes, 4, 0);
    }

    private function responsiveImageAttributes(string $source): string
    {
        $id = attachment_url_to_postid($source);
        if ($id <= 0) {
            return '';
        }
        $srcset = wp_get_attachment_image_srcset($id, 'full');
        if (!is_string($srcset) || $srcset === '') {
            return '';
        }
        $sizes = wp_get_attachment_image_sizes($id, 'full');
        $attributes = ' srcset="' . esc_attr($srcset) . '"';
        return is_string($sizes) && $sizes !== '' ? $attributes . ' sizes="' . esc_attr($sizes) . '"' : $attributes;
    }

    private function processIframe(string $tag, string $attrs): string
    {
        // 1. YouTube Facade
        if (!empty($this->settings["media_youtube_facade"])) {
            // Check if it's YouTube
            if (
                preg_match(
                    '/src=["\'](https?:)?\/\/(www\.)?(youtube\.com\/embed\/|youtu\.be\/)([^"\?]+)([^"\']*)["\']/i',
                    $attrs,
                    $ytMatches,
                )
            ) {
                $videoId = $ytMatches[4];
                $params = $ytMatches[5]; // query params
                return $this->createYouTubeFacade($videoId, $params, $attrs);
            }
        }

        if (
            (!empty($this->settings['media_vimeo_facade']) && stripos($attrs, 'vimeo.com') !== false) ||
            (!empty($this->settings['media_maps_facade']) && (stripos($attrs, 'google.com/maps') !== false || stripos($attrs, 'maps.google') !== false))
        ) {
            if (preg_match('/src=["\']([^"\']+)["\']/i', $attrs, $source) === 1) {
                return '<button type="button" class="wpsc-embed-facade" data-wpsc-src="' . esc_attr($source[1]) . '"><span>Load embedded content</span></button>';
            }
        }

        // 2. Lazy Load Generic Iframes
        if (!empty($this->settings["media_lazy_load_iframes"])) {
            if (stripos($attrs, "loading=") === false) {
                $tag = substr_replace($tag, ' loading="lazy"', 7, 0);
            }
        }

        return $tag;
    }

    private function lazyLoadVideos(string $html): string
    {
        $changed = false;
        $html = preg_replace_callback('~<video\b([^>]*)>(.*?)</video>~is', static function (array $match) use (&$changed): string {
            if (stripos($match[1], 'data-wpsc-lazy-video') !== false) {
                return $match[0];
            }
            $changed = true;
            $attributes = preg_replace('/\bpreload=["\'][^"\']*["\']/i', '', $match[1]) ?? $match[1];
            $attributes = preg_replace('/(?<=\s)src=(["\'])([^"\']+)\1/i', 'data-wpsc-src=$1$2$1', $attributes) ?? $attributes;
            $content = preg_replace('/(?<=\s)src=(["\'])([^"\']+)\1/i', 'data-wpsc-src=$1$2$1', $match[2]) ?? $match[2];
            return '<video preload="none" data-wpsc-lazy-video' . $attributes . '>' . $content . '</video>';
        }, $html) ?? $html;
        if ($changed) {
            $script = '<script id="wpsc-video-lazy">var wpscVideoObserver=new IntersectionObserver((e,o)=>e.forEach(x=>{if(x.isIntersecting){if(x.target.dataset.wpscSrc){x.target.src=x.target.dataset.wpscSrc;x.target.removeAttribute("data-wpsc-src")}x.target.querySelectorAll("[data-wpsc-src]").forEach(s=>{s.src=s.dataset.wpscSrc;s.removeAttribute("data-wpsc-src")});x.target.load();o.unobserve(x.target)}}),{rootMargin:"300px"});document.querySelectorAll("[data-wpsc-lazy-video]").forEach(v=>wpscVideoObserver.observe(v));</script>';
            $html = str_replace('</body>', $script . '</body>', $html);
        }
        return $html;
    }

    private function lazyLoadBackgrounds(string $html): string
    {
        $changed = false;
        $html = preg_replace_callback('/style=(["\'])([^"\']*background(?:-image)?\s*:\s*url\(([^)]+)\)[^"\']*)\1/i', static function (array $match) use (&$changed): string {
            $changed = true;
            $style = preg_replace('/background(?:-image)?\s*:\s*url\([^)]+\)/i', 'background-image:none', $match[2], 1) ?? $match[2];
            return 'style=' . $match[1] . $style . $match[1] . ' data-wpsc-bg=' . $match[1] . trim($match[3], " \t\n\r\0\x0B\"'") . $match[1];
        }, $html) ?? $html;
        if ($changed) {
            $script = '<script id="wpsc-bg-lazy">(()=>{const observer=new IntersectionObserver((e,o)=>e.forEach(x=>{if(x.isIntersecting){x.target.style.backgroundImage="url(\""+x.target.dataset.wpscBg+"\")";x.target.removeAttribute("data-wpsc-bg");o.unobserve(x.target)}}),{rootMargin:"300px"});document.querySelectorAll("[data-wpsc-bg]").forEach(el=>observer.observe(el))})();</script>';
            $html = str_replace('</body>', $script . '</body>', $html);
        }
        return $html;
    }

    private function getGenericFacadeAssets(): string
    {
        return '<style>.wpsc-embed-facade{display:grid;place-items:center;width:100%;min-height:240px;border:0;background:#151922;color:#fff;cursor:pointer}.wpsc-embed-facade span{padding:1rem 1.5rem;background:#fff;color:#111;border-radius:999px}</style><script>document.addEventListener("click",function(e){var b=e.target.closest(".wpsc-embed-facade");if(!b)return;var f=document.createElement("iframe");f.src=b.dataset.wpscSrc;f.loading="lazy";f.allowFullscreen=true;f.style.cssText="width:100%;min-height:360px;border:0";b.replaceWith(f)});</script>';
    }

    private function addDimensions(string $tag, string $attrs, string $url): string
    {
        if (!$this->isLocal($url)) {
            return $tag;
        }
        $path = $this->urlToPath($url);
        if ($path === '') {
            return $tag;
        }
        $key = 'wpsc_dim_' . md5($path);
        if (!isset($this->dimensionCache[$key])) {
            $dims = isset($this->dimensionMisses[$key]) ? false : get_transient($key);
            if ($dims === false) {
                $real = realpath($path);
                $root = rtrim(realpath(ABSPATH) ?: ABSPATH, '/\\') . DIRECTORY_SEPARATOR;
                if ($real !== false && str_starts_with($real, $root)
                    && in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'], true)) {
                    $dims = @getimagesize($real);
                    if ($dims) {
                        set_transient($key, $dims, 30 * DAY_IN_SECONDS);
                    }
                }
            }
            $this->dimensionCache[$key] = is_array($dims) ? $dims : false;
        }
        $dims = $this->dimensionCache[$key];
        if (!is_array($dims) || !isset($dims[0], $dims[1])) {
            return $tag;
        }
        $width = stripos($attrs, 'width=') === false ? sprintf(' width="%d"', $dims[0]) : '';
        $height = stripos($attrs, 'height=') === false ? sprintf(' height="%d"', $dims[1]) : '';
        return substr_replace($tag, $width . $height, 4, 0);
    }

    private function isLocal(string $url): bool
    {
        return str_starts_with($url, $this->siteUrl) || (str_starts_with($url, '/') && !str_starts_with($url, '//'));
    }

    private function urlToPath(string $url): string
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        if (strpbrk($path, "\0\\") !== false || str_contains($path, '..')) {
            return '';
        }
        if ($this->contentPath !== '' && str_starts_with($path, $this->contentPath . '/')) {
            return rtrim(WP_CONTENT_DIR, '/\\') . DIRECTORY_SEPARATOR . ltrim(substr($path, strlen($this->contentPath)), '/');
        }
        return rtrim(ABSPATH, '/\\') . DIRECTORY_SEPARATOR . ltrim($path, '/');
    }

    private function primeDimensionCache(string $html): void
    {
        $external = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache() && function_exists('wp_cache_get_multiple');
        if (!$external && !function_exists('wp_prime_option_caches')) {
            return;
        }
        if (!preg_match_all('/<img\s+[^>]*?\bsrc=["\']([^"\']+)["\']/i', $html, $matches)) {
            return;
        }
        $keys = [];
        foreach (array_unique($matches[1]) as $url) {
            if ($this->isLocal($url)) {
                $key = 'wpsc_dim_' . md5($this->urlToPath(html_entity_decode($url, ENT_QUOTES | ENT_HTML5)));
                if (!isset($this->dimensionCache[$key])) {
                    $keys[$key] = true;
                }
            }
        }
        if ($keys === []) {
            return;
        }
        if ($external) {
            foreach (wp_cache_get_multiple(array_keys($keys), 'transient') as $key => $value) {
                if (is_array($value)) {
                    $this->dimensionCache[$key] = $value;
                } else {
                    $this->dimensionMisses[$key] = true;
                }
            }
            return;
        }
        // Prime both keys in one call so get_transient() can honor expiry.
        $options = [];
        foreach ($keys as $key => $_) {
            $options[] = '_transient_' . $key;
            $options[] = '_transient_timeout_' . $key;
        }
        wp_prime_option_caches($options);
    }

    private function createYouTubeFacade(
        string $id,
        string $params,
        string $attrs,
    ): string {
        // Extract width/height if present
        $width = "100%";
        $height = "56.25%"; // 16:9 ratio default

        if (preg_match('/width=["\']([^"\']+)["\']/', $attrs, $w)) {
            $width = $w[1];
        }
        if (preg_match('/height=["\']([^"\']+)["\']/', $attrs, $h)) {
            $height = $h[1];
        }

        // Ensure width has unit if number
        if (is_numeric($width)) {
            $width .= "px";
        }
        if (is_numeric($height)) {
            $height .= "px";
        }

        // High-res thumbnail
        $thumb = "https://i.ytimg.com/vi/{$id}/maxresdefault.jpg";

        // The Facade HTML
        return sprintf(
            '<div class="wpsc-youtube-wrapper" data-id="%s" data-params="%s" style="width:%s; height:%s; background-image:url(\'%s\');">' .
                '<button class="wpsc-yt-play" aria-label="Play Video"></button>' .
                "</div>",
            esc_attr($id),
            esc_attr($params),
            esc_attr($width),
            esc_attr($height),
            esc_url($thumb),
        );
    }

    private function getFacadeAssets(): string
    {
        return <<<'HTML'
        <style>
        .wpsc-youtube-wrapper {
            position: relative;
            background-size: cover;
            background-position: center;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
        }
        .wpsc-yt-play {
            width: 68px;
            height: 48px;
            background-color: #212121;
            z-index: 1;
            opacity: 0.8;
            border-radius: 10px;
            transition: all .2s cubic-bezier(0,0,.2,1);
            border: none;
            cursor: pointer;
            position: relative;
        }
        .wpsc-yt-play:before {
            content: "";
            border-style: solid;
            border-width: 11px 0 11px 19px;
            border-color: transparent transparent transparent #fff;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
        }
        .wpsc-youtube-wrapper:hover .wpsc-yt-play {
            background-color: #f00;
            opacity: 1;
        }
        </style>
        <script>
        document.querySelectorAll('.wpsc-youtube-wrapper').forEach(wrapper => {
            wrapper.addEventListener('click', function() {
                const id = this.dataset.id;
                const params = this.dataset.params || '';
                // Add autoplay
                const src = `https://www.youtube.com/embed/${id}${params}${params.includes('?') ? '&' : '?'}autoplay=1`;

                const iframe = document.createElement('iframe');
                iframe.src = src;
                iframe.width = "100%";
                iframe.height = "100%";
                iframe.frameBorder = "0";
                iframe.allow = "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture";
                iframe.allowFullscreen = true;

                this.innerHTML = '';
                this.style.backgroundImage = 'none';
                this.appendChild(iframe);
            });
        });
        </script>
        HTML;
    }
}
