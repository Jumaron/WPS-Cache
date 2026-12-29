<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\InlineCssPruner;
use WPSCache\Tests\Framework\TestCase;

final class InlineCssPrunerTest extends TestCase
{
    public function testPreservesDynamicRulesQuotedBracesAndUnrelatedMarkup(): void
    {
        $optimizer = new InlineCssPruner(['remove_unused_css' => true, 'css_safelist' => ['theme-*']]);
        $html = <<<'HTML'
            <!doctype html><html><head><style>.unused{width:3px}.used{content:"}";}.theme-late{display:grid}
            .has-open{color:red}#id.used{color:blue}.parent[data-filter]{opacity:1}.a:is(.x,.y){color:pink}
            @supports(display:grid){.gone{display:grid}.used{display:flex}}
            </style><style nonce="n">.never{opacity:0}</style></head>
            <body id="id" class='used'><svg viewBox="0 0 42 42"><path d="M1 1"/></svg><span>A</span> <span>B</span></body></html>
            HTML;
        $this->assertSame(str_replace(['.unused{width:3px}', '.gone{display:grid}'], '', $html), $optimizer->process($html));
        $invalid = '<style>.unused{width:3px}.broken{color:red</style>';
        $this->assertSame($invalid, $optimizer->process($invalid));
        $this->assertSame('<p>ok</p>', $optimizer->process('<style>.used{color:red}</style><p>ok</p>'));
    }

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
