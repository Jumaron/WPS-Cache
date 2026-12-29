<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\RenderedCssOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class RenderedCssOptimizerTest extends TestCase
{
    public function testPreviewStateDoesNotLeakIntoThePageOrCacheKey(): void
    {
        $directory = $this->temporaryDirectory('rendered-preview');
        $processor = new RenderedCssOptimizer([
            'css_rendered_profiles' => true, 'css_critical_rendered' => true, 'css_linked_prune' => true,
            'html_cache' => true, 'cache_device_mode' => 'mobile', 'cache_ignored_query_params' => ['utm_*'],
        ], $directory);
        $_SERVER['REQUEST_URI'] = '/sample/?wpsc_preview=redacted&b=2&wpsc_refresh_css_profile=1&utm_source=example&a=1';
        $_SERVER['HTTP_USER_AGENT'] = 'iPad';
        $html = '<html><head><link rel="stylesheet" href="/theme/site.css"></head><body></body></html>';
        \WPTestState::$admin = true;
        $capture = $processor->process($html);
        $this->assertFalse(str_contains($capture, 'redacted'));
        $this->assertFalse(str_contains($capture, 'keepalive:true'));
        preg_match('/const config=(.+);/', $capture, $match);
        $config = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('/sample/?a=1&b=2', $config['url']);
        $this->assertSame('mobile', $config['device']);
        $request = new class($config) {
            public function __construct(private array $settings) {}
            public function get_param(string $name): mixed { return $this->settings[$name] ?? null; }
            public function get_json_params(): array
            {
                return $this->settings + ['sheets' => [[
                    'href' => 'https://example.test/theme/site.css',
                    'critical' => '.hero{background:url(hero.jpg)}',
                    'used' => '.hero{background:url(hero.jpg)}',
                ]]];
            }
        };
        $events = [];
        add_action('wpsc_clear_cache', static function () use (&$events): void { $events[] = 'all'; });
        add_action('wpsc_css_profile_updated', static function (string $url) use (&$events): void { $events[] = $url; });
        $_SERVER['HTTP_ORIGIN'] = 'https://example.test:444';
        $this->assertSame('invalid_origin', $processor->recordProfile($request)->code);
        $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
        $this->assertSame(['stored' => true], $processor->recordProfile($request)->get_data());
        $this->assertSame(['https://example.test/sample/?a=1&b=2'], $events);
        \WPTestState::$admin = false;
        $this->assertSame('invalid_token', $processor->recordProfile($request)->code);
        $_SERVER['REQUEST_URI'] = '/sample/?b=2&a=1';
        $this->assertContains('url(https://example.test/theme/hero.jpg)', $processor->process($html));
        $_SERVER['HTTP_USER_AGENT'] = 'Desktop';
        $this->assertSame($html, $processor->process($html));
    }

    public function testOnlyReplacesACompleteCurrentRunAtItsOriginalPosition(): void
    {
        $directory = $this->temporaryDirectory('rendered-sources');
        $processor = new RenderedCssOptimizer([
            'css_rendered_profiles' => true, 'css_critical_rendered' => true, 'css_linked_prune' => true,
        ], $directory);
        $first = '<link rel="stylesheet" href="/first.css?ver=1" media="all">';
        $second = '<link rel="stylesheet" href="/second.css">';
        $before = '<html><head><style>.header{color:red}</style>';
        $after = '<style>.footer{color:blue}</style></head></html>';
        $html = $before . $first . $second . $after;
        $this->assertTrue($processor->storeProfile([
            'url' => '/', 'sources' => ['/first.css?ver=1', '/second.css'], 'critical' => '', 'used' => 'main{display:grid}',
        ]));
        $result = $processor->process($html);
        $this->assertContains($before . '<link rel="stylesheet" href="https://example.test/wp-content/cache/wps-cache/rendered-css/', $result);
        $this->assertTrue(str_ends_with($result, $after));
        $this->assertFalse(str_contains($result, 'rel="preload"'));
        foreach ([
            $first, $second . $first, $first . '<style>a{}</style>' . $second,
            str_replace('ver=1', 'ver=2', $first) . $second,
            str_replace('all', 'print', $first) . $second,
            $first . str_replace('<link', '<link data-wpsc-keep', $second),
            $first . str_replace('<link', '<link integrity="sha384-test"', $second),
        ] as $run) {
            $test = $before . $run . $after;
            $this->assertSame($test, $processor->process($test));
        }
        $file = glob($directory . '/*.css')[0];
        file_put_contents($file, 'X');
        clearstatcache();
        $this->assertSame($html, $processor->process($html));
        unlink($file);
        $this->assertSame($html, $processor->process($html));
    }

    public function testRejectsOversizedCrossOriginAndExpiredProfiles(): void
    {
        $directory = $this->temporaryDirectory('rendered-expiry');
        $processor = new RenderedCssOptimizer(['css_rendered_profiles' => true, 'css_profile_retention' => 1], $directory);
        $base = ['url' => '/', 'used' => 'a{color:blue}', 'sources' => ['/page.css']];
        foreach ([
            ['critical' => str_repeat('x', 262145)], ['used' => str_repeat('x', 786433)],
            ['url' => 'https://foreign.test/'], ['sources' => ['https://example.test:444/page.css']],
            ['sources' => ['http://example.test/page.css']], ['sources' => ['/page.css', '/page.css']],
            ['sources' => [[]]], ['used' => []], ['device' => 'invalid'],
        ] as $override) {
            $this->assertFalse($processor->storeProfile($override + $base));
        }
        $this->assertTrue($processor->storeProfile($base));
        $this->assertTrue(is_array($processor->loadProfile('/', 'desktop')));
        touch(glob($directory . '/*.json')[0], time() - 2 * DAY_IN_SECONDS);
        clearstatcache();
        $this->assertSame(null, $processor->loadProfile('/', 'desktop'));
    }

    public function testStoresAndAppliesBrowserDerivedCriticalAndUsedCss(): void
    {
        $directory = $this->temporaryDirectory('rendered-css');
        $processor = new RenderedCssOptimizer([
            'css_rendered_profiles' => true,
            'css_critical_rendered' => true,
            'css_linked_prune' => true,
            'css_profile_retention' => 30,
        ], $directory, 'https://example.test/wp-content/cache/rendered-css');

        $this->assertTrue($processor->storeProfile([
            'url' => '/sample/',
            'device' => 'desktop',
            'critical' => '.hero{display:grid}.price::before{content:"$1"}',
            'used' => '.hero{display:grid}.footer{color:#222}',
            'sources' => ['https://example.test/wp-content/themes/site/style.css'],
        ]));

        $_SERVER['REQUEST_URI'] = '/sample/';
        $_SERVER['HTTP_USER_AGENT'] = 'Desktop Browser';
        $html = $processor->process('<html><head><link rel="stylesheet" href="https://example.test/wp-content/themes/site/style.css"></head><body></body></html>');
        $this->assertContains('id="wpsc-critical-css"', $html);
        $this->assertContains('.hero{display:grid}', $html);
        $this->assertContains('content:"$1"', $html);
        $this->assertContains('rendered-css/', $html);
        $this->assertFalse(str_contains($html, 'themes/site/style.css'));
        $this->removeDirectory($directory);
    }

    public function testCaptureScriptIsRestrictedToAdministrators(): void
    {
        $directory = $this->temporaryDirectory('rendered-css-auth');
        $processor = new RenderedCssOptimizer([
            'css_rendered_profiles' => true,
            'css_critical_rendered' => true,
            'css_linked_prune' => true,
            'css_profile_retention' => 30,
        ], $directory, 'https://example.test/wp-content/cache/rendered-css');
        $html = '<html><head></head><body></body></html>';

        $this->assertFalse(str_contains($processor->process($html), 'wpsc-rendered-css-audit'));
        \WPTestState::$admin = true;
        $result = $processor->process($html);
        $this->assertContains('wpsc-rendered-css-audit', $result);
        $this->assertContains('X-WP-Nonce', $result);
        $this->removeDirectory($directory);
    }
}
