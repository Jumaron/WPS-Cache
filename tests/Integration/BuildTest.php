<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class BuildTest extends TestCase
{
    public function testBuildCreatesAValidDeterministicVersionedArchive(): void
    {
        $dist = $this->temporaryDirectory('build');
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/tools/build.php', $dist];
        $this->runPhp($command);
        $name = $dist . '/wps-cache-' . WPSC_VERSION;
        $zip = $name . '.zip';
        $this->assertFileExists($zip);
        $this->assertFileExists($name . '.sha256');
        $firstHash = hash_file('sha256', $zip);
        $this->assertSame($firstHash . '  ' . basename($zip), trim(file_get_contents($name . '.sha256')));
        $contents = file_get_contents($zip);
        foreach (['wps-cache.php', 'autoload.php', 'src/Bootstrap/Application.php', 'includes/advanced-cache-template.php'] as $entry) {
            $this->assertContains('WPS-Cache/' . $entry, $contents);
        }
        $this->assertFalse(str_contains($contents, 'WPS-Cache/vendor/'));
        $this->runPhp($command);
        $this->assertSame($firstHash, hash_file('sha256', $zip));
    }
}
