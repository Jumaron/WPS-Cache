<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Maintenance;

use WPSCache\Config\Settings;
use WPSCache\Maintenance\ExpiredPages;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Tests\Framework\TestCase;

final class ExpiredPagesTest extends TestCase
{
    private function fixture(string $relative, int $age): string
    {
        $file = WPSC_CACHE_DIR . 'html/' . $relative;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, 'page');
        touch($file, time() - $age);
        return $file;
    }

    public function testSweepResumesWithoutLosingFreshStaleAndUnrelatedFiles(): void
    {
        $settings = new Settings(['cache_lifetime' => 60, 'cache_stale_ttl' => 60]);
        $keep = [
            $this->fixture('example.test/nested/index.html', 30),
            $this->fixture('example.test/nested/index-mobile.html', 90),
            $this->fixture('example.test/nested/index.php', 180),
            $this->fixture('example.test/nested/custom.html', 180),
            $this->fixture('example.test/nested/index.html.lock', 1),
            $this->fixture('other.test/index.html', 180),
        ];
        $delete = [];
        foreach (['index.html', 'index.html.gz', 'index.html.lock', 'index-tablet.html.br'] as $name) {
            $delete[] = $this->fixture('example.test/nested/a/b/' . $name, 180);
        }
        $delete[] = $this->fixture('example.test/last/index.html', 180);
        $cursor = [];
        $calls = 0;
        do {
            $cursor = (new ExpiredPages($settings))->sweep($cursor, 2);
            ++$calls;
        } while ($cursor && $calls < 30);
        $this->assertSame([], $cursor);
        $this->assertTrue($calls > 1);
        foreach ($keep as $file) {
            $this->assertFileExists($file);
        }
        foreach ($delete as $file) {
            $this->assertFalse(is_file($file), "Expected expired variant to be removed: $file");
        }
    }

    public function testDailyMaintenanceDoesNotVisitAnotherSitesSubdirectory(): void
    {
        $GLOBALS['wpdb'] = (object) ['network' => true];
        $other = $this->fixture('example.test/other/index.html', 5000);
        $own = $this->fixture('example.test/own/index.html', 5000);
        MaintenanceScheduler::cleanupCache(new Settings());
        $this->assertFalse(is_file($own));
        $this->assertFileExists($other);
        $this->assertFalse(get_option('wpsc_cache_cleanup_cursor'));
    }

    public function testPrivateTemplatesUseTheFiveMinuteLimitAndRespectUnrelatedFiles(): void
    {
        $directory = $this->temporaryDirectory('private-expiry');
        mkdir($directory . '/private/example.test', 0755, true);
        foreach (['index.html', 'index-user-7-role-subscriber.html', 'index-user-8-role-subscriber.html'] as $file) {
            touch($directory . '/private/example.test/' . $file, time() - (str_contains($file, '-8-') ? 30 : 360));
        }
        $script = $directory . '/run.php';
        $code = <<<'PHP'
            define('ABSPATH', __DIR__ . '/wp/');
            define('WPSC_PRIVATE_CACHE_DIR', __DIR__ . '/private/');
            require $argv[1];
            (new WPSCache\Maintenance\ExpiredPages(new WPSCache\Config\Settings()))->sweep();
            PHP;
        file_put_contents($script, "<?php\n" . $code);
        $this->runPhp([PHP_BINARY, $script, dirname(__DIR__, 2) . '/bootstrap.php']);
        $this->assertFileExists($directory . '/private/example.test/index.html');
        $this->assertFileExists($directory . '/private/example.test/index-user-8-role-subscriber.html');
        $this->assertFalse(is_file($directory . '/private/example.test/index-user-7-role-subscriber.html'));
    }
}
