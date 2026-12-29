<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use ReflectionMethod;
use WPSCache\Config\Settings;
use WPSCache\Optimization\Assets\AssetCombiner;
use WPSCache\Optimization\Assets\CssMinifier;
use WPSCache\Optimization\Assets\JsMinifier;
use WPSCache\Optimization\Assets\LocalAssetPath;
use WPSCache\Optimization\Assets\ScriptManager;
use WPSCache\Optimization\Assets\StylesheetUrls;
use WPSCache\Tests\Framework\TestCase;

final class AssetCombinerTest extends TestCase
{
    public function testCombineExclusionsMatchHandlesFilenamesAndUrlFragments(): void
    {
        $combiner = new AssetCombiner(new Settings());
        $method = new ReflectionMethod($combiner, 'isExcluded');

        $this->assertTrue($method->invoke($combiner, 'checkout-style', '/assets/app.css', ['checkout-style']));
        $this->assertTrue($method->invoke($combiner, 'theme', '/assets/legacy.css?ver=2', ['legacy.css']));
        $this->assertTrue($method->invoke($combiner, 'theme', '/plugins/forms/assets/form.css', ['plugins/forms']));
        $this->assertFalse($method->invoke($combiner, 'theme', '/assets/app.css', ['checkout-style', 'legacy.css']));
    }

    public function testOnlyResolvesLocalAssetsWithMatchingExtension(): void
    {
        $file = WP_CONTENT_DIR . '/app-' . bin2hex(random_bytes(4)) . '.css';
        file_put_contents($file, '.hero{}');
        try {
            $paths = new LocalAssetPath();
            $url = '/wp-content/' . basename($file);
            $this->assertSame(realpath($file), $paths->resolve($url . '?ver=1', 'css'));
            $this->assertSame(realpath($file), $paths->resolve('//example.test' . $url, 'css'));
            $this->assertSame(null, $paths->resolve('//other.test' . $url, 'css'));
            $this->assertSame(null, $paths->resolve($url, 'js'));
            $this->assertSame(null, $paths->resolve('/wp-content/%2e%2e' . $url, 'css'));
            $this->assertSame(null, $paths->resolve($url . '?lang=fr', 'css'));
            $this->assertSame(null, $paths->resolve($url . '?ver=1&preview=yes', 'css'));
            $this->assertSame(null, $paths->resolve($url . '#fragment', 'css'));
            $this->assertSame(null, $paths->resolve('https://example.test.other.test' . $url, 'css'));
            $this->assertSame(null, LocalAssetPath::read($file, 2));
        } finally {
            unlink($file);
        }
    }

    public function testRebasesRelativeCssAssetsExactlyOnce(): void
    {
        $css = '@import "main.css";.a{background:url(../image.png)}.b{fill:url(#gradient)}.c{src:url(data:x)}';
        $result = StylesheetUrls::rebase($css, 'https://example.test/a/style.css?ver=1');
        $this->assertContains('@import "https://example.test/a/main.css"', $result);
        $this->assertContains('url(https://example.test/a/../image.png)', $result);
        $this->assertContains('url(#gradient)', $result);
        $this->assertContains('url(data:x)', $result);
        $this->assertSame($result, StylesheetUrls::rebase($result, 'https://example.test/b/combined.css'));
    }

    public function testRebasesImportsAndQuotedUrlsOnlyInStylesheetTokens(): void
    {
        $css = <<<'CSS'
            /* url(comment.png) */
            @import "base colors.css" screen;
            .a { content:"url(fake.png)"; src:url("/font.woff2"); }
            .b { background:url('a (1).png'); mask:url(?asset=123); }
            .c { background:url(//images.test/icon.svg); }
            CSS;
        $source = 'https://cdn.test/theme/main.css?ver=1';
        $result = StylesheetUrls::rebase($css, $source);
        foreach (['/* url(comment.png) */', '@import "https://cdn.test/theme/base colors.css" screen;',
            'content:"url(fake.png)"', 'url("https://cdn.test/font.woff2")', "url('https://cdn.test/theme/a (1).png')",
            'url(https://cdn.test/theme/main.css?asset=123)', 'url(//images.test/icon.svg)'] as $literal) {
            $this->assertContains($literal, $result);
        }
        $this->assertSame(null, StylesheetUrls::relocate('a{background:image-set("a.png" 1x)}', $source));
        $this->assertSame(null, StylesheetUrls::relocate('a{background:url(a\ b.png)}', $source));
    }

    public function testPrintPassPreservesCoreHandlesAndRegeneratesOnlyOnMetadataChanges(): void
    {
        $settings = new Settings(['js_combine' => true, 'js_minify' => true]);
        $original = $GLOBALS['wp_scripts'] ?? null;
        $directory = WP_CONTENT_DIR . '/test-' . bin2hex(random_bytes(5));
        mkdir($directory);
        $queue = ['parent', 'one', 'two', 'child', 'head', 'foot'];
        $registry = (object) ['queue' => $queue, 'registered' => []];
        $GLOBALS['wp_scripts'] = $registry;
        try {
            foreach ($queue as $handle) {
                file_put_contents($directory . '/' . $handle . '.js', "run('$handle'); // line comment");
                $src = content_url(basename($directory) . '/' . $handle . '.js');
                $registry->registered[$handle] = (object) ['src' => $src, 'ver' => '1'];
            }
            $registry->registered['child']->deps = ['parent'];
            $registry->registered['foot']->args = 1;
            $combiner = new AssetCombiner($settings);
            $combiner->boot();
            $combiner->boot();
            (new JsMinifier($settings))->boot();
            do_action('wp_enqueue_scripts');
            $registered = serialize($registry->registered);
            $load = static fn(string $handle) => apply_filters('script_loader_src', $registry->registered[$handle]->src, $handle);
            $this->assertSame($queue, apply_filters('print_scripts_array', $queue));
            $url = $load('one');
            $this->assertContains('/cache/wps-cache/combined/', $url);
            $this->assertSame("run('one');\n;\nrun('two');\n;\n", file_get_contents(WPSC_CACHE_DIR . 'combined/' . basename($url)));
            $this->assertSame('', $load('two'));
            foreach (['parent', 'child', 'head', 'foot'] as $handle) {
                $this->assertContains('/cache/wps-cache/js/', $load($handle));
            }
            $this->assertSame($queue, $registry->queue);
            $this->assertSame($registered, serialize($registry->registered));
            apply_filters('print_scripts_array', $queue);
            $this->assertSame($url, $load('one'));
            $registry->registered['two']->ver = '2';
            apply_filters('print_scripts_array', $queue);
            $this->assertFalse($url === $load('one'));
            $registry->registered['two']->extra = ['after' => ['runAfter()']];
            apply_filters('print_scripts_array', $queue);
            $this->assertContains('/cache/wps-cache/js/', $load('two'));
            $this->assertContains('/cache/wps-cache/js/', $load('one'));
            $combiner->purge();
            $this->assertFalse(is_file(WPSC_CACHE_DIR . 'combined/' . basename($url)));
        } finally {
            $GLOBALS['wp_scripts'] = $original;
            $this->removeDirectory($directory);
        }
    }

    public function testSkipsScriptsWithDirectivesAndStylesWithImportsOrNonDefaultMetadata(): void
    {
        $settings = new Settings(['css_combine' => true, 'js_combine' => true]);
        (new AssetCombiner($settings))->boot();
        do_action('wp_enqueue_scripts');
        foreach (['script' => ['js', "/* copyright */\n'use strict';run();"], 'style' => ['css', '@import "base.css";']] as $type => [$extension, $sensitive]) {
            $global = "wp_{$type}s";
            $original = $GLOBALS[$global] ?? null;
            $name = 'asset-' . bin2hex(random_bytes(5));
            $one = $name . '-1.' . $extension;
            $two = $name . '-2.' . $extension;
            file_put_contents(WP_CONTENT_DIR . '/' . $one, $extension === 'js' ? 'run();' : 'a{color:red;}');
            file_put_contents(WP_CONTENT_DIR . '/' . $two, $sensitive);
            $GLOBALS[$global] = $registry = (object) ['queue' => ['one', 'two'], 'registered' => [
                'one' => (object) ['src' => content_url($one)],
                'two' => (object) ['src' => content_url($two)],
            ]];
            try {
                foreach ([1, 2] as $pass) {
                    apply_filters("print_{$type}s_array", $registry->queue);
                    $this->assertSame(content_url($one), apply_filters("{$type}_loader_src", content_url($one), 'one'));
                    $this->assertSame(content_url($two), apply_filters("{$type}_loader_src", content_url($two), 'two'));
                }
                if ($extension === 'css') {
                    $registry->registered['two']->src = content_url($one);
                    $registry->registered['two']->args = 'print';
                    apply_filters('print_styles_array', $registry->queue);
                    $this->assertSame(content_url($one), apply_filters('style_loader_src', content_url($one), 'one'));
                    $registry->registered['two']->args = 'all';
                    $registry->registered['two']->extra = ['rtl' => 'replace'];
                    (new CssMinifier($settings))->processStyles();
                    $this->assertSame(content_url($one), $registry->registered['two']->src);
                    apply_filters('print_styles_array', $registry->queue);
                    $this->assertSame(content_url($one), apply_filters('style_loader_src', content_url($one), 'two'));
                    $registry->registered['two']->extra = [];
                    apply_filters('print_styles_array', $registry->queue);
                    $this->assertSame('', apply_filters('style_loader_src', content_url($one), 'two'));
                }
            } finally {
                $GLOBALS[$global] = $original;
                unlink(WP_CONTENT_DIR . '/' . $one);
                unlink(WP_CONTENT_DIR . '/' . $two);
            }
        }
    }

    public function testSafeModeAndAdminSkipAllAssetHooks(): void
    {
        foreach ([false, true] as $admin) {
            \WPTestState::$admin = $admin;
            $settings = new Settings([
                'optimization_safe_mode' => !$admin, 'css_minify' => true, 'js_minify' => true,
                'css_combine' => true, 'js_combine' => true, 'asset_unload_rules' => ['main|style|*|*'],
            ]);
            (new AssetCombiner($settings))->boot();
            (new CssMinifier($settings))->boot();
            (new JsMinifier($settings))->boot();
            (new ScriptManager($settings))->boot();
            $this->assertSame([], \WPTestState::$hooks);
        }
    }

    public function testCombinationDoesNotCrossDependenciesStrategiesOrHeaderFooterBoundaries(): void
    {
        $file = WP_CONTENT_DIR . '/test-combine.js';
        file_put_contents($file, 'console.log(1);');
        $original = $GLOBALS['wp_scripts'] ?? null;
        $registry = new class {
            public array $registered = [];
            public array $queue = [];
            public function add(string $handle, string $url): bool
            {
                $this->registered[$handle] = (object) ['src' => $url, 'extra' => []];
                return true;
            }
            public function add_data(string $handle, string $name, mixed $value): void
            {
                $this->registered[$handle]->extra[$name] = $value;
            }
            public function dequeue(array $handles): void
            {
                $this->queue = array_diff($this->queue, $handles);
            }
            public function enqueue(string $handle): void
            {
                $this->queue[] = $handle;
            }
        };
        $GLOBALS['wp_scripts'] = $registry;
        try {
            $registry->queue = ['parent', 'one', 'async', 'head', 'two', 'three', 'child'];
            foreach ($registry->queue as $handle) {
                $registry->add($handle, '/wp-content/test-combine.js');
                if ($handle !== 'head') {
                    $registry->add_data($handle, 'group', 1);
                }
            }
            $registry->registered['child']->deps = ['parent'];
            $registry->add_data('async', 'strategy', 'async');
            (new AssetCombiner(new Settings()))->scripts();
            $queue = $registry->queue;
            $this->assertSame(['parent', 'one', 'async', 'head'], array_slice($queue, 0, 4));
            $this->assertTrue(str_starts_with($queue[4], 'wpsc-combined-'));
            $this->assertSame(1, $registry->registered[$queue[4]]->extra['group']);
            $this->assertSame('child', $queue[5]);
            $this->assertSame(6, count($queue));
        } finally {
            $GLOBALS['wp_scripts'] = $original;
            unlink($file);
        }
    }
}
