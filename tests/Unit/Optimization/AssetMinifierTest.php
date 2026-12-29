<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Assets\CssMinifier;
use WPSCache\Optimization\Assets\JsMinifier;
use WPSCache\Tests\Framework\TestCase;

final class AssetMinifierTest extends TestCase
{
    public function testMinifiesLocalScriptAndPreservesAutomaticSemicolonInsertion(): void
    {
        $contents = "const ratio = x / /x/.test(y);\nif (ready)\n  run(); // comment\nfunction run() { return\n  1; }";
        $result = $this->minifyEnqueued('js', $contents);
        $this->assertContains('x/ /x/.test(y)', $result);
        $this->assertContains("if(ready)\nrun()", $result);
        $this->assertContains("return\n1", $result);
        $this->assertFalse(str_contains($result, 'comment'));
    }

    public function testPreservesIdsDescendantsAndRelativeUrls(): void
    {
        $result = $this->minifyEnqueued('css', '#MyId :focus { background: url(../image.jpg); margin: 0px; }');
        $this->assertContains('#MyId :focus', $result);
        $this->assertContains('margin:0', $result);
        $this->assertContains('url(/wp-content/../image.jpg)', $result);
    }

    private function minifyEnqueued(string $type, string $contents): string
    {
        $name = 'app-' . bin2hex(random_bytes(4)) . '.' . $type;
        $file = WP_CONTENT_DIR . '/' . $name;
        $src = '/wp-content/' . $name;
        $registryName = $type === 'css' ? 'wp_styles' : 'wp_scripts';
        $original = $GLOBALS[$registryName] ?? null;
        $registry = (object) [
            'queue' => ['excluded', 'app'],
            'registered' => [
                'excluded' => (object) ['src' => $src],
                'app' => (object) ['src' => $src],
            ],
        ];
        $GLOBALS[$registryName] = $registry;
        $settings = ["excluded_{$type}_minify" => ['excluded']];
        $module = $type === 'css' ? new CssMinifier($settings) : new JsMinifier($settings);
        file_put_contents($file, $contents);
        $key = null;
        try {
            $type === 'css' ? $module->processStyles() : $module->processScripts();
            $this->assertSame($src, $registry->registered['excluded']->src);
            $url = $registry->registered['app']->src;
            $this->assertContains('/cache/wps-cache/' . $type . '/', $url);
            $key = pathinfo($url, PATHINFO_FILENAME);
            return (string) $module->get($key);
        } finally {
            if ($key !== null) {
                $module->delete($key);
            }
            unlink($file);
            $GLOBALS[$registryName] = $original;
        }
    }
}
