<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Filesystem;

final readonly class CacheDirectory
{
    /** Rules written by releases before 0.1.1. Only this exact file is removed. */
    private const LEGACY_ACCESS_RULES = <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order Deny,Allow
    Deny from all
</IfModule>
<FilesMatch "\.(css|js|html|xml|txt|map|woff|woff2|ttf|otf|eot|svg|webp|png|jpg|jpeg|gif|avif)(\.gz|\.br)?$">
    <IfModule mod_authz_core.c>
        Require all granted
    </IfModule>
    <IfModule !mod_authz_core.c>
        Allow from all
    </IfModule>
</FilesMatch>
HTACCESS;

    private string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\') . '/';
    }

    public function prepare(): bool
    {
        foreach (['', 'html', 'css', 'js', 'fonts'] as $name) {
            if (!self::ensure($this->root . $name)) {
                return false;
            }
        }
        return $this->removeLegacyHtaccess();
    }

    public static function ensure(string $directory): bool
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return false;
        }
        $index = rtrim($directory, '/\\') . '/index.php';
        if (is_file($index)) {
            return WriteAccess::allows($directory);
        }
        $handle = @fopen($index, 'xb');
        if ($handle === false) {
            return is_file($index) && WriteAccess::allows($directory);
        }
        $written = fwrite($handle, '<?php // Silence is golden');
        fclose($handle);
        return $written !== false;
    }

    /** Delete generated files only. A symlink at the root must never be traversed. */
    public static function removeTree(string $directory): void
    {
        $root = rtrim($directory, '/\\');
        if ($root === '' || is_link($root) || !is_dir($root) || realpath($root) === realpath(dirname($root))) {
            return;
        }

        try {
            $files = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        } catch (\UnexpectedValueException) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            $files,
            \RecursiveIteratorIterator::CHILD_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($entries as $entry) {
            if (!$entry->isLink() && $entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($root);
    }

    private function removeLegacyHtaccess(): bool
    {
        $file = $this->root . '.htaccess';
        if (!is_file($file)) {
            return true;
        }

        $content = file_get_contents($file);
        if (!is_string($content) || $this->normalize($content) !== $this->normalize(self::LEGACY_ACCESS_RULES)) {
            return true;
        }

        return @unlink($file) || !is_file($file);
    }

    private function normalize(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", trim($content));
    }
}
