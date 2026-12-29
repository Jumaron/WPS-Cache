<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Media\ImageProcessor;
use WPSCache\Optimization\Media\ImageVariants;
use WPSCache\Tests\Framework\TestCase;

final class ImageProcessorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = WP_CONTENT_DIR . '/uploads/images-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testProtectedBackupVerifiedBeforeRestoreAndCleanup(): void
    {
        $file = $this->directory . '/image.jpg';
        file_put_contents($file, 'initial');
        $processor = new ImageProcessor(new Settings());
        $processor->optimizeFile($file);
        $backup = $file . '.wps-original.php';
        $guarded = file_get_contents($backup);
        file_put_contents($backup, substr($guarded, 0, -1) . 'X');
        file_put_contents($file, 'current');
        $this->assertFalse($processor->restore($file));
        $this->assertSame('current', file_get_contents($file));
        $processor->deleteGeneratedFiles($file);
        $this->assertFileExists($backup);
        $this->assertFileExists($file);
        $this->assertFalse(file_exists($file . ImageVariants::STATE));
    }

    public function testLegacyGuardedBackupCanStillBeRestored(): void
    {
        $file = $this->directory . '/image.jpg';
        file_put_contents($file, 'current');
        file_put_contents($file . '.wps-original.php', "<?php exit; __halt_compiler(); ?>\nold");
        $processor = new ImageProcessor(new Settings());
        $this->assertTrue($processor->restore($file));
        $this->assertSame('old', file_get_contents($file));
        $processor->deleteGeneratedFiles($file);
        $this->assertFalse(file_exists($file . '.wps-original.php'));
        $this->assertSame('old', file_get_contents($file));
    }

    public function testExistingStateOrConcurrentWorkerCannotBeOverwritten(): void
    {
        $file = $this->directory . '/image.png';
        file_put_contents($file, 'untouched');
        $path = $file . ImageVariants::STATE;
        file_put_contents($path, '{"user":"settings"}');
        $processor = new ImageProcessor(new Settings());
        $this->assertFalse($processor->optimizeFile($file)['success']);
        $processor->deleteGeneratedFiles($file);
        $this->assertSame('{"user":"settings"}', file_get_contents($path));
        file_put_contents($path, '{"wpsc":1,"variants":[]}');
        $handle = fopen($path, 'r+b');
        try {
            $this->assertTrue(flock($handle, LOCK_EX));
            $this->assertFalse($processor->optimizeFile($file)['success']);
            $this->assertFalse(file_exists($file . '.wps-original.php'));
        } finally {
            fclose($handle);
        }
    }

    public function testUnchangedSourceSkipsExternalOptimizerAndStats(): void
    {
        $file = $this->directory . '/image.jpg';
        file_put_contents($file, 'initial');
        $calls = 0;
        add_filter('wpsc_optimize_image_file', static function ($value, $file) use (&$calls) {
            ++$calls;
            file_put_contents($file, 'done');
            return ['success' => true];
        }, 10, 2);
        $processor = new ImageProcessor(new Settings(['image_generate_webp' => false]));
        $this->assertSame(3, $processor->optimizeFile($file)['saved']);
        $this->assertSame(0, $processor->optimizeFile($file)['saved']);
        $this->assertSame(1, $calls);
        $this->assertSame(1, get_option('wpsc_image_stats')['processed']);
        file_put_contents($file, 'edit');
        $this->assertTrue($processor->optimizeFile($file)['success']);
        $this->assertSame(2, $calls);
        $this->assertTrue($processor->restore($file));
        $this->assertSame('initial', file_get_contents($file));
    }

    public function testOversizedOrAnimatedInputIsSkippedBeforeDecode(): void
    {
        $processor = new ImageProcessor(new Settings(['image_backup_originals' => false]));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $samples = [
            substr_replace($png, pack('NN', 90000, 90000), 16, 8),
            substr_replace($png, pack('N', 8) . 'acTL' . pack('NNN', 4, 0, 0), 33, 0),
        ];
        foreach ($samples as $index => $content) {
            $file = $this->directory . '/test-' . $index . '.png';
            file_put_contents($file, $content);
            $this->assertFalse($processor->optimizeFile($file)['success']);
            $this->assertSame($content, file_get_contents($file));
            $this->assertSame([], ImageVariants::generatedFiles($file));
        }
    }

    public function testRealGdVariantsPreserveSourceOwnershipAndFreshness(): void
    {
        if (!function_exists('imagewebp') || !function_exists('imagepng')) {
            return;
        }
        $source = imagecreatetruecolor(100, 54);
        imagealphablending($source, false);
        imagesavealpha($source, true);
        imagefill($source, 0, 0, imagecolorallocatealpha($source, 120, 45, 70, 127));
        $file = $this->directory . '/shared.png';
        imagepng($source, $file);
        $original = file_get_contents($file);
        file_put_contents($this->directory . '/shared.webp', 'unrelated upload');
        file_put_contents($file . '.avif', 'unrelated variant');
        $processor = new ImageProcessor(new Settings([
            'image_preserve_original_file' => true, 'image_generate_webp' => true,
            'image_generate_avif' => true, 'media_lqip' => true,
        ]));
        $result = $processor->optimizeFile($file);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame($original, file_get_contents($file));
        $this->assertFalse(file_exists($file . '.wps-original.php'));
        $variants = ['webp' => $file . '.webp', 'lqip' => $file . '.wps-lqip.jpg'];
        $this->assertSame($variants, ImageVariants::generatedFiles($file));
        $this->assertSame(32, getimagesize($variants['lqip'])[0]);
        $copy = imagecreatefromwebp($variants['webp']);
        $this->assertSame(127, imagecolorat($copy, 0, 0) >> 24);
        $this->assertSame($result['variants'], $processor->optimizeFile($file)['variants']);
        $this->assertSame(1, get_option('wpsc_image_stats')['processed']);
        file_put_contents($variants['webp'], 'different upload');
        clearstatcache();
        $this->assertSame(['lqip' => $variants['lqip']], ImageVariants::generatedFiles($file));
        file_put_contents($file, 'edited source');
        clearstatcache();
        $this->assertSame([], ImageVariants::generatedFiles($file));
        $processor->deleteGeneratedFiles($file);
        $this->assertFalse(file_exists($variants['lqip']));
        $this->assertSame('unrelated upload', file_get_contents($this->directory . '/shared.webp'));
        $this->assertSame('unrelated variant', file_get_contents($file . '.avif'));
        $this->assertSame('different upload', file_get_contents($variants['webp']));
        $this->assertSame('edited source', file_get_contents($file));
    }

    public function testRealGdResizesOnceAndRestoresOriginalWithVariants(): void
    {
        if (!function_exists('imagejpeg') || !function_exists('imagewebp')) {
            return;
        }
        $file = $this->directory . '/image.jpg';
        $source = imagecreatetruecolor(240, 160);
        imagefill($source, 0, 0, imagecolorallocate($source, 120, 45, 70));
        imagejpeg($source, $file, 95);
        $original = file_get_contents($file);
        $avif = function_exists('imageavif');
        $processor = new ImageProcessor(new Settings([
            'image_max_width' => 120, 'image_max_height' => 120, 'image_generate_webp' => true,
            'image_generate_avif' => $avif, 'media_lqip' => true,
        ]));
        $result = $processor->optimizeFile($file);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame([120, 80], array_slice(getimagesize($file), 0, 2));
        $this->assertSame([120, 80], array_slice(getimagesize($file . '.webp'), 0, 2));
        if ($avif) {
            $this->assertSame('image/avif', getimagesize($file . '.avif')['mime']);
        }
        $optimized = file_get_contents($file);
        $this->assertSame(0, $processor->optimizeFile($file)['saved']);
        $this->assertSame($optimized, file_get_contents($file));
        $this->assertSame(1, get_option('wpsc_image_stats')['processed']);
        $this->assertTrue($processor->restore($file));
        $this->assertSame($original, file_get_contents($file));
        $this->assertSame([], ImageVariants::generatedFiles($file));
        foreach ($result['variants'] as $variant) {
            $this->assertFalse(is_file($variant));
        }
        $this->assertSame([], glob($this->directory . '/.wpsc-*'));
    }

    public function testJpegExifOrientationAppliedBeforeGdEncoding(): void
    {
        if (!function_exists('imagejpeg') || !function_exists('exif_read_data')) {
            return;
        }
        $file = $this->directory . '/rotated.jpg';
        imagejpeg(imagecreatetruecolor(48, 24), $file);
        $jpeg = file_get_contents($file);
        $exif = "Exif\0\0II" . pack('vVvvvVvV', 42, 8, 1, 0x0112, 3, 1, 6, 0) . "\0\0";
        $original = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
        file_put_contents($file, $original);
        $this->assertSame(6, exif_read_data($file)['Orientation']);
        $processor = new ImageProcessor(new Settings(['image_generate_webp' => false]));
        $this->assertTrue($processor->optimizeFile($file)['success']);
        $this->assertSame([24, 48], array_slice(getimagesize($file), 0, 2));
        $this->assertTrue($processor->restore($file));
        $this->assertSame($original, file_get_contents($file));
    }
}
