<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\CssDeliveryOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class CssDeliveryOptimizerTest extends TestCase
{
    public function testHandlesCoreMediaAllWithoutRewritingHandlersMediaOrRawText(): void
    {
        $processor = new CssDeliveryOptimizer(['css_async' => true]);
        $kept = <<<'HTML'
            <script>const text='<link rel="stylesheet" href="inside.js">';</script>
            <link rel="stylesheet" media='print' href="print.css">
            <link rel="stylesheet" disabled href="off.css">
            <link rel="stylesheet" href="keep.css" data-wpsc-keep>
            <link rel="stylesheet" onload = "run()" href="special.css">
            <link data-rel="stylesheet" href="missing.css">
            <noscript><link rel="stylesheet" href="fallback.css"></noscript>
            HTML;
        $eligible = '<link title-data="a > b" href="theme.css" rel = "stylesheet" media="all" />';
        $result = $processor->process($kept . $eligible);
        $this->assertTrue(str_starts_with($result, $kept));
        $this->assertContains('rel="preload" as="style"', $result);
        $this->assertContains('<noscript>' . $eligible . '</noscript>', $result);
        $this->assertSame($result, $processor->process($result));
        $safe = new CssDeliveryOptimizer(['css_async' => true, 'optimization_safe_mode' => true]);
        $this->assertSame($eligible, $safe->process($eligible));
    }

    public function testCreatesValidAsyncAndNoscriptPairForBothQuoteStyles(): void
    {
        $processor = new CssDeliveryOptimizer(['css_async' => true]);
        $double = $processor->process('<link rel="stylesheet" href="a.css">');
        $single = $processor->process("<link rel='stylesheet' href='a.css'>");

        $this->assertContains('rel="preload" as="style" onload="this.onload=null;this.rel=\'stylesheet\'"', $double);
        $this->assertContains('rel=\'preload\' as=\'style\' onload=\'this.onload=null;this.rel="stylesheet"\'', $single);
        $this->assertContains('<noscript>', $double);
    }

    public function testLeavesFallbackCriticalAndExistingHandlersIntact(): void
    {
        $processor = new CssDeliveryOptimizer(['css_async' => true]);
        $input = '<link rel="stylesheet" href="app.css"><link rel="stylesheet" href="main.css" data-wpsc-critical>'
            . '<link rel="stylesheet" href="more.css" onload="setup()">';
        $result = $processor->process($input);
        $this->assertSame(1, substr_count($result, '<noscript>'));
        $this->assertSame($result, $processor->process($result));
    }
}
