<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class ImageOptimizerBackupTest extends TestCase
{
    public function testBackupIsPhpGuardedAndRestoresExactBytes(): void
    {
        $directory = WP_CONTENT_DIR . '/uploads/wpsc-test-' . bin2hex(random_bytes(4));
        mkdir($directory, 0755, true);
        $file = $directory . '/photo.jpg';
        file_put_contents($file, "original-image-bytes\0\1");
        $optimizer = new ImageOptimizer(new Settings(['image_backup_originals' => true]));

        $optimizer->optimizeFile($file);
        $backup = $file . '.wps-original.php';
        $this->assertFileExists($backup);
        $this->assertContains('<?php exit; __halt_compiler(); ?>', (string) file_get_contents($backup));

        file_put_contents($file, 'changed');
        $this->assertTrue($optimizer->restore($file));
        $this->assertSame("original-image-bytes\0\1", file_get_contents($file));
        $this->removeDirectory($directory);
    }

    public function testBackgroundQueueCanBeResetAndRescheduled(): void
    {
        \WPTestState::$options['wpsc_image_background_cursor'] = -1;
        $optimizer = new ImageOptimizer(new Settings(['image_background_optimization' => true]));
        $optimizer->boot();
        $this->assertFalse(isset(\WPTestState::$scheduled[ImageOptimizer::BACKGROUND_HOOK]));

        $optimizer->updateBackgroundSchedule(['image_background_optimization' => false]);
        $this->assertSame(0, \WPTestState::$options['wpsc_image_background_cursor']);
        $optimizer->updateBackgroundSchedule(['image_background_optimization' => true]);
        $this->assertTrue(isset(\WPTestState::$scheduled[ImageOptimizer::BACKGROUND_HOOK]));
    }

    public function testInvalidBackupCannotReplaceOriginal(): void
    {
        $directory = WP_CONTENT_DIR . '/uploads/wpsc-test-' . bin2hex(random_bytes(4));
        mkdir($directory, 0755, true);
        try {
            $file = $directory . '/photo.jpg';
            file_put_contents($file, 'intact');
            file_put_contents($file . '.wps-original.php', str_repeat('invalid', 12));
            $optimizer = new ImageOptimizer(new Settings());
            $this->assertFalse($optimizer->restore($file));
            $this->assertSame('intact', file_get_contents($file));
            $this->assertFalse($optimizer->optimizeFile($file)['success']);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testBackgroundQueueMigratesAnOffsetOnceAndContinuesAfterDeletedRows(): void
    {
        global $wpdb;
        $wpdb->batchIds = [[17, 26, 34], [34, 41]];
        update_option('wpsc_image_background_cursor', 10);
        $optimizer = new ImageOptimizer(new Settings(['image_background_optimization' => true, 'image_background_batch_size' => 2]));
        $optimizer->optimizeBackgroundBatch();
        $this->assertSame(['after' => 26], get_option('wpsc_image_background_cursor'));
        $this->assertContains('LIMIT 3 OFFSET 10', $wpdb->queries[0]);
        $optimizer->optimizeBackgroundBatch();
        $this->assertSame(-1, get_option('wpsc_image_background_cursor'));
        $this->assertContains('ID > 26', $wpdb->queries[1]);
        $this->assertFalse(str_contains($wpdb->queries[1], 'OFFSET'));
    }

    public function testAttachmentAndSubsizeMetadataMatchOptimizedFiles(): void
    {
        $directory = wp_get_upload_dir()['basedir'] . '/metadata-' . bin2hex(random_bytes(4));
        mkdir($directory, 0755, true);
        try {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
            file_put_contents($directory . '/image.png', $png);
            file_put_contents($directory . '/thumb.png', $png);
            \WPTestState::$attachmentFiles[17] = $directory . '/image.png';
            $optimizer = new ImageOptimizer(new Settings(['image_backup_originals' => false, 'image_generate_webp' => false]));
            $stale = ['width' => 999, 'height' => 999, 'filesize' => 999];
            wp_update_attachment_metadata(17, $stale);
            $optimizer->refreshAttachment(17, $directory . '/image.png');
            $this->assertSame(['width' => 1, 'height' => 1, 'filesize' => strlen($png)], wp_get_attachment_metadata(17));
            $result = $optimizer->optimizeAttachment($stale + ['sizes' => [
                'thumbnail' => $stale + ['file' => 'thumb.png'],
            ]], 17);
            foreach (['image.png' => $result, 'thumb.png' => $result['sizes']['thumbnail']] as $file => $metadata) {
                $this->assertSame(1, $metadata['width']);
                $this->assertSame(1, $metadata['height']);
                $this->assertSame(filesize($directory . '/' . $file), $metadata['filesize']);
            }
        } finally {
            $this->removeDirectory($directory);
        }
    }
}
