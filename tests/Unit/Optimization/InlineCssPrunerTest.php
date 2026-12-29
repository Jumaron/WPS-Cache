<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\InlineCssPruner;
use WPSCache\Tests\Framework\TestCase;

final class InlineCssPrunerTest extends TestCase
{
    public function testKeepsFontAndAnimationDeclarationsWhilePruningMissingClasses(): void
    {
        $optimizer = new InlineCssPruner(['remove_unused_css' => true]);
        $input = '<html><head><style>@font-face{font-family:a;src:url(a.woff2)}'
            . '@keyframes fade{from{opacity:0}to{opacity:1}}'
            . '@media print{.used{display:block}.unused{display:none}}'
            . '</style></head><body class="used"></body></html>';
        $result = $optimizer->process($input);
        $this->assertContains('@font-face{font-family:a;src:url(a.woff2)}', $result);
        $this->assertContains('@keyframes fade{from{opacity:0}to{opacity:1}}', $result);
        $this->assertContains('@media print{.used{display:block}}', $result);
        $this->assertFalse(str_contains($result, '.unused'));
    }
}
