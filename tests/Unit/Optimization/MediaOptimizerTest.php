<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\Html\MediaOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class MediaOptimizerTest extends TestCase
{
    public function testRunsVideoAndBackgroundSettingsIndependently(): void
    {
        $optimizer = new MediaOptimizer(['media_lazy_load_video' => true, 'media_lazy_backgrounds' => true]);
        $html = '<body><video src="/clip.mp4"></video><div style="background:url(/poster.jpg)"></div></body>';
        $result = $optimizer->process($html);
        $this->assertContains('data-wpsc-src="/clip.mp4"', $result);
        $this->assertContains('data-wpsc-bg="/poster.jpg"', $result);
    }

    public function testDocumentStateDoesNotLeakAndExplicitAttributesRemainIntact(): void
    {
        $optimizer = new MediaOptimizer(['media_lazy_load' => true, 'media_lazy_load_exclude_count' => 1, 'media_lcp_preload' => true]);
        $first = $optimizer->process('<head></head><body><img src="/first.jpg"><img src="/other.jpg"></body>');
        $this->assertContains('href="/first.jpg"', $first);
        $this->assertSame(1, substr_count($first, 'loading="lazy"'));

        $second = $optimizer->process('<head></head><body><img loading="eager" fetchpriority="high" src="/new.jpg"></body>');
        $this->assertContains('href="/new.jpg"', $second);
        $this->assertSame(1, substr_count($second, 'loading='));
        $this->assertSame(2, substr_count($second, 'fetchpriority='));
    }

    public function testFacadeReplacesBothIframeTagsButKeepsOrdinaryFrames(): void
    {
        $optimizer = new MediaOptimizer(['media_youtube_facade' => true]);
        $ordinary = '<iframe src="https://example.test/"></iframe>';
        $html = $ordinary . '<iframe src="https://www.youtube.com/embed/abc123"></iframe>';
        $result = $optimizer->process($html);
        $this->assertContains($ordinary, $result);
        $this->assertContains('wpsc-youtube-wrapper', $result);
        $this->assertSame(1, substr_count($result, '</iframe>'));
    }
}
