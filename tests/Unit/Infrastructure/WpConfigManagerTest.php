<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Infrastructure\WordPress\WpConfigManager;
use WPSCache\Tests\Framework\TestCase;

final class WpConfigManagerTest extends TestCase
{
    public function testProviderRemovalReusesOurMarkerAndKeepsTheOriginalPolicy(): void
    {
        $file = $this->temporaryDirectory('provider-save') . '/wp-config.php';
        $manager = new WpConfigManager($file);
        foreach (['', "define('WP_CACHE', false);\n"] as $line) {
            $original = "<?php\ndeclare(strict_types=1);\n" . $line . "define('DB_NAME', 'test');\n";
            file_put_contents($file, $original);
            $this->assertFalse($manager->hasCacheFlag());
            $this->assertTrue($manager->enableCache());
            $enabled = file_get_contents($file);
            $this->assertTrue($manager->hasCacheFlag());
            file_put_contents($file, str_replace("define('WP_CACHE', true);", '', $enabled));
            $this->assertFalse($manager->hasCacheFlag());
            $this->assertTrue($manager->restoreMissingCacheFlag());
            $this->assertSame($enabled, file_get_contents($file));
            $this->assertTrue($manager->disableCache());
            $this->assertSame($original, file_get_contents($file));
        }
    }

    public function testProviderRepairLeavesExplicitOrDynamicHostPolicyAlone(): void
    {
        $file = $this->temporaryDirectory('provider-host') . '/wp-config.php';
        $manager = new WpConfigManager($file);
        foreach (['false', "getenv('CACHE_ENABLED')"] as $value) {
            $original = "<?php\n// define('WP_CACHE', true);\ndefine('WP_CACHE', $value);\n";
            file_put_contents($file, $original);
            $this->assertFalse($manager->hasCacheFlag());
            $manager->restoreMissingCacheFlag();
            $this->assertSame($original, file_get_contents($file));
        }
    }

    public function testEnablesUpdatesAndDisablesWpCacheWithoutDuplicates(): void
    {
        $directory = $this->temporaryDirectory('wp-config');
        $file = $directory . '/wp-config.php';
        file_put_contents($file, "<?php\ndefine('DB_NAME', 'test');\n");
        $manager = new WpConfigManager($file);

        $this->assertTrue($manager->enableCache());
        $this->assertTrue($manager->enableCache());
        $enabled = file_get_contents($file);
        $this->assertSame(1, substr_count((string) $enabled, "define('WP_CACHE', true);"));

        $this->assertTrue($manager->disableCache());
        $this->assertFalse(str_contains((string) file_get_contents($file), 'WP_CACHE'));
    }

    public function testCommentsAndStrictTypesSurviveEnablingAndDisabling(): void
    {
        $file = $this->temporaryDirectory('strict-config') . '/wp-config.php';
        $prefix = "<?php\r\n\r\n/* Site config */\r\ndeclare(strict_types=1);\r\n// define('WP_CACHE', false);\r\n";
        file_put_contents($file, $prefix . "define('DB_NAME', 'test');\r\n");
        $manager = new WpConfigManager($file);
        $this->assertTrue($manager->enableCache());
        $this->assertContains($prefix . "define('WP_CACHE', true); /* WPS-Cache managed */\r\n", file_get_contents($file));
        $this->runPhp([PHP_BINARY, '-l', $file]);
        $this->assertTrue($manager->disableCache());
        $this->assertContains($prefix, file_get_contents($file));
    }

    public function testDynamicConfigurationIsNeverReplaced(): void
    {
        $file = $this->temporaryDirectory('custom-config') . '/wp-config.php';
        $content = "<?php\ndefine('WP_CACHE', getenv('CACHE_ENABLED'));\n";
        file_put_contents($file, $content);
        $this->assertFalse((new WpConfigManager($file))->enableCache());
        $this->assertSame($content, file_get_contents($file));
    }

    public function testExistingOperatorConfigurationSurvivesActivationAndDeactivation(): void
    {
        $file = $this->temporaryDirectory('existing-config') . '/wp-config.php';
        foreach (['true', 'false'] as $value) {
            $original = "<?php\ndefine('WP_CACHE', $value); // Host policy\n";
            file_put_contents($file, $original);
            $manager = new WpConfigManager($file);
            $this->assertTrue($manager->enableCache());
            $this->assertContains("define('WP_CACHE', true);", file_get_contents($file));
            $this->assertTrue($manager->disableCache());
            $this->assertSame($original, file_get_contents($file));
        }
        foreach (["\\define('WP_CACHE', false);", "const WP_CACHE = false;"] as $expression) {
            file_put_contents($file, "<?php\n" . $expression);
            $this->assertFalse((new WpConfigManager($file))->enableCache());
            $this->assertSame("<?php\n" . $expression, file_get_contents($file));
        }
    }
}
