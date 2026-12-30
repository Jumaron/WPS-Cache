<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

use PhpToken;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\WriteAccess;

final readonly class WpConfigManager
{
    private const string INSERTED = ' /* WPS-Cache managed */';
    private const string RESTORE_FALSE = ' /* WPS-Cache restore false */';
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

    public function hasCacheFlag(): bool
    {
        $content = @file_get_contents($this->file);
        if (!is_string($content) || !class_exists(PhpToken::class)) {
            return false;
        }
        $previous = null;
        foreach (PhpToken::tokenize($content) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if (in_array($previous, [null, ';'], true) && $token->id === T_STRING && strcasecmp($token->text, 'define') === 0
                && preg_match(self::DEFINITION, $content, $match, offset: $token->pos)) {
                return strtolower($match[2]) === 'true';
            }
            $previous = $token->text;
        }
        return false;
    }

    public function restoreMissingCacheFlag(): bool
    {
        return $this->hasCacheFlag() || $this->update(true, true);
    }

    private function update(bool $enable, bool $missingOnly = false): bool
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
        $marker = null;
        $previous = null;
        foreach ($tokens as $token) {
            if ($token->id === T_COMMENT && in_array(' ' . $token->text, [self::INSERTED, self::RESTORE_FALSE], true)
                && substr($content, $token->pos - 2, 2) === "\n " && in_array($previous, [null, ';'], true)) {
                $marker ??= $token->pos - 1;
            }
            if ($token->isIgnorable()) {
                continue;
            }

            // Do not insert before strict_types, even after a license header or blank lines.
            if ($insert === null) {
                if ($token->id === T_DECLARE) {
                    $marker = null;
                    $declaring = true;
                }
                if ($declaring) {
                    $declaring = $token->text !== ';';
                    continue;
                }
                $insert = $token->pos;
            }

            if (($token->id === T_NAME_FULLY_QUALIFIED && strcasecmp($token->text, '\\define') === 0
                && preg_match('~^\\\\define\s*\(\s*([\'"])WP_CACHE\1~i', substr($content, $token->pos)))
                || ($previous === 'const' && $token->text === 'WP_CACHE')) {
                return false;
            }
            if ($token->id === T_STRING && strcasecmp($token->text, 'define') === 0
                && preg_match('~\Gdefine\s*\(\s*([\'"])WP_CACHE\1~i', $content, offset: $token->pos)) {
                if ($definition !== null || !in_array($previous, [null, ';'], true)
                    || !preg_match(self::DEFINITION, $content, $match, offset: $token->pos)) {
                    return false;
                }
                $definition = [$token->pos, strlen($match[0]), strtolower($match[2]) === 'true'];
            }
            $previous = $token->id === T_CONST ? 'const' : $token->text;
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $statement = "define('WP_CACHE', true);";
        if ($definition === null) {
            if (!$enable) {
                return true;
            }
            // A provider can remove just the define(), leaving our original
            // ownership marker and the site's restore-false policy in place.
            if ($marker !== null) {
                return AtomicFileWriter::replace($this->file, substr_replace($content, $statement, $marker, 0));
            }
            $statement .= self::INSERTED;
            $updated = $insert === null
                ? $content . $eol . $statement . $eol
                : substr_replace($content, $statement . $eol, $insert, 0);
        } else {
            [$offset, $length, $active] = $definition;
            if ($enable && ($active || $missingOnly)) {
                return true;
            }
            $tail = substr($content, $offset + $length);
            if ($enable) {
                $replacement = $statement . self::RESTORE_FALSE;
            } elseif (str_starts_with($tail, self::RESTORE_FALSE)) {
                $replacement = "define('WP_CACHE', false);";
                $length += strlen(self::RESTORE_FALSE);
            } elseif (str_starts_with($tail, self::INSERTED)) {
                $replacement = '';
                $length += strlen(self::INSERTED);
                if (str_starts_with($tail, self::INSERTED . $eol)) {
                    $length += strlen($eol);
                }
            } else {
                // Never remove a definition supplied by the site or another plugin.
                return true;
            }
            $updated = substr_replace($content, $replacement, $offset, $length);
        }
        return AtomicFileWriter::replace($this->file, $updated);
    }
}
