<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Admin\Settings\SettingsValidator;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Optimization\Html\FrontendOptimizer;
use WPSCache\Optimization\Media\AdaptiveImageService;
use WPSCache\Support\AbstractFilesystemModule;
use WPSCache\Tests\Framework\TestCase;

final class RuntimeFallbackTest extends TestCase
{
    public function testRemovingBothReadersPreservesForeignObjectCache(): void
    {
        $root = $this->temporaryDirectory('owner');
        $files = new DropInManager(WPSC_PLUGIN_DIR . 'includes', $root);
        $foreign = "<?php\n// Existing service\n";
        file_put_contents($root . '/object-cache.php', $foreign);
        $this->assertTrue($files->installAdvancedCache());
        $files->removeAllOwned();
        $this->assertFalse(file_exists($root . '/advanced-cache.php'));
        $this->assertSame($foreign, file_get_contents($root . '/object-cache.php'));
    }

    public function testImageOptionsRequireInstalledCodecs(): void
    {
        if (extension_loaded('imagick')) {
            return;
        }
        \WPTestState::$options[Settings::OPTION] = ['image_generate_avif' => false, 'image_generate_webp' => false];
        $saved = (new SettingsValidator())->sanitizeSettings([
            'image_adaptive_delivery' => true, 'image_generate_webp' => true, 'image_generate_avif' => true,
        ]);
        $this->assertSame(extension_loaded('gd'), $saved['image_adaptive_delivery']);
        $this->assertSame(function_exists('imagewebp'), $saved['image_generate_webp']);
        $this->assertSame(function_exists('imageavif'), $saved['image_generate_avif']);
    }

    public function testGdAdaptiveImageUsesRequestedWidthAndPreservesAspectRatio(): void
    {
        if (!extension_loaded('gd') || extension_loaded('imagick')) {
            return;
        }
        $root = $this->temporaryDirectory('adaptive-gd');
        $source = $root . '/source.png';
        imagepng(imagecreatetruecolor(300, 180), $source);
        $image = (new AdaptiveImageService([], $root))->generate($source, 100, 82, 'png');
        $this->assertTrue(is_string($image));
        $this->assertSame([100, 60], array_slice(getimagesize($image), 0, 2));
    }

    public function testFrontendBuildsResourceHintsFromSettings(): void
    {
        $pipeline = FrontendOptimizer::fromSettings(new Settings(['dns_prefetch_urls' => ['https://static.example.test']]));
        $html = $pipeline->process('<!doctype html><html><head></head><body>Text</body></html>');
        $this->assertContains('dns-prefetch', $html);
        $this->assertContains('static.example.test', $html);
    }

    public function testFilesystemDiagnosticsIncludeMessageAndCause(): void
    {
        $log = $this->temporaryDirectory('module-log') . '/errors.log';
        $original = ini_set('error_log', $log);
        try {
            (new FilesystemProbe([]))->report();
            $this->assertContains('Saving failed [Exception: Read-only storage]', file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $original);
        }
    }
}

final class FilesystemProbe extends AbstractFilesystemModule
{
    public function report(): void
    {
        $this->logError('Saving failed', new \RuntimeException('Read-only storage'));
    }
}
