<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$files = [];
foreach (['WPS-Cache', 'tests', 'tools'] as $directory) {
    $iterator = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !$file->isLink() && !str_starts_with($file->getFilename(), '.'),
    );
    foreach (new RecursiveIteratorIterator($iterator) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

sort($files, SORT_STRING);
$failed = false;
// PHP 8.3 can lint multiple files in a single process. Bound command length on Windows.
foreach (array_chunk($files, 40) as $chunk) {
    $process = proc_open([PHP_BINARY, '-l', ...$chunk], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start PHP lint.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
        $failed = true;
        fwrite(STDERR, preg_replace('/^No syntax errors detected in .*\R?/m', '', $output));
    }
}

if ($failed) {
    exit(1);
}
printf("Linted %d PHP files successfully.\n", count($files));
