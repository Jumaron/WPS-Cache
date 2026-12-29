<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Tests\Framework\TestCase;

final class AtomicFileWriterTest extends TestCase
{
    public function testCreatesAndReplacesACompleteVerifiedFile(): void
    {
        $directory = $this->temporaryDirectory('atomic-writer');
        $file = $directory . '/runtime.php';
        $this->assertTrue(AtomicFileWriter::replace($file, '<?php return 1;', 0600));
        $this->assertSame('<?php return 1;', file_get_contents($file));
        $this->assertTrue(AtomicFileWriter::replace($file, '<?php return 2;', 0600));
        $this->assertSame('<?php return 2;', file_get_contents($file));
    }

    public function testFailedPublishDoesNotRemoveDestinationOrLeaveTemporaryFiles(): void
    {
        $directory = $this->temporaryDirectory('failed-publish');
        mkdir($directory . '/occupied');
        $this->assertFalse(AtomicFileWriter::replace($directory . '/occupied', 'new'));
        $this->assertTrue(is_dir($directory . '/occupied'));
        $this->assertSame([], glob($directory . '/wpsc*'));
        $this->assertTrue(AtomicFileWriter::cache($directory . '/css/file.css', ''));
        $this->assertSame('', file_get_contents($directory . '/css/file.css'));
        $this->assertSame([], glob($directory . '/.wpsc-*.tmp'));
    }

    public function testCachePublicationPreservesBinaryBytesAndCleansUpSiblings(): void
    {
        $directory = $this->temporaryDirectory('binary-publication');
        $file = $directory . '/index.html.gz';
        foreach (["\0binary\n", str_repeat("\xff\0", 65536), ''] as $bytes) {
            $this->assertTrue(AtomicFileWriter::cache($file, $bytes));
            $this->assertSame($bytes, file_get_contents($file));
            $this->assertSame([], glob($directory . '/.wpsc-*.tmp'));
        }
    }
}
