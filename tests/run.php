<?php

declare(strict_types=1);

use WPSCache\Tests\Framework\TestCase;

// A concurrent run must never share the mock WP site or generated cache files.
$site = __DIR__ . '/.tmp/site-' . bin2hex(random_bytes(6));
define('ABSPATH', $site . '/');
require __DIR__ . '/bootstrap.php';
register_shutdown_function(static fn() => \WPSCache\Infrastructure\Filesystem\CacheDirectory::removeTree($site));
require __DIR__ . '/Framework/TestCase.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

$before = get_declared_classes();
$testFiles = [];
foreach (['Integration', 'Unit'] as $suite) {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__ . '/' . $suite, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($files as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
            $testFiles[] = $file->getPathname();
        }
    }
}
sort($testFiles, SORT_STRING);
foreach ($testFiles as $file) {
    require_once $file;
}

$filter = $argv[1] ?? '';
$tests = 0;
$failures = [];
foreach (array_diff(get_declared_classes(), $before) as $class) {
    if (!is_subclass_of($class, TestCase::class)) {
        continue;
    }
    $methods = get_class_methods($class);
    sort($methods, SORT_STRING);
    foreach ($methods as $method) {
        $name = $class . '::' . $method;
        if (!str_starts_with($method, 'test') || stripos($name, $filter) === false) {
            continue;
        }
        ++$tests;
        try {
            (new $class())->run($method);
            fwrite(STDOUT, '.');
        } catch (Throwable $exception) {
            fwrite(STDOUT, 'F');
            $failures[] = sprintf("%s\n  %s at %s:%d", $name, $exception->getMessage(), $exception->getFile(), $exception->getLine());
        }
    }
}
fwrite(STDOUT, PHP_EOL);
if ($tests === 0 || $failures !== []) {
    fwrite(STDERR, implode(PHP_EOL . PHP_EOL, $failures) . PHP_EOL);
    fwrite(STDERR, sprintf("%d tests, %d failures.\n", $tests, count($failures)));
    exit(1);
}
printf("%d tests passed.\n", $tests);
