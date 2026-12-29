<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\NextGenImageDelivery;
use WPSCache\Tests\Framework\TestCase;

final class NextGenImageDeliveryTest extends TestCase
{
    public function testRewritesInlineBackgroundToBrowserNativeImageSet(): void
    {
        $uploads = wp_get_upload_dir();
        $source = $uploads['basedir'] . '/background.jpg';
        $webp = $source . '.webp';
        file_put_contents($source, 'jpg');
        file_put_contents($webp, 'webp');
        $this->markVariant($source);
        $optimizer = new NextGenImageDelivery([
            'image_generate_webp' => true,
            'image_generate_avif' => false,
        ]);

        $result = $optimizer->process('<div style="background:url(https://example.test/wp-content/uploads/background.jpg) center/cover no-repeat"></div>');

        $this->assertContains('background:image-set(', $result);
        $this->assertContains('background.jpg.webp', $result);
        $this->assertContains('image/webp', $result);
        $this->assertContains('center/cover no-repeat', $result);

        $cdnOptimizer = new NextGenImageDelivery([
            'image_generate_webp' => true,
            'image_generate_avif' => false,
            'cdn_enable' => true,
            'cdn_url' => 'https://cdn.example.test',
            'cdn_media_url' => 'https://media.example.test',
        ]);
        $cdnResult = $cdnOptimizer->process('<div style="background-image:url(https://example.test/wp-content/uploads/background.jpg)"></div>');
        $this->assertContains('https://media.example.test/wp-content/uploads/background.jpg.webp', $cdnResult);
        $this->assertContains('https://media.example.test/wp-content/uploads/background.jpg', $cdnResult);
        @unlink($source);
        @unlink($webp);
        @unlink($source . '.wps-image.json');
    }

    public function testKeepsPictureFallbacksAndVersionedUrls(): void
    {
        $uploads = wp_get_upload_dir();
        $name = 'test-' . bin2hex(random_bytes(4));
        $source = $uploads['basedir'] . '/' . $name . '.png';
        $variant = $source . '.webp';
        file_put_contents($source, 'source');
        file_put_contents($variant, 'variant');
        try {
            $optimizer = new NextGenImageDelivery(['image_generate_webp' => true]);
            $img = '<img src="' . $uploads['baseurl'] . '/' . $name . '.png?v=1.2">';
            $picture = '<picture class="custom"><source srcset="/custom.jpg">' . $img . '</picture>';
            $this->assertSame($picture, $optimizer->process($picture));
            $this->assertSame($img, $optimizer->process($img));
            $this->markVariant($source);
            $result = $optimizer->process($img);
            $this->assertContains($name . '.png.webp?v=1.2', $result);
            $this->assertSame($result, $optimizer->process($result));
        } finally {
            unlink($variant);
            unlink($source);
            @unlink($source . '.wps-image.json');
        }
    }

    public function testResponsiveSourceRequiresEveryCandidateAndMatchesPreload(): void
    {
        $uploads = wp_get_upload_dir();
        $url = $uploads['baseurl'] . '/hero.jpg';
        $small = $uploads['baseurl'] . '/small.jpg';
        $optimizer = new NextGenImageDelivery(['image_generate_webp' => true]);
        $html = '<link rel="preload" as="image" href="' . $url . '" fetchpriority="high">'
            . '<img src="' . $url . '" srcset="' . $small . ' 320w, ' . $url . ' 800w" sizes="75vw">';
        foreach (['hero.jpg', 'small.jpg'] as $name) {
            $source = $uploads['basedir'] . '/' . $name;
            file_put_contents($source, 'source');
            file_put_contents($source . '.webp', 'variant');
            $this->markVariant($source);
            if ($name === 'hero.jpg') {
                $this->assertSame($html, $optimizer->process($html));
            }
        }
        $result = $optimizer->process($html);
        $this->assertSame(2, substr_count($result, $small . '.webp 320w, ' . $url . '.webp 800w'));
        $this->assertContains('imagesizes="75vw"', $result);
        $this->assertContains('type="image/webp" href="' . $url . '.webp"', $result);
    }

    private function markVariant(string $source): void
    {
        $stat = static fn(string $file): array => ['mtime' => filemtime($file), 'size' => filesize($file)];
        file_put_contents($source . '.wps-image.json', json_encode([
            'wpsc' => 1, 'source' => $stat($source), 'variants' => ['webp' => $stat($source . '.webp')],
        ]));
    }
}
