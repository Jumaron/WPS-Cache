<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\ExternalAssetLocalizer;
use WPSCache\Optimization\Html\FontOptimizer;
use WPSCache\Optimization\Html\ResourceHintOptimizer;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class ResourceDeliveryTest extends TestCase
{
    public function testPreloadsFollowCdnOriginsAndRespectExistingHints(): void
    {
        $optimizer = new ResourceHintOptimizer([
            'cdn_enable' => true, 'cdn_url' => 'https://cdn.test',
            'cdn_css_url' => 'https://css.test', 'cdn_media_url' => 'https://media.test',
            'font_preload_urls' => ['https://fonts.test/download?id=12'],
            'resource_preload_urls' => ['https://example.test/a.css', '/a.png', '/a.png', 'https://other.test/data.json'],
            'dns_prefetch_urls' => ['https://connect.test/items', 'https://dns.test/deep', 'https://example.test'],
            'preconnect_urls' => ['https://connect.test:443/assets', 'https://connect.test/', 'javascript:example'],
        ]);
        $html = '<head><meta charset="UTF-8"><link rel="preload" href="https://media.test/a.png" as="image"></head>';
        $result = $optimizer->process($html);
        $this->assertSame(1, substr_count($result, 'https://media.test/a.png'));
        $this->assertSame(1, substr_count($result, 'connect.test'));
        $this->assertContains('rel="preconnect" href="https://connect.test" crossorigin', $result);
        $this->assertContains('rel="dns-prefetch" href="//dns.test"', $result);
        $this->assertContains('href="https://css.test/a.css" as="style"', $result);
        $this->assertContains('href="https://fonts.test/download?id=12" as="font" crossorigin', $result);
        $this->assertContains('as="fetch" crossorigin', $result);
        $this->assertFalse(str_contains($result, 'javascript:'));
        $this->assertSame($result, $optimizer->process($result));
    }

    public function testOnlyApprovedCompleteScriptAndStylesheetAttributesAreLocalized(): void
    {
        $css = 'https://assets.test/fonts/main.css?v=1&build=2';
        $js = 'https://assets.test/script.js';
        $this->response($css, 'text/css; charset=utf-8', 'body{background:url(img.svg)}');
        $this->response($js, 'application/javascript', 'window.ready = true;');
        $optimizer = new ExternalAssetLocalizer(['self_host_asset_urls' => [$css, $js, $js]]);
        $untouched = '<script>const text = "' . $js . '"</script><!-- <script src="' . $js . '"></script> -->'
            . '<script src="' . $js . '?extra=1"></script><script type="module" src="' . $js . '"></script>'
            . '<link rel="stylesheet" integrity="hash" href="' . $css . '">';
        $this->assertSame($untouched, $optimizer->process($untouched));
        $this->assertSame([], WPTestState::$remoteRequests);
        $html = '<link rel="stylesheet" href="https://assets.test/fonts/main.css?v=1&amp;build=2">'
            . '<script type="wpsc-delayed" data-wpsc-type="text/javascript" data-wpsc-src="' . $js . '"></script>'
            . '<script src="' . $js . '"></script>' . $untouched;
        $result = $optimizer->process($html);
        $this->assertSame(3, substr_count($result, '/cache/wps-cache/external-assets/'));
        $this->assertContains($untouched, $result);
        $this->assertSame($result, $optimizer->process($html));
        $this->assertSame(2, count(WPTestState::$remoteRequests));
        $file = glob(WPSC_CACHE_DIR . 'external-assets/*.css')[0];
        $this->assertContains('https://assets.test/fonts/img.svg', file_get_contents($file));
    }

    public function testInvalidExternalResponsesFallBackAndBackOff(): void
    {
        foreach ([
            ['oversize', 'text/javascript', str_repeat('x', 2097153)],
            ['html', 'text/html', '<html>Unavailable</html>'],
            ['module', 'application/javascript', 'const x = import("./other.js");'],
        ] as [$name, $mime, $body]) {
            $url = "https://assets.test/$name.js";
            $this->response($url, $mime, $body);
            $html = '<script src="' . $url . '"></script>';
            $optimizer = new ExternalAssetLocalizer(['self_host_asset_urls' => [$url]]);
            $this->assertSame($html, $optimizer->process($html));
            $this->assertSame($html, $optimizer->process($html));
        }
        $this->assertSame(3, count(WPTestState::$remoteRequests));
        foreach (WPTestState::$remoteRequests as $request) {
            $this->assertSame(0, $request['args']['redirection']);
            $this->assertSame(2097153, $request['args']['limit_response_size']);
        }
    }

    public function testRepeatedFamiliesSubsetAndPreloadUseOneLocalFont(): void
    {
        $api = 'https://fonts.googleapis.com/css2?family=Alpha&family=Beta&text=H%C3%A9%20%26';
        $font = 'https://fonts.gstatic.com/s/abc/subset.woff2';
        $this->response($api, 'text/css', '@font-face{font-family:Alpha;src:url("' . $font . '");font-display:block;unicode-range:U+0000-00FF;}');
        $this->response($font, 'font/woff2', 'wOF2' . str_repeat("\0", 44));
        $html = '<head><link href="https://fonts.googleapis.com/css2?family=Beta&amp;family=Alpha&amp;ver=1" rel="stylesheet">'
            . '<link href="https://fonts.googleapis.com/css2?family=Alpha&amp;family=Beta&amp;ver=2" rel="stylesheet"></head>';
        $options = [
            'font_localize_google' => true, 'font_display_swap' => true, 'font_auto_preload_localized' => true,
            'font_subset_text' => 'Hé &', 'cdn_enable' => true, 'cdn_url' => 'https://cdn.test',
        ];
        $result = (new FontOptimizer($options))->process($html);
        $this->assertSame(1, substr_count($result, 'wpsc-local-font-'));
        $this->assertSame(1, substr_count($result, 'rel="preload"'));
        $this->assertSame(2, substr_count($result, 'https://cdn.test/wp-content/cache/wps-cache/fonts/'));
        $this->assertContains('unicode-range:U+0000-00FF', $result);
        $this->assertContains('font-display:swap', $result);
        $this->assertFalse(str_contains($result, 'googleapis.com'));
        $options['font_display_swap'] = false;
        $this->assertContains('font-display:block', (new FontOptimizer($options))->process($html));
        $this->assertSame([$api, $font], array_column(WPTestState::$remoteRequests, 'url'));
    }

    public function testOnlyRealFontStylesAreChangedAndFailuresKeepTheOriginalLink(): void
    {
        $optimizer = new FontOptimizer(['font_localize_google' => true, 'font_display_swap' => true, 'font_system_stack' => true]);
        $api = 'https://fonts.googleapis.com/css2?family=Missing';
        $this->response($api, 'text/css', '@font-face{src:url(https://other.test/font.woff2)}');
        $link = '<link rel="stylesheet" href="' . $api . '">';
        $script = '<script>const raw = \'<style>@font-face{src:url(font.woff2)}</style>' . $link . '\';</script>';
        $html = '<head>' . $script . $link . '<style>@font-face{src:url(local.woff2)}</style></head>';
        $result = $optimizer->process($html);
        $this->assertContains($script . $link, $result);
        $this->assertContains('url(local.woff2);font-display:swap', $result);
        $this->assertContains('wpsc-system-font', $result);
        $this->assertSame($result, $optimizer->process($result));
        $this->assertSame([$api], array_column(WPTestState::$remoteRequests, 'url'));
    }

    private function response(string $url, string $mime, string $body): void
    {
        WPTestState::$responses[$url] = [
            'response' => ['code' => 200], 'headers' => ['content-type' => $mime], 'body' => $body,
        ];
    }
}
