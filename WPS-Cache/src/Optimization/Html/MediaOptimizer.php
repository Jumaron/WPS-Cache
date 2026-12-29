<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Optimization\Media\ImagePreload;
use WPSCache\Optimization\Media\ImageVariants;
use WPSCache\Optimization\Media\UploadPaths;

/** Native loading hints, responsive image metadata and lightweight embed facades. */
final class MediaOptimizer implements HtmlProcessor
{
    private const string SKIP = '~(?:<!--.*?-->|<(?:picture|script|style|template|textarea|noscript)\b[^>]*>.*?</(?:picture|script|style|template|textarea|noscript)\s*>)(*SKIP)(*F)|';
    private ?UploadPaths $uploads = null;
    private ?string $preferredImage = null;
    private string $lcpSet = '';
    private string $lcpSizes = '';
    private bool $canEnhance = false;
    private bool $facades = false;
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
        $this->regexPattern = $tags === [] ? null : self::SKIP . '<(' . implode('|', $tags) . ')\s+((?:[^>"\']++|"[^"]*"|\'[^\']*\')*)>(?:\s*</iframe\s*>)?~is';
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
        $this->lcpUrl = $this->preferredImage = null;
        $this->lcpSizes = $this->lcpSet = '';
        $this->facades = false;
        $this->canEnhance = stripos($html, '</body>') !== false;
        if (stripos($html, 'fetchpriority') !== false
            && preg_match('~<img\b(?=[^>]*\sfetchpriority\s*=\s*["\']?high\b)[^>]*\ssrc\s*=\s*["\']([^"\']+)~i', $html, $first)) {
            $this->preferredImage = html_entity_decode($first[1], ENT_QUOTES | ENT_HTML5);
        }
        $this->responsiveAttributes = [];
        $hasImages = $this->regexPattern !== null && stripos($html, '<img') !== false;
        if ($this->regexPattern !== null && ($hasImages || stripos($html, '<iframe') !== false)) {
            if ($hasImages) {
                if (!empty($this->settings['media_lazy_load']) || !empty($this->settings['media_lcp_preload'])) {
                    $this->loadImageHints();
                    if ($this->detectedLcpPath && str_contains($html, $this->detectedLcpPath)) {
                        $this->preferredImage = $this->detectedLcpPath;
                    }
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
        if ($this->canEnhance && !empty($this->settings['media_lazy_backgrounds']) && stripos($html, 'background') !== false) {
            $html = $this->lazyLoadBackgrounds($html);
        }
        if ($this->facades) {
            $html = str_ireplace('</body>', $this->getFacadeAssets() . '</body>', $html);
        }
        if (!empty($this->settings['media_lcp_preload']) && $this->lcpUrl !== null
            && !preg_match('~<link\b(?=[^>]*\brel=["\']preload["\'])(?=[^>]*\bas=["\']image["\'])~i', $html)) {
            $preload = ImagePreload::link($this->lcpUrl, $this->lcpSet, $this->lcpSizes);
            $html = str_ireplace('</head>', $preload . '</head>', $html);
        }
        return $html;
    }

    private function processImage(string $tag, string $attrs): string
    {
        if (!preg_match('~(?:^|\s)src\s*=\s*(["\'])(.*?)\1~is', $attrs, $source)) {
            return $tag;
        }
        $url = html_entity_decode($source[2], ENT_QUOTES | ENT_HTML5);
        if ($url === '' || !preg_match('~^(?:https?:)?/~i', $url)) {
            return $tag;
        }
        $above = ++$this->imageCount <= (int) ($this->settings['media_lazy_load_exclude_count'] ?? 3);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $detected = $path === $this->detectedLcpPath;
        $lazy = preg_match('~(?:^|\s)loading\s*=\s*["\']?lazy\b~i', $attrs);
        $high = preg_match('~(?:^|\s)fetchpriority\s*=\s*["\']?high\b~i', $attrs);
        $above = $above || $detected || $high || isset($this->detectedAboveFoldPaths[$path]);
        $priority = !$lazy && $above && $this->lcpUrl === null
            && ($detected || $high || $this->preferredImage === null || $url === $this->preferredImage)
            && !preg_match('~(?:^|\s)fetchpriority\s*=\s*["\']?low\b~i', $attrs);

        if (!empty($this->settings['media_add_dimensions'])
            && (stripos($attrs, 'width=') === false || stripos($attrs, 'height=') === false)) {
            $tag = $this->addDimensions($tag, $attrs, $url);
        }

        $attributes = '';
        if (!empty($this->settings['media_lazy_load']) && !$above
            && !preg_match('~(?:^|\s)(?:data-no-lazy\b|loading\s*=)~i', $attrs)) {
            $attributes .= ' loading="lazy"';
            if (stripos($attrs, 'decoding=') === false) {
                $attributes .= ' decoding="async"';
            }
            if (!empty($this->settings['media_lqip']) && stripos($attrs, 'style=') === false) {
                $placeholder = 'background:#f0f2f5;';
                if ($this->isLocal($url) && ($file = $this->urlToPath($url)) !== ''
                    && isset(ImageVariants::generatedFiles($file)['lqip'])) {
                    $preview = substr_replace($url, '.wps-lqip.jpg', strcspn($url, '?#'), 0);
                    $placeholder = 'background-image:url(&quot;' . esc_url($preview) . '&quot;);';
                }
                $attributes .= ' style="' . $placeholder . 'background-size:cover;background-position:center;"';
            }
        } elseif ($above && (!empty($this->settings['media_lazy_load']) || !empty($this->settings['media_lcp_preload']))) {
            if (!preg_match('~(?:^|\s)loading\s*=~i', $attrs)) {
                $attributes .= ' loading="eager"';
            }
            if ($priority && !preg_match('~(?:^|\s)fetchpriority\s*=~i', $attrs)) {
                $attributes .= ' fetchpriority="high"';
            }
        }

        if (!empty($this->settings['media_responsive_images']) && $this->isLocal($url)
            && !preg_match('~(?:^|\s)srcset\s*=~i', $attrs) && function_exists('attachment_url_to_postid')) {
            $attributes .= $this->responsiveAttributes[$url] ??= $this->responsiveImageAttributes($url, $attrs);
        }
        if ($priority) {
            $this->lcpUrl = $url;
            if (preg_match('~(?:^|\s)srcset\s*=\s*(["\'])(.*?)\1~is', $attrs . $attributes, $set)) {
                $this->lcpSet = html_entity_decode($set[2], ENT_QUOTES | ENT_HTML5);
                $this->lcpSizes = preg_match('~(?:^|\s)sizes\s*=\s*(["\'])(.*?)\1~is', $attrs . $attributes, $size)
                    ? html_entity_decode($size[2], ENT_QUOTES | ENT_HTML5) : '100vw';
            }
        }
        return $attributes === '' ? $tag : substr_replace($tag, $attributes, 4, 0);
    }

    private function responsiveImageAttributes(string $source, string $attrs): string
    {
        $this->uploads ??= new UploadPaths();
        if ($this->uploads->relative($source) === '') {
            return '';
        }
        $id = preg_match('~\bwp-image-(\d+)\b~', $attrs, $match)
            ? (int) $match[1]
            : attachment_url_to_postid(substr($source, 0, strcspn($source, '?#')));
        if ($id <= 0) {
            return '';
        }
        $srcset = wp_get_attachment_image_srcset($id, 'full');
        if (!is_string($srcset) || $srcset === '') {
            return '';
        }
        $sizes = stripos($attrs, 'sizes=') === false ? wp_get_attachment_image_sizes($id, 'full') : '';
        $attributes = ' srcset="' . esc_attr($srcset) . '"';
        return is_string($sizes) && $sizes !== '' ? $attributes . ' sizes="' . esc_attr($sizes) . '"' : $attributes;
    }

    private function processIframe(string $tag, string $attrs): string
    {
        if ($this->canEnhance && preg_match('~(?:^|\s)src\s*=\s*(["\'])(https?://[^"\']+|//[^"\']+)\1~i', $attrs, $source)
            && !preg_match('~(?:^|\s)(?:srcdoc|sandbox)\b~i', $attrs)) {
            $url = html_entity_decode($source[2], ENT_QUOTES | ENT_HTML5);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $path = (string) parse_url($url, PHP_URL_PATH);
            $youtube = !empty($this->settings['media_youtube_facade'])
                && in_array($host, ['www.youtube.com','youtube.com','www.youtube-nocookie.com','youtube-nocookie.com','youtu.be'], true)
                && preg_match('~^/(?:embed/)?([\w-]+)/?$~D', $path, $video);
            $vimeo = !empty($this->settings['media_vimeo_facade']) && $host === 'player.vimeo.com';
            $maps = !empty($this->settings['media_maps_facade'])
                && (in_array($host, ['google.com', 'www.google.com'], true) && str_starts_with($path, '/maps')
                    || $host === 'maps.google.com');
            if ($youtube || $vimeo || $maps) {
                $this->facades = true;
                $label = $maps ? 'Load map' : 'Play video';
                $class = $youtube ? 'wpsc-embed-facade wpsc-youtube-wrapper' : 'wpsc-embed-facade';
                $thumbnail = $youtube ? '<img loading="lazy" alt="" src="https://i.ytimg.com/vi/' . $video[1] . '/hqdefault.jpg">' : '';
                // Keep the original frame and all its permissions inert until activation.
                return '<a class="' . $class . '" href="' . esc_url($url) . '">' . $thumbnail . '<span>' . $label
                    . '</span></a><template>' . $tag . '</template>';
            }
        }
        if (!empty($this->settings['media_lazy_load_iframes']) && !preg_match('~(?:^|\s)loading\s*=~i', $attrs)) {
            return substr_replace($tag, ' loading="lazy"', 7, 0);
        }
        return $tag;
    }

    private function lazyLoadVideos(string $html): string
    {
        // Keep real source URLs usable without script execution. Do not change
        // autoplay or the author's explicit preload choice.
        return preg_replace_callback(self::SKIP . '<video\b([^>]*)>~is', static function (array $match): string {
            if (preg_match('~\s(?:autoplay|data-no-lazy|preload|loading)\b~i', $match[1])) {
                return $match[0];
            }
            return '<video preload="none" loading="lazy"' . $match[1] . '>';
        }, $html) ?? $html;
    }

    private function lazyLoadBackgrounds(string $html): string
    {
        // Keep the original URL in CSS. Changing just the image token preserves
        // position, size, repeat and color even in a shorthand declaration.
        $pattern = self::SKIP . '(<[a-z][\w:-]*\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*?>)~is';
        $changed = false;
        $result = preg_replace_callback($pattern, static function (array $tag) use (&$changed): string {
            if (stripos($tag[0], 'background') === false || stripos($tag[0], 'data-wpsc-bg') !== false) {
                return $tag[0];
            }
            return preg_replace_callback('~(?:"[^"]*"|\'[^\']*\')(*SKIP)(*F)|(\sstyle\s*=\s*)(["\'])(.*?)\2~is', static function (array $attr) use (&$changed): string {
                $style = preg_replace(
                    '~((?:^|;)\s*background(?:-image)?\s*:\s*)(url\(\s*(?:["\'][^"\'()]+["\']|[^()\s"\']+)\s*\))~i',
                    '$1var(--wpsc-bg-image,$2)', $attr[3], 1, $count
                );
                if (!$count || $style === null) {
                    return $attr[0];
                }
                $changed = true;
                return $attr[1] . $attr[2] . $style . ';--wpsc-bg-image:none' . $attr[2] . ' data-wpsc-bg';
            }, $tag[0], 1) ?? $tag[0];
        }, $html);
        if (!$changed || $result === null) {
            return $html;
        }
        $loader = <<<'HTML'
        <noscript><style>[data-wpsc-bg]{--wpsc-bg-image:initial!important}</style></noscript>
        <script id="wpsc-bg-lazy">(()=>{
            const load=el=>{el.style.setProperty("--wpsc-bg-image","initial");el.removeAttribute("data-wpsc-bg")};
            const items=document.querySelectorAll("[data-wpsc-bg]");
            if(!("IntersectionObserver" in window)){items.forEach(load);return}
            const observer=new IntersectionObserver(entries=>{
                for(const entry of entries)if(entry.isIntersecting){observer.unobserve(entry.target);load(entry.target)}
            },{rootMargin:"300px"});
            items.forEach(el=>observer.observe(el));
        })();</script>
        HTML;
        return str_ireplace('</body>', $loader . '</body>', $result);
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

    private function getFacadeAssets(): string
    {
        return <<<'HTML'
        <style>.wpsc-embed-facade{display:grid;place-items:center;position:relative;background:#151922;aspect-ratio:16/9;width:100%;isolation:isolate}.wpsc-embed-facade img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:-1}.wpsc-embed-facade span{padding:.75rem 1.25rem;background:#fff;color:#111;border-radius:2rem}</style>
        <script id="wpsc-facades">
        document.addEventListener("click",event=>{
            const button=event.target.closest(".wpsc-embed-facade");
            if(!button||event.ctrlKey||event.metaKey||event.shiftKey)return;
            const template=button.nextElementSibling;
            const frame=template?.content?.querySelector("iframe");
            if(!frame)return;
            event.preventDefault();
            if(button.classList.contains("wpsc-youtube-wrapper")){
                const url=new URL(frame.getAttribute("src"),location.href);
                if(url.hostname==="youtu.be"){url.hostname="www.youtube.com";url.pathname="/embed"+url.pathname}
                url.searchParams.set("autoplay","1");
                frame.src=url.href;
            }
            frame.loading="eager";
            button.replaceWith(frame);
            template.remove();
            frame.focus();
        });
        </script>
        HTML;
    }
}
