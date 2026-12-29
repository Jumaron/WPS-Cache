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
        $this->assertContains('<video preload="none" loading="lazy" src="/clip.mp4">', $result);
        $this->assertFalse(str_contains($result, 'wpsc-video-lazy'));
        $this->assertContains('background:var(--wpsc-bg-image,url(/poster.jpg))', $result);
        $this->assertContains('data-wpsc-bg', $result);
    }

    public function testDeferredBackgroundRetainsShorthandAndAvoidsRebuildingUrlsInJs(): void
    {
        $optimizer = new MediaOptimizer(['media_lazy_backgrounds' => true]);
        $skip = '<script>const item = "style=\'background:url(/test)\'"</script><div data-style="background:url(/fake)"></div>';
        $html = '<body>' . $skip . '<div style="color:red; background: url(\'/photo one.jpg\') center/cover no-repeat"></div></body>';
        $result = $optimizer->process($html);
        $this->assertContains($skip, $result);
        $this->assertContains('background: var(--wpsc-bg-image,url(\'/photo one.jpg\')) center/cover no-repeat', $result);
        $this->assertContains('items.forEach(load)', $result);
        $this->assertSame(1, substr_count($result, 'id="wpsc-bg-lazy"'));
        $this->assertSame($result, $optimizer->process($result));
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
        $frame = '<iframe src="https://www.youtube.com/embed/abc123" title="Original title" referrerpolicy="no-referrer"></iframe>';
        $html = '<body>' . $ordinary . $frame . '</body>';
        $result = $optimizer->process($html);
        $this->assertContains($ordinary, $result);
        $this->assertContains('wpsc-youtube-wrapper', $result);
        $this->assertContains('<template>' . $frame . '</template>', $result);
        $this->assertSame(1, substr_count($result, 'id="wpsc-facades"'));
    }

    public function testOneResponsivePreloadHonorsCorePriorityAndSkipsScriptsAndHiddenTemplates(): void
    {
        $optimizer = new MediaOptimizer(['media_lazy_load' => true, 'media_lazy_load_exclude_count' => 3, 'media_lcp_preload' => true]);
        $skip = '<script>const item = \'<img src="/fake.jpg">\'</script><template><img src="/item.jpg"></template>';
        $html = '<head></head><body>' . $skip . '<img src="/logo.jpg"><img src="/two.jpg"><img src="/third.jpg">'
            . '<img src="/hero.jpg" fetchpriority="high" srcset="/small.jpg 480w, /hero.jpg 960w" sizes="80vw"></body>';
        $result = $optimizer->process($html);
        $this->assertSame(2, substr_count($result, 'fetchpriority="high"'));
        $this->assertContains('href="/hero.jpg" imagesrcset="/small.jpg 480w, /hero.jpg 960w" imagesizes="80vw"', $result);
        $this->assertFalse(str_contains($result, 'loading="lazy"'));
        $this->assertContains($skip, $result);
    }

    public function testAuthorMediaChoicesSurvive(): void
    {
        $optimizer = new MediaOptimizer(['media_lazy_load_video' => true, 'media_vimeo_facade' => true]);
        $html = '<body><video autoplay src="/autoplay.mp4"></video><video preload="metadata"></video>'
            . '<iframe src="https://example.test/?vimeo.com"></iframe><iframe sandbox src="https://player.vimeo.com/abc"></iframe></body>';
        $this->assertSame($html, $optimizer->process($html));
    }
}
