<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Tests\Framework\TestCase;

final class ApacheConfigManagerTest extends TestCase
{
    public function testSecurityDefaultsPreserveExplicitHostPolicies(): void
    {
        require_once __DIR__ . '/server-functions.php';
        $manager = new ApacheConfigManager();
        $manager->sendSecurityHeaders();
        $this->assertSame([
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: strict-origin-when-cross-origin',
        ], \WPTestState::$options['sent']);
        \WPTestState::$options['sent'] = [];
        \WPTestState::$options['headers'] = [
            'referrer-policy: no-referrer', 'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'self'",
        ];
        $manager->sendSecurityHeaders();
        $this->assertSame([], \WPTestState::$options['sent']);
    }

    public function testCleanupDoesNotRemoveNestedHostRulesInsideDamagedMarkers(): void
    {
        $file = $this->temporaryDirectory('other-rules') . '/.htaccess';
        $original = "# BEGIN WPS Cache\n# BEGIN WordPress\nKeep\n# END WordPress\n# END WPS Cache\n";
        file_put_contents($file, $original);
        (new ApacheConfigManager($file))->removeConfiguration();
        $this->assertSame($original, file_get_contents($file));
    }

    public function testApplyRemovesOnlyTheLegacyOwnedBlock(): void
    {
        $directory = $this->temporaryDirectory('apache-config');
        $htaccess = $directory . '/.htaccess';
        file_put_contents($htaccess, "# BEGIN WPS Cache\nInvalidDirective on\n# END WPS Cache\n# BEGIN WordPress\n");

        (new ApacheConfigManager($htaccess))->applyConfiguration();

        $this->assertSame("# BEGIN WordPress\n", (string) file_get_contents($htaccess));
    }

    public function testApplyPreservesHtaccessWithoutOwnedMarkers(): void
    {
        $directory = $this->temporaryDirectory('apache-config-preserve');
        $htaccess = $directory . '/.htaccess';
        $content = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
        file_put_contents($htaccess, $content);

        (new ApacheConfigManager($htaccess))->applyConfiguration();

        $this->assertSame($content, (string) file_get_contents($htaccess));
    }

    public function testSimilarMarkersBelongingToAnotherPluginArePreserved(): void
    {
        $file = $this->temporaryDirectory('other-rules') . '/.htaccess';
        $original = "# BEGIN WPS Cache Plus\nKeep\n# END WPS Cache Plus\n";
        file_put_contents($file, $original);
        (new ApacheConfigManager($file))->removeConfiguration();
        $this->assertSame($original, file_get_contents($file));
    }
}
