<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use ReflectionMethod;
use WPSCache\Config\Settings;
use WPSCache\Optimization\Assets\AssetCombiner;
use WPSCache\Optimization\Assets\LocalAssetPath;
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
