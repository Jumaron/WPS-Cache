<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\JavaScriptOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class JavaScriptStrategyTest extends TestCase
{
    public function testOnlyEligibleExternalScriptsChangeAndUnrelatedBytesStayIdentical(): void
    {
        $optimizer = new JavaScriptOptimizer(['js_defer' => true, 'excluded_js_execution' => ['checkout.js']]);
        $kept = <<<'HTML'
            <!doctype html><html><head><title>Grüße &amp; ☀</title></head><body data-a="  >  ">
            <!-- <script src="/fictional.js"></script> -->
            <svg viewBox="0 0 42 42"><path d="M1 1"/></svg>
            <template><script src="/template.js"></script></template>
            <script type="application/json">{"html":"<span>"}</script>
            <script type=module src="/module.js"></script>
            <script src="/checkout.js"></script><script data-wpsc-keep src="/keep.js"></script>
            <script async src="/native.js"></script><script defer src="/deferred.js"></script>
            <script id='widget-js' src='/widget.js'></script><script id='widget-js-after'>widget()</script>
            <script id='jquery-core-js' src='/wp-content/cache/wps-cache/js/123.js'></script>
            <script src="/wp-content/plugins/WPS-Cache/assets/js/own.js"></script>
            HTML;
        $eligible = '<script src="/wp-content/cache/wps-cache/combined/hash.js" fetchpriority="high"></script>';
        $original = $kept . $eligible . '</body></html>';
        $result = $optimizer->process($original);
        $this->assertSame($kept . str_replace('high">', 'high" defer>', $eligible) . '</body></html>', $result);
        $this->assertSame($result, $optimizer->process($result));
    }

    public function testDelayRestoresAttributeValuesAndRequiresAnActualBodyEnd(): void
    {
        $optimizer = new JavaScriptOptimizer(['js_delay' => true, 'js_delay_strategy' => 'idle', 'js_delay_timeout' => 99999]);
        $script = '<script id="app-js" type="module" nonce="demo" src="/file.js?a=1&amp;b=2"></script>';
        $this->assertSame($script, $optimizer->process($script));
        $html = '<html><body>' . $script . '<script>const text="</body>";</script></body></html>';
        $result = $optimizer->process($html);
        $this->assertContains('data-wpsc-type="module"', $result);
        $this->assertContains('data-wpsc-src="/file.js?a=1&amp;b=2"', $result);
        $this->assertContains('nonce="demo"', $result);
        $this->assertContains("var strategy = 'idle';", $result);
        $this->assertContains('setTimeout(boot, 30000)', $result);
        $this->assertFalse(str_contains($result, 'dispatchEvent'));
        $this->assertSame($result, $optimizer->process($result));
        $incomplete = substr($html, 0, -14);
        $this->assertSame($incomplete, $optimizer->process($incomplete));
    }

    public function testInlineDeferAndDocumentEntryPointUseTheSameEligibility(): void
    {
        $optimizer = new JavaScriptOptimizer(['js_defer_inline' => true]);
        $code = str_repeat('run();', 20);
        $input = '<html><body><script id="app">' . $code . '</script><script id="app-js-extra">' . $code . '</script></body></html>';
        $result = $optimizer->process($input);
        $this->assertContains('id="app" type="wpsc-inline-deferred"', $result);
        $this->assertContains('<script id="app-js-extra">' . $code . '</script>', $result);
        $this->assertContains('id="wpsc-inline-defer"', $result);
        $dom = new \DOMDocument();
        $dom->loadHTML($input);
        $optimizer->processDom($dom);
        $this->assertSame('wpsc-inline-deferred', $dom->getElementById('app')->getAttribute('type'));
        $this->assertSame('', $dom->getElementById('app-js-extra')->getAttribute('type'));
    }

    public function testConsentStrategyWaitsForNamedEventAndHasNoTimeoutWhenDisabled(): void
    {
        $optimizer = new JavaScriptOptimizer([
            'js_delay' => true,
            'js_delay_strategy' => 'consent',
            'js_delay_timeout' => 0,
            'excluded_js_execution' => [],
        ]);
        $html = '<html><body><script src="https://cdn.example.test/app.js"></script></body></html>';
        $result = $optimizer->process($html);

        $this->assertContains('data-wpsc-src="https://cdn.example.test/app.js"', $result);
        $this->assertContains("var strategy = 'consent';", $result);
        $this->assertContains("window.addEventListener('wpsc:consent'", $result);
        $this->assertFalse(str_contains($result, 'setTimeout(boot, 8000)'));
    }

    public function testSkipsScriptFreeDocumentAndRestoresLibxmlMode(): void
    {
        $optimizer = new JavaScriptOptimizer(['js_defer' => true]);
        $original = '<html><body>Unchanged</body></html>';
        $this->assertSame($original, $optimizer->process($original));

        $previous = libxml_use_internal_errors(false);
        try {
            $html = $optimizer->process('<html><body><script src="/app.js"></script></body></html>');
            $this->assertContains('defer', $html);
            $this->assertFalse(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }
}
