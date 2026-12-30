<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$pluginDirectory = $root . '/WPS-Cache';
$entryFile = $pluginDirectory . '/wps-cache.php';
$readmeFile = $pluginDirectory . '/readme.txt';

$entry = file_get_contents($entryFile);
$readme = file_get_contents($readmeFile);
if (!is_string($entry) || !preg_match('/^\s*\* Version:\s*([^\s]+)/m', $entry, $headerMatch)) {
    fwrite(STDERR, "Could not read the plugin version.\n");
    exit(1);
}

$version = $headerMatch[1];
if (!preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version)) {
    fwrite(STDERR, "Invalid semantic version: {$version}\n");
    exit(1);
}
if (!is_string($readme) || !preg_match('/^Stable tag:\s*([^\s]+)/mi', $readme, $readmeMatch)) {
    fwrite(STDERR, "Could not read Stable tag from readme.txt.\n");
    exit(1);
}
if ($readmeMatch[1] !== $version) {
    fwrite(STDERR, "Version mismatch: plugin={$version}, readme={$readmeMatch[1]}.\n");
    exit(1);
}
if (!str_contains($entry, "define('WPSC_VERSION', '{$version}')")) {
    fwrite(STDERR, "WPSC_VERSION does not match the plugin header.\n");
    exit(1);
}

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($pluginDirectory, FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->isLink()) {
        continue;
    }

    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($pluginDirectory) + 1));
    if (
        str_starts_with($relative, 'cache/') ||
        str_starts_with($relative, 'vendor/') ||
        str_starts_with($relative, '.') ||
        str_contains($relative, '/.') ||
        str_ends_with($relative, '.log')
    ) {
        continue;
    }

    $files['WPS-Cache/' . $relative] = $file->getPathname();
}
ksort($files, SORT_STRING);

// Tests can build into their own scratch directory without replacing release artifacts.
$dist = $argv[1] ?? $root . '/dist';
if (!is_dir($dist) && !mkdir($dist, 0755, true) && !is_dir($dist)) {
    throw new RuntimeException("Could not create $dist.");
}
$zipFile = $dist . '/wps-cache-' . $version . '.zip';
$checksumFile = $dist . '/wps-cache-' . $version . '.sha256';
$temporary = $zipFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
$stream = fopen($temporary, 'xb');
if (!$stream) {
    throw new RuntimeException("Could not create $temporary.");
}

$hash = hash_init('sha256');
$write = static function (string $bytes) use ($stream, $hash): void {
    if (fwrite($stream, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Incomplete archive write.');
    }
    hash_update($hash, $bytes);
};

try {
    $centralDirectory = '';
    $offset = 0;
    $entries = 0;
    $utf8Flag = 0x0800;

    foreach ($files as $name => $source) {
        $data = file_get_contents($source);
        if (!is_string($data)) {
            throw new RuntimeException("Could not read {$source}.");
        }

        $size = strlen($data);
        $deflated = gzdeflate($data, 9);
        $method = is_string($deflated) && strlen($deflated) < $size ? 8 : 0;
        $payload = $method === 8 ? $deflated : $data;
        $compressedSize = strlen($payload);
        $crc = hexdec(hash('crc32b', $data));
        // LiteSpeed can reuse an old compressed asset after an unzip if its
        // mtime is unchanged. Keep builds reproducible with a content-derived
        // ZIP timestamp (UTC, 2000–2015) for static assets.
        $dosTime = 0;
        $dosDate = 33;
        if (str_starts_with($name, 'WPS-Cache/assets/')) {
            $stamp = 946684800 + ($crc % 500000000);
            $dosDate = (((int) gmdate('Y', $stamp) - 1980) << 9) | ((int) gmdate('n', $stamp) << 5) | (int) gmdate('j', $stamp);
            $dosTime = ((int) gmdate('G', $stamp) << 11) | ((int) gmdate('i', $stamp) << 5) | ((int) gmdate('s', $stamp) >> 1);
        }
        $nameLength = strlen($name);
        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            $utf8Flag,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $size,
            $nameLength,
            0,
        );
        $write($localHeader . $name);
        $write($payload);

        $centralDirectory .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            $utf8Flag,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compressedSize,
            $size,
            $nameLength,
            0,
            0,
            0,
            0,
            0,
            $offset,
        ) . $name;

        $offset += strlen($localHeader) + $nameLength + $compressedSize;
        $entries++;
    }

    $centralOffset = $offset;
    $write($centralDirectory);
    $write(pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        $entries,
        $entries,
        strlen($centralDirectory),
        $centralOffset,
        0,
    ));
    if (!fflush($stream) || !fclose($stream) || !rename($temporary, $zipFile)) {
        throw new RuntimeException("Could not publish $zipFile.");
    }
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
    if (is_file($temporary)) {
        unlink($temporary);
    }
}

$checksum = hash_final($hash);
$line = $checksum . '  ' . basename($zipFile) . "\n";
if (file_put_contents($checksumFile, $line, LOCK_EX) !== strlen($line)) {
    throw new RuntimeException("Could not write $checksumFile.");
}
printf("Built %s (%d files, %d bytes)\nSHA-256: %s\n", str_replace('\\', '/', $zipFile), $entries, filesize($zipFile), $checksum);
