<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Media\GravatarCache;
use WPSCache\Scheduling\CronHooks;
use WPSCache\Tests\Framework\TestCase;

final class GravatarCacheTest extends TestCase
{
    public function testColdRequestsQueueOneBackgroundFetchAndReuseVerifiedBytes(): void
    {
        $settings = new Settings(['gravatar_local_cache' => true]);
        $cache = new GravatarCache($settings);
        $cache->boot();
        $url = 'https://secure.gravatar.com/avatar/local?s=64';
        $foreign = 'https://example.test/avatar/unrelated';
        $this->assertSame($foreign, $cache->localize($foreign));
        $this->assertSame($url, $cache->localize($url));
        $this->assertSame($url, $cache->localize($url));
        do_action('shutdown');
        $this->assertSame([], \WPTestState::$remoteRequests);
        $this->assertSame(1, count(get_option('wpsc_gravatar_queue')));
        $this->assertTrue(wp_next_scheduled(CronHooks::GRAVATARS) !== false);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        \WPTestState::$responses[$url] = ['response' => ['code' => 200], 'body' => $png];
        do_action(CronHooks::GRAVATARS);
        $this->assertSame(1, count(\WPTestState::$remoteRequests));
        $this->assertFalse(get_option('wpsc_gravatar_queue'));
        $local = (new GravatarCache($settings))->localize($url);
        $this->assertContains('/gravatars/' . hash('sha256', $url) . '.png', $local);
        $this->assertSame($png, file_get_contents(WPSC_CACHE_DIR . 'gravatars/' . basename($local)));
    }

    public function testInvalidImageCannotBeSavedWithAForgedMimeType(): void
    {
        $settings = new Settings(['gravatar_local_cache' => true]);
        $cache = new GravatarCache($settings);
        $url = 'https://gravatar.com/avatar/other';
        \WPTestState::$responses[$url] = ['response' => ['code' => 200], 'body' => '<html>Blocked</html>', 'headers' => ['content-type' => 'image/jpeg']];
        $cache->localize($url);
        $cache->enqueue();
        $cache->fetch();
        $this->assertSame($url, (new GravatarCache($settings))->localize($url));
    }
}
