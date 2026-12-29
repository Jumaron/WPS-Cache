<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Optimization\Html\FrontendOptimizer;
use WPSCache\Optimization\Html\LazyRenderOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class FrontendOptimizerTest extends TestCase
{
    public function testSkipsPartialFlushesAndNeverReplacesDocumentsWithEmptyOutput(): void
    {
        $processor = new class implements HtmlProcessor {
            public int $calls = 0;
            public function process(string $html): string { ++$this->calls; return ''; }
        };
        $optimizer = new FrontendOptimizer([$processor]);
        $html = '<!doctype html><html lang="en"><body>Text</body></html>';
        $this->assertSame($html, $optimizer->process($html, PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FLUSH));
        $this->assertSame($html, $optimizer->process($html, PHP_OUTPUT_HANDLER_FINAL));
        $this->assertSame($html, $optimizer->process($html, PHP_OUTPUT_HANDLER_CLEAN | PHP_OUTPUT_HANDLER_FINAL));
        $optimizer->process('{"html":"<html></html>"}');
        $this->assertSame(0, $processor->calls);
        $this->assertSame($html, $optimizer->process($html));
        $this->assertSame(1, $processor->calls);
    }

    public function testPreviewAndLoggedInUsersRequireValidAuthorization(): void
    {
        $optimizer = FrontendOptimizer::fromSettings(new Settings(['html_minify' => true]));
        $optimizer->boot();
        $optimizer->boot();
        $this->assertSame(1, count(\WPTestState::$hooks['template_redirect'][PHP_INT_MIN]));
        $level = ob_get_level();
        try {
            \WPTestState::$loggedIn = true;
            $_GET['wpsc_preview'] = 'unverified';
            $optimizer->startBuffer();
            $this->assertSame($level, ob_get_level());
            \WPTestState::$loggedIn = false;
            $optimizer->startBuffer();
            $this->assertSame($level, ob_get_level());
            $_GET = [];
            $optimizer->startBuffer();
            $optimizer->startBuffer();
            $this->assertSame($level + 1, ob_get_level());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testLazyRenderingTargetsOnlySelectedBlocksAndPreservesScriptContent(): void
    {
        $processor = new LazyRenderOptimizer(['lazy_render_selectors' => [' .below ', '#notes', '.below', 'body', 'invalid{}', 'html']]);
        $input = '<html><head><script>const text="</head>";</script></head><body></body></html>';
        $result = $processor->process($input);
        $this->assertContains('<script>const text="</head>";</script><style id="wpsc-lazy-render">.below,#notes{', $result);
        $this->assertContains('contain-intrinsic-block-size:auto 800px', $result);
        $this->assertSame($result, $processor->process($result));
    }

    public function testRunsProcessorsInRegistrationOrder(): void
    {
        $first = new class implements HtmlProcessor {
            public function process(string $html): string { return str_replace('</body>', '<p>first</p></body>', $html); }
        };
        $second = new class implements HtmlProcessor {
            public function process(string $html): string { return str_replace('first', 'first-second', $html); }
        };

        $optimizer = new FrontendOptimizer([$first, $second]);
        $result = $optimizer->process('<html><body></body></html>');

        $this->assertContains('<p>first-second</p>', $result);
    }

    public function testLeavesNonDocumentResponsesUntouched(): void
    {
        $processor = new class implements HtmlProcessor {
            public function process(string $html): string { return 'changed'; }
        };

        $this->assertSame('{"ok":true}', (new FrontendOptimizer([$processor]))->process('{"ok":true}'));
    }

    public function testDefersFactoriesUntilFirstDocumentAndReusesThem(): void
    {
        $calls = 0;
        $optimizer = new FrontendOptimizer([static function () use (&$calls): HtmlProcessor {
            ++$calls;
            return new class implements HtmlProcessor {
                public function process(string $html): string { return 'done'; }
            };
        }]);

        $optimizer->boot();
        $this->assertSame('product', $optimizer->process('product'));
        $this->assertSame(0, $calls);
        $this->assertSame('done', $optimizer->process('<html></html>'));
        $this->assertSame('done', $optimizer->process('<html></html>'));
        $this->assertSame(1, $calls);
    }

    public function testDisabledPipelineRegistersNoBufferButEndpointsBootBeforeOutput(): void
    {
        $settings = array_fill_keys(array_keys(Settings::defaults()), false);
        FrontendOptimizer::fromSettings(new Settings($settings))->boot();
        $this->assertFalse(isset(\WPTestState::$hooks['template_redirect']));

        $settings['css_rendered_profiles'] = $settings['image_adaptive_delivery'] = true;
        FrontendOptimizer::fromSettings(new Settings($settings))->boot();
        $this->assertTrue(isset(\WPTestState::$hooks['template_redirect']));
        $this->assertTrue(isset(\WPTestState::$hooks['rest_api_init']));
        $this->assertTrue(isset(\WPTestState::$hooks['wp_ajax_nopriv_wpsc_adaptive_image']));
    }

    public function testFactoryRespectsSettingsAndProcessesInOrder(): void
    {
        $optimizer = FrontendOptimizer::fromSettings(new Settings([
            'html_minify' => true,
            'cdn_enable' => true,
            'cdn_url' => 'https://cdn.example.test',
        ]));
        $html = '<html><head></head><body><!-- remove --><img src="/hero.jpg"></body></html>';
        $result = $optimizer->process($html);
        $this->assertContains('href="https://cdn.example.test/hero.jpg"', $result);
        $this->assertContains('src="https://cdn.example.test/hero.jpg"', $result);
        $this->assertFalse(str_contains($result, '<!-- remove -->'));
    }
}
