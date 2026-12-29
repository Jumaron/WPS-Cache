<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

/** Keep the plugin's LCP preload aligned with the image selected by the browser. */
final class ImagePreload
{
    public static function link(string $url, string $srcset = '', string $sizes = ''): string
    {
        $responsive = $srcset !== ''
            ? ' imagesrcset="' . esc_attr($srcset) . '" imagesizes="' . esc_attr($sizes) . '"'
            : '';
        return '<link rel="preload" as="image" href="' . esc_url($url) . '"' . $responsive . ' fetchpriority="high">';
    }
}
