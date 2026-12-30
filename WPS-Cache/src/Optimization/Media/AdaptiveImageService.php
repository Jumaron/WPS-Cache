<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

use Imagick;
use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;

/** Signed, cached, same-origin image resizing used by responsive browser delivery. */
final class AdaptiveImageService implements HtmlProcessor, Module
{
    /** @var array<string, mixed> */
    private readonly array $settings;
    private readonly string $root;
    private readonly string $baseUrl;
    private ?UploadPaths $uploads = null;
    /** @var array<string, bool> */
    private array $supportedFormats = [];

    /** @param Settings|array<string, mixed> $settings */
    public function __construct(Settings|array $settings, ?string $root = null, ?string $baseUrl = null)
    {
        $this->settings = $settings instanceof Settings ? $settings->all() : $settings;
        $this->root = rtrim($root ?? WPSC_CACHE_DIR . 'adaptive-images', '/\\') . DIRECTORY_SEPARATOR;
        $originUrl = content_url('cache/wps-cache/adaptive-images');
        $cdn = !empty($this->settings['cdn_enable']) ? (string) (($this->settings['cdn_media_url'] ?? '') ?: ($this->settings['cdn_url'] ?? '')) : '';
        $cdnUrl = $cdn !== '' ? rtrim($cdn, '/') . (string) parse_url($originUrl, PHP_URL_PATH) : $originUrl;
        $this->baseUrl = rtrim($baseUrl ?? $cdnUrl, '/');
    }

    public function id(): string
    {
        return 'adaptive-images';
    }

    public function boot(): void
    {
        if (empty($this->settings['image_adaptive_delivery'])) {
            return;
        }
        add_action('wp_ajax_nopriv_wpsc_adaptive_image', [$this, 'serve']);
        add_action('wp_ajax_wpsc_adaptive_image', [$this, 'serve']);
    }

    public function process(string $html): string
    {
        if (empty($this->settings['image_adaptive_delivery']) || stripos($html, '<img') === false
            || (!extension_loaded('gd') && !extension_loaded('imagick'))) {
            return $html;
        }
        $images = [];
        $html = preg_replace_callback('~(?:<!--.*?-->|<(?:picture|script|style|template|textarea|noscript)\b[^>]*>.*?</(?:picture|script|style|template|textarea|noscript)\s*>)(*SKIP)(*F)|<img\b([^>]*\ssrc=["\']([^"\']+)["\'][^>]*)>~is', function (array $match) use (&$images): string {
            $source = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
            if (!array_key_exists($source, $images)) {
                $images[$source] = $this->candidates($source);
            }
            if ($images[$source] === null) {
                return $match[0];
            }
            [$fallback, $srcset, $sizes] = $images[$source];
            if (preg_match('~\ssizes=["\']([^"\']+)["\']~i', $match[1], $authorSizes)) {
                $sizes = html_entity_decode($authorSizes[1], ENT_QUOTES | ENT_HTML5);
            }
            $attributes = preg_replace('~\ssrc=["\'][^"\']+["\']~i', ' src="' . esc_url($fallback) . '"', $match[1], 1) ?? $match[1];
            $attributes = preg_replace('~\s+(?:srcset|sizes)=["\'][^"\']*["\']~i', '', $attributes) ?? $attributes;
            $attributes = rtrim($attributes, "/ \n\t\r");
            return '<img' . $attributes . ' srcset="' . esc_attr($srcset) . '" sizes="' . esc_attr($sizes) . '" data-wpsc-adaptive="1">';
        }, $html) ?? $html;

        if (!str_contains($html, '<link rel="preload" as="image"')) {
            return $html;
        }
        return preg_replace_callback(
            '~<link rel="preload" as="image" href="([^"]+)"(?: imagesrcset="[^"]*" imagesizes="([^"]*)")? fetchpriority="high">~',
            static function (array $match) use ($images): string {
                $source = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
                if (!isset($images[$source])) {
                    return $match[0];
                }
                [$url, $set, $sizes] = $images[$source];
                return ImagePreload::link($url, $set, isset($match[2]) ? html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5) : $sizes);
            },
            $html,
        ) ?? $html;
    }

    /** @return array{string, string, string}|null */
    private function candidates(string $source): ?array
    {
        $this->uploads ??= new UploadPaths();
        $path = $this->uploads->path($source);
        if ($path === null || !$this->canTransform($path) || !is_file($path)) {
            return null;
        }
        $dimensions = @getimagesize($path);
        $originalWidth = is_array($dimensions) ? $dimensions[0] : 0;
        if ($originalWidth < 2 || $this->animated($path)) {
            return null;
        }
        $maximum = max(1, min($originalWidth, (int) ($this->settings['image_adaptive_max_width'] ?? 2560)));
        $srcset = [];
        $relative = $this->uploads->relative($source);
        $version = $this->version($path);
        foreach ([320, 480, 640, 768, 1024, 1280, 1600, 1920] as $width) {
            if ($width >= $maximum) {
                break;
            }
            $srcset[] = $this->signedUrl($relative, $width, $version) . ' ' . $width . 'w';
        }
        $fallback = $this->signedUrl($relative, $maximum, $version);
        $srcset[] = $fallback . ' ' . $maximum . 'w';
        return [$fallback, implode(', ', $srcset), '(max-width: ' . $maximum . 'px) 100vw, ' . $maximum . 'px'];
    }

    public function transformUrl(string $source, int $width): string
    {
        $this->uploads ??= new UploadPaths();
        $path = $this->uploads->path($source);
        return $this->signedUrl($this->uploads->relative($source), $width, $path === null ? '' : $this->version($path));
    }

    private function version(string $path): string
    {
        $stat = @stat($path);
        return $stat === false ? '' : dechex($stat['mtime']) . '-' . dechex($stat['size']);
    }

    private function signedUrl(string $relative, int $width, string $version): string
    {
        $width = max(1, min(12000, $width));
        $quality = max(1, min(100, (int) ($this->settings['image_adaptive_quality'] ?? 82)));
        $payload = $relative . '|' . $width . '|' . $quality . ($version !== '' ? '|' . $version : '');
        return add_query_arg([
            'action' => 'wpsc_adaptive_image',
            'image' => $this->base64UrlEncode($relative),
            'width' => $width,
            'quality' => $quality,
            'v' => $version,
            'signature' => hash_hmac('sha256', $payload, $this->signingKey()),
        ], admin_url('admin-ajax.php'));
    }

    public function serve(): never
    {
        $relative = $this->base64UrlDecode(isset($_GET['image']) && is_string($_GET['image']) ? $_GET['image'] : '');
        $width = max(1, min(12000, absint($_GET['width'] ?? 0)));
        $quality = max(1, min(100, absint($_GET['quality'] ?? 0)));
        $signature = isset($_GET['signature']) && is_string($_GET['signature']) ? $_GET['signature'] : '';
        $version = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : '';
        $payload = $relative . '|' . $width . '|' . $quality . ($version !== '' ? '|' . $version : '');
        if ($relative === '' || !hash_equals(hash_hmac('sha256', $payload, $this->signingKey()), $signature)) {
            status_header(403);
            exit;
        }
        $uploads = wp_get_upload_dir();
        $base = realpath((string) ($uploads['basedir'] ?? ''));
        if ($base === false) {
            status_header(404);
            exit;
        }
        $source = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($source === false || !str_starts_with($source, rtrim($base, '/\\') . DIRECTORY_SEPARATOR)
            || !is_file($source) || $this->animated($source)) {
            status_header(404);
            exit;
        }
        $format = $this->preferredFormat((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), strtolower(pathinfo($source, PATHINFO_EXTENSION)));
        $target = $format !== null ? $this->generate($source, $width, $quality, $format) : null;
        if ($target === null) {
            status_header($format === null ? 406 : 415);
            exit;
        }
        // Only a versioned redirect to a matching source can be reused long-term.
        header('Cache-Control: public, max-age=' . ($version !== '' && $version === $this->version($source) ? 86400 : 0));
        header('Vary: Accept', false);
        header('Location: ' . $this->baseUrl . '/' . rawurlencode(basename($target)), true, 302);
        exit;
    }

    public function generate(string $source, int $width, int $quality, string $format): ?string
    {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'], true)) {
            return null;
        }
        if (!is_file($source)) {
            return null;
        }
        $format = in_array($format, ['avif', 'webp', 'jpg', 'png'], true) ? $format : ($extension === 'png' ? 'png' : 'jpg');
        $quality = max(1, min(100, $quality));
        $width = max(1, min(12000, $width));
        $key = hash('sha256', $source . '|' . $this->version($source) . '|' . $width . '|' . $quality . '|' . $format);
        $target = $this->root . $key . '.' . $format;
        if (is_file($target) && filesize($target) > 0) {
            return $target;
        }
        $dimensions = @getimagesize($source);
        $sourceWidth = is_array($dimensions) ? $dimensions[0] : 0;
        if ($sourceWidth < 1 || $dimensions[1] < 1 || $sourceWidth * $dimensions[1] > 64_000_000
            || !CacheDirectory::ensure($this->root)) {
            return null;
        }
        $width = max(1, min($width, $sourceWidth));
        // Serialize only identical work. Recheck after the first encoder finishes.
        $lock = @fopen($target . '.lock', 'c');
        if (!$lock) {
            return null;
        }
        // Keep the final cache path invisible until the encoder has finished.
        $temporary = $this->root . $key . '-' . bin2hex(random_bytes(6)) . '.' . $format;
        try {
            if (!flock($lock, LOCK_EX)) {
                return null;
            }
            clearstatcache(true, $target);
            if (is_file($target) && filesize($target) > 0) {
                return $target;
            }
            $success = $this->generateImagick($source, $temporary, $width, $quality, $format)
                || $this->generateGd($source, $temporary, $width, $quality, $format);
            if (!$success || !is_file($temporary) || filesize($temporary) === 0) {
                return null;
            }
            if (@rename($temporary, $target)) {
                return $target;
            }
            return is_file($target) && filesize($target) > 0 ? $target : null;
        } finally {
            @unlink($target . '.lock');
            fclose($lock);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function generateImagick(string $source, string $target, int $width, int $quality, string $format): bool
    {
        if (!extension_loaded('imagick') || !class_exists(Imagick::class)) {
            return false;
        }
        try {
            $image = new Imagick($source);
            $image->setIteratorIndex(0);
            // Zero height preserves the ratio. Imagick's fill mode needs two nonzero dimensions.
            $image->thumbnailImage($width, 0);
            $image->setImageFormat($format === 'jpg' ? 'jpeg' : $format);
            $image->setImageCompressionQuality($quality);
            $success = $image->writeImage($target);
            $image->clear();
            return $success;
        } catch (Throwable) {
            return false;
        }
    }

    private function generateGd(string $source, string $target, int $width, int $quality, string $format): bool
    {
        if (!extension_loaded('gd')) {
            return false;
        }
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $create = match ($extension) {
            'jpg', 'jpeg' => 'imagecreatefromjpeg',
            'png' => 'imagecreatefrompng',
            'webp' => 'imagecreatefromwebp',
            'avif' => 'imagecreatefromavif',
            'gif' => 'imagecreatefromgif',
            default => null,
        };
        if ($create === null || !function_exists($create)) {
            return false;
        }
        $size = @getimagesize($source);
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if (!$size || ($limit > 0 && memory_get_usage(true) + 10 * $size[0] * $size[1] + 8_388_608 > $limit)) {
            return false;
        }
        $image = @$create($source);
        if ($image === false) {
            return false;
        }
        $height = max(1, (int) round(imagesy($image) * ($width / max(1, imagesx($image)))));
        $targetImage = imagecreatetruecolor($width, $height);
        imagealphablending($targetImage, false);
        imagesavealpha($targetImage, true);
        $background = in_array($format, ['png', 'webp', 'avif'], true)
            ? imagecolorallocatealpha($targetImage, 0, 0, 0, 127)
            : imagecolorallocate($targetImage, 255, 255, 255);
        imagefilledrectangle($targetImage, 0, 0, $width - 1, $height - 1, $background);
        imagecopyresampled($targetImage, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        $success = match ($format) {
            'webp' => function_exists('imagewebp') && imagewebp($targetImage, $target, $quality),
            'avif' => function_exists('imageavif') && imageavif($targetImage, $target, $quality),
            'png' => imagepng($targetImage, $target, max(0, min(9, (int) round((100 - $quality) / 11.1)))),
            default => imagejpeg($targetImage, $target, $quality),
        };
        return $success;
    }

    private function preferredFormat(string $accept, string $sourceExtension): ?string
    {
        $types = [];
        foreach (explode(',', strtolower($accept)) as $part) {
            $parts = explode(';', $part);
            $type = trim(array_shift($parts));
            $quality = 1.0;
            foreach ($parts as $parameter) {
                if (preg_match('/^\s*q\s*=\s*(.+)$/D', $parameter, $match)) {
                    $quality = is_numeric($match[1]) ? (float) $match[1] : 0.0;
                }
            }
            $types[$type] = $quality;
        }
        $fallback = $sourceExtension === 'png' ? 'png' : 'jpeg';
        $weights = [
            'avif' => $types['image/avif'] ?? 0,
            'webp' => $types['image/webp'] ?? 0,
            $fallback => $types['image/' . $fallback] ?? $types['image/*'] ?? $types['*/*'] ?? (trim($accept) === '' ? 1 : 0),
        ];
        arsort($weights, SORT_NUMERIC);
        foreach ($weights as $format => $weight) {
            if ($weight > 0 && $weight <= 1 && (function_exists('image' . $format) || $this->imagickFormat(strtoupper($format)))) {
                return $format === 'jpeg' ? 'jpg' : $format;
            }
        }
        return null;
    }

    private function imagickFormat(string $format): bool
    {
        return $this->supportedFormats[$format] ??= extension_loaded('imagick') && class_exists(Imagick::class)
            && in_array($format, array_map('strtoupper', Imagick::queryFormats($format)), true);
    }

    private function canTransform(string $source): bool
    {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'], true)) {
            return false;
        }
        $imagickFormat = match ($extension) {
            'jpg', 'jpeg' => 'JPEG',
            default => strtoupper($extension),
        };
        if ($this->imagickFormat($imagickFormat)) {
            return true;
        }
        if (!extension_loaded('gd') || !function_exists('imagejpeg')) {
            return false;
        }
        $decoder = match ($extension) {
            'jpg', 'jpeg' => 'imagecreatefromjpeg',
            'png' => 'imagecreatefrompng',
            'webp' => 'imagecreatefromwebp',
            'avif' => 'imagecreatefromavif',
            default => 'imagecreatefromgif',
        };
        return function_exists($decoder) && ($extension !== 'png' || function_exists('imagepng'));
    }

    private function animated(string $file): bool
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($extension === 'gif') {
            $content = @file_get_contents($file, false, null, 0, 1048576);
            return is_string($content) && preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $content) > 1;
        }
        return false;
    }

    private function signingKey(): string
    {
        return wp_salt('auth') . '|wps-cache-adaptive-image';
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return '';
        }
        $encoded = strtr($value, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);
        return is_string($decoded) && !str_contains($decoded, '..') ? $decoded : '';
    }
}
