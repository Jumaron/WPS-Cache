<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

use PhpToken;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\WriteAccess;

final readonly class WpConfigManager
{
    private const string DEFINITION = '~\Gdefine\s*\(\s*([\'"])WP_CACHE\1\s*,\s*(true|false)\s*\)[ \t]*;~i';

    public function __construct(private string $file)
    {
    }

    public static function path(): string
    {
        $local = ABSPATH . 'wp-config.php';
        $parent = dirname(rtrim(ABSPATH, '/\\'));
        return is_file($local) || is_file($parent . '/wp-settings.php') ? $local : $parent . '/wp-config.php';
    }

    public function enableCache(): bool
    {
        return $this->update(true);
    }

    public function disableCache(): bool
    {
        return $this->update(false);
    }

    public function isWritable(): bool
    {
        return is_file($this->file) && WriteAccess::canReplace($this->file);
    }

    private function update(bool $enable): bool
    {
        if (!$this->isWritable()) {
            return false;
        }
        $content = @file_get_contents($this->file);
        if (!is_string($content) || !str_starts_with($content, '<?php')) {
            return false;
        }

        if (!class_exists(PhpToken::class)) {
            return false;
        }

        $tokens = PhpToken::tokenize($content);
        $declaring = false;
        $insert = null;
        $definition = null;
        $previous = null;
        foreach ($tokens as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            // Do not insert before strict_types, even after a license header or blank lines.
            if ($insert === null) {
                if ($token->id === T_DECLARE) {
                    $declaring = true;
                }
                if ($declaring) {
                    $declaring = $token->text !== ';';
                    continue;
                }
                $insert = $token->pos;
            }

            if ($token->id === T_STRING && strcasecmp($token->text, 'define') === 0
                && preg_match('~\Gdefine\s*\(\s*([\'"])WP_CACHE\1~i', $content, offset: $token->pos)) {
                if ($definition !== null || !in_array($previous, [null, ';'], true)
                    || !preg_match(self::DEFINITION, $content, $match, offset: $token->pos)) {
                    return false;
                }
                $definition = [$token->pos, strlen($match[0]), strtolower($match[2]) === 'true'];
            }
            $previous = $token->text;
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $statement = "define('WP_CACHE', true);";
        if ($definition === null) {
            if (!$enable) {
                return true;
            }
            $updated = $insert === null
                ? $content . $eol . $statement . $eol
                : substr_replace($content, $statement . $eol, $insert, 0);
        } else {
            [$offset, $length, $active] = $definition;
            if ($enable && $active) {
                return true;
            }
            $updated = substr_replace($content, $enable ? $statement : '', $offset, $length);
        }
        return AtomicFileWriter::replace($this->file, $updated);
    }
}
