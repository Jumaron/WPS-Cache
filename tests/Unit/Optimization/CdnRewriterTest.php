<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Html\CdnRewriter;
use WPSCache\Tests\Framework\TestCase;

final class CdnRewriterTest extends TestCase
{
    public function testRewritesOnlyMatchingStaticAssets(): void
    {
        $rewriter = new CdnRewriter(new Settings([
            'cdn_enable' => true,
            'cdn_url' => 'https://cdn.example.test/',
        ]), 'https://www.example.test');

        $html = '<link href="https://www.example.test/wp-content/app.css?ver=1">'
            . '<img src="/wp-content/image.webp">'
            . '<img srcset="/wp-content/small.jpg 320w, https://www.example.test/wp-content/large.jpg?ver=2 1280w">'
            . '<a href="https://www.example.test/page/">Page</a>';

        $this->assertSame(
            '<link href="https://cdn.example.test/wp-content/app.css?ver=1">'
                . '<img src="https://cdn.example.test/wp-content/image.webp">'
                . '<img srcset="https://cdn.example.test/wp-content/small.jpg 320w, https://cdn.example.test/wp-content/large.jpg?ver=2 1280w">'
                . '<a href="https://www.example.test/page/">Page</a>',
            $rewriter->process($html),
        );
    }

    public function testLeavesMarkupAloneWhenDisabled(): void
    {
        $html = '<script src="https://www.example.test/wp-includes/app.js"></script>';
        $rewriter = new CdnRewriter(new Settings(), 'https://www.example.test');

        $this->assertSame($html, $rewriter->process($html));
    }

    public function testLeavesRemoteAndPreviewUrlsIntactInsideSrcset(): void
    {
        $rewriter = new CdnRewriter(new Settings([
            'cdn_enable' => true,
            'cdn_url' => 'https://cdn.example.test',
        ]));
        $html = '<img src="//other.test/a.jpg" srcset="https://other.test/b.jpg 2x, /c.jpg?preview=true 1x, /d.png 3x">';
        $expected = str_replace('/d.png', 'https://cdn.example.test/d.png', $html);
        $this->assertSame($expected, $rewriter->process($html));
        $this->assertSame($expected, $rewriter->process($expected));
    }

    public function testExplicitPortsAndResponsivePreloadMatchTheImagePath(): void
    {
        $rewriter = new CdnRewriter(new Settings([
            'cdn_enable' => true, 'cdn_url' => 'https://cdn.test', 'cdn_media_url' => 'https://media.test/images',
            'cdn_css_url' => '//styles.test', 'cdn_js_url' => 'https://scripts.test',
        ]), 'http://127.0.0.1:18173');
        $source = 'http://127.0.0.1:18173/wp-content/uploads/';
        $out = 'https://media.test/images/wp-content/uploads/';
        $set = $source . 'a.jpg 320w, /wp-content/uploads/b.jpg 1280w';
        $html = '<link rel="preload" as="image" href="' . $source . 'a.jpg" imagesrcset="' . $set . '" imagesizes="100vw">'
            . '<img src="' . $source . 'a.jpg" srcset="' . $set . '">'
            . '<img src="//127.0.0.1:18173/photo.jpg"><img src="http://127.0.0.1:8080/photo.jpg">'
            . '<link href="/assets/theme.css"><script type="wpsc-delayed" data-wpsc-src="/bundle.js"></script>';
        $result = $rewriter->process($html);
        $this->assertSame(2, substr_count($result, $out . 'a.jpg 320w, ' . $out . 'b.jpg 1280w'));
        $this->assertContains('href="' . $out . 'a.jpg"', $result);
        $this->assertContains('src="https://media.test/images/photo.jpg"', $result);
        $this->assertContains('src="http://127.0.0.1:8080/photo.jpg"', $result);
        $this->assertContains('href="//styles.test/assets/theme.css"', $result);
        $this->assertContains('data-wpsc-src="https://scripts.test/bundle.js"', $result);
        $this->assertSame($result, $rewriter->process($result));
    }

    public function testLeavesScriptTextCommentsIntegrityAndStyleCaptureUntouched(): void
    {
        $rewriter = new CdnRewriter(new Settings(['cdn_enable' => true, 'cdn_url' => 'https://cdn.test']));
        $protected = '<script id="wpsc-rendered-css-audit">const html = \'<img src="/fake.jpg">\';</script>'
            . '<!-- <img src="/comment.jpg"> --><template><img src="/template.jpg"></template>'
            . '<script integrity="hash" src="/sri.js"></script><link rel="stylesheet" href="/local.css">'
            . '<img src="/media.jpg?token=private"><img src="/wp-admin/icon.png">';
        $this->assertSame($protected, $rewriter->process($protected));
        $html = '<source srcset="data:image/png;base64,abc 1x, /image.png 2x">';
        $this->assertSame(str_replace('/image.png', 'https://cdn.test/image.png', $html), $rewriter->process($html));
    }
}
