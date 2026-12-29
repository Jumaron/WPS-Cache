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

    public function testKeepsModernSelectorsTypedUnitsAndDataStringsIntact(): void
    {
        $css = <<<'CSS'
            /*! Theme license */
            [title="a  b"] :is(button, a) .link:hover {
                --offset: 0px;
                width: calc(0% + var(--offset));
                transition: opacity 0s;
                flex: 0 0 0%;
                content: "url(fake.png)  /* string */";
                background: url("icon with spaces.svg");
            }
            .a/**/.b { color: red; }
            CSS;
        $result = $this->minifyEnqueued('css', $css);
        foreach (['/*! Theme license */', '[title="a  b"] :is(button,a) .link:hover', '--offset: 0px',
            'calc(0% + var(--offset))', 'opacity 0s', '0 0 0%', '"url(fake.png)  /* string */"',
            'url("/wp-content/icon with spaces.svg")', '.a/**/.b'] as $literal) {
            $this->assertContains($literal, $result);
        }
    }

    public function testKeepsUnsupportedAndMalformedInputUnchanged(): void
    {
        $module = new JsMinifier([]);
        foreach ([
            'const nested = `${name}`; // template',
            'if (yes) /a  b/.test(text);',
            "const s = 'x'; // comment\u{2028}run();",
            'const bad = "unterminated',
            'let num = 1; /* unterminated',
        ] as $js) {
            $this->assertSame($js, $module->compact($js));
        }
        $css = '.button { content: "unterminated; }';
        $this->assertSame($css, (new CssMinifier([]))->compact($css));
    }

    public function testFilterHandlesIndirectDependenciesWithoutChangingRegistrationOrTranslationPath(): void
    {
        $original = $GLOBALS['wp_scripts'] ?? null;
        $name = 'dependency-' . bin2hex(random_bytes(5)) . '.js';
        $src = content_url($name);
        $dependency = (object) ['src' => $src, 'ver' => '1', 'textdomain' => 'demo'];
        $GLOBALS['wp_scripts'] = (object) [
            'queue' => ['theme'],
            'registered' => ['theme' => (object) ['deps' => ['dep']], 'dep' => $dependency],
        ];
        $file = WP_CONTENT_DIR . '/' . $name;
        file_put_contents($file, 'const one = 1; // original');
        try {
            $module = new JsMinifier(['js_minify' => true]);
            $module->boot();
            $module->boot();
            do_action('wp_enqueue_scripts');
            $this->assertSame(1, count(\WPTestState::$hooks['script_loader_src'][9]));
            $url = apply_filters('script_loader_src', $src . '?ver=1', 'dep');
            $this->assertContains('/cache/wps-cache/js/', $url);
            $this->assertSame('const one=1;', $module->get(pathinfo($url, PATHINFO_FILENAME)));
            $this->assertSame($url, apply_filters('script_loader_src', $src . '?ver=1', 'dep'));
            $this->assertSame($src, $dependency->src);
            $this->assertSame('1', $dependency->ver);
            $dependency->ver = '2';
            $this->assertFalse($url === apply_filters('script_loader_src', $src . '?ver=1', 'dep'));
            $this->assertFalse($url === apply_filters('script_loader_src', $src . '?ver=2', 'dep'));
            $dependency->extra = ['integrity' => 'opaque'];
            $this->assertSame($src, apply_filters('script_loader_src', $src, 'dep'));
            $this->assertSame(false, apply_filters('script_loader_src', false, 'dep'));
        } finally {
            unlink($file);
            $GLOBALS['wp_scripts'] = $original;
        }
    }

    public function testKeepsExcludedLargeAndLocationSensitiveScriptsAtTheirSource(): void
    {
        $settings = ['js_delay' => true, 'excluded_js_execution' => ['critical.js'], 'excluded_js_minify' => ['assets/', 'skip-*.js']];
        $module = new JsMinifier($settings);
        $original = $GLOBALS['wp_scripts'] ?? null;
        $scripts = [
            'critical.js' => 'const n = 1;',
            'skip-module.js' => 'const n = 1;',
            'assets/app.js' => 'const n = 1;',
            'module.js' => 'const n = import("./part.js");',
            'location.js' => 'const s = document.currentScript.src;',
            'mapped.js' => "let n = 2;\n//# sourceMappingURL=app.js.map",
            'large.js' => str_repeat('var item = 0; ', 90000),
        ];
        $registry = (object) ['queue' => [], 'registered' => []];
        $GLOBALS['wp_scripts'] = $registry;
        $directory = WP_CONTENT_DIR . '/test-' . bin2hex(random_bytes(5));
        mkdir($directory . '/assets', 0755, true);
        try {
            foreach ($scripts as $file => $code) {
                file_put_contents($directory . '/' . $file, $code);
                $registry->queue[] = $file;
                $registry->registered[$file] = (object) ['src' => '/wp-content/' . basename($directory) . '/' . $file];
            }
            $module->processScripts();
            $module->processScripts();
            foreach ($scripts as $file => $code) {
                $this->assertSame('/wp-content/' . basename($directory) . '/' . $file, $registry->registered[$file]->src);
            }
        } finally {
            $this->removeDirectory($directory);
            $GLOBALS['wp_scripts'] = $original;
        }
    }

    public function testPublicStorageAndPurgeKeepKeysInThePluginCache(): void
    {
        $module = new CssMinifier([]);
        $module->set('../outside', 'body{}');
        $this->assertTrue($module->isConnected());
        $this->assertSame('body{}', $module->get('../outside'));
        $this->assertFalse(is_file(WPSC_CACHE_DIR . 'outside.css'));
        $module->delete('../outside');
        $this->assertSame(null, $module->get('../outside'));
        $module->set('other', 'main{}');
        $module->purge();
        $this->assertSame(null, $module->get('other'));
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
