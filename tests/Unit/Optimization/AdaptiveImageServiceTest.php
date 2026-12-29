<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Html\FrontendOptimizer;
use WPSCache\Optimization\Media\AdaptiveImageService;
use WPSCache\Tests\Framework\TestCase;

final class AdaptiveImageServiceTest extends TestCase
{
    public function testBuildsDeterministicSignedSameOriginTransformUrls(): void
    {
        $service = new AdaptiveImageService([
            'image_adaptive_delivery' => true,
            'image_adaptive_quality' => 78,
            'cdn_enable' => false,
        ]);
        $first = $service->transformUrl('https://example.test/wp-content/uploads/2026/hero.jpg', 640);
        $second = $service->transformUrl('https://example.test/wp-content/uploads/2026/hero.jpg', 640);

        $this->assertSame($first, $second);
        $this->assertContains('action=wpsc_adaptive_image', $first);
        $this->assertContains('width=640', $first);
        $this->assertContains('quality=78', $first);
        $this->assertContains('signature=', $first);
    }

    public function testSignsTheUploadPathWithoutTheCacheBusterAndBoundsQuality(): void
    {
        $service = new AdaptiveImageService(['image_adaptive_quality' => 130]);
        $source = 'https://example.test/wp-content/uploads/hero%20photo.jpg';
        $url = $service->transformUrl($source, 900);
        $this->assertSame($url, $service->transformUrl($source . '?v=12', 900));
        $this->assertContains('quality=100', $url);
        $this->assertFalse($service->transformUrl($source, 800) === $url);
    }

    public function testAdaptiveDeliveryAndPreloadTakePriorityOverStaticVariants(): void
    {
        $uploads = wp_get_upload_dir();
        $path = $uploads['basedir'] . '/adaptive.png';
        $variant = $path . '.webp';
        $url = $uploads['baseurl'] . '/adaptive.png';
        // A 2x1 PNG header is enough for the processor's dimensions probe.
        file_put_contents($path, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 2, 1) . "\x08\x02\0\0\0");
        file_put_contents($variant, 'webp');
        $stat = static fn(string $file): array => ['mtime' => filemtime($file), 'size' => filesize($file)];
        file_put_contents($path . '.wps-image.json', json_encode([
            'wpsc' => 1, 'source' => $stat($path), 'variants' => ['webp' => $stat($variant)],
        ]));
        try {
            $optimizer = FrontendOptimizer::fromSettings(new Settings([
                'image_adaptive_delivery' => true,
                'image_generate_webp' => true,
                'media_lcp_preload' => true,
            ]));
            $html = $optimizer->process('<html><head></head><body><img src="' . $url . '"></body></html>');
            if (!extension_loaded('gd') && !extension_loaded('imagick')) {
                $this->assertContains('<picture>', $html);
                return;
            }
            $this->assertFalse(str_contains($html, '<picture>'));
            $this->assertContains('data-wpsc-adaptive="1"', $html);
            $this->assertContains('imagesrcset=', $html);
            $this->assertFalse(str_contains($html, 'href="' . $url . '"'));
        } finally {
            unlink($path);
            unlink($variant);
            unlink($path . '.wps-image.json');
        }
    }
}
