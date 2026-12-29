<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

final class JsMinifier extends AssetMinifier
{
    private const WHITESPACE = " \t\n\r\v\f";
    private const SPECIAL = self::WHITESPACE . "/\"'\x60";

    /** Scan complete literals so that comment markers inside them remain data. */
    private const LITERAL = <<<'REGEX'
~
    \G (?:
        "(?: [^"\\\r\n]++ | \\(?:\r\n|.) )*+"
        | '(?: [^'\\\r\n]++ | \\(?:\r\n|.) )*+'
        | \x60 (?: [^\x60\\$]++ | \$(?!\{) | \\. )*+ \x60
        | /(?: [^/\\[\r\n]++ | \\. | \[(?: [^\]\\\r\n]++ | \\. )*+\] )++/[a-z]*+
    )
~sx
REGEX;

    public function id(): string
    {
        return 'js';
    }

    protected function registerQueueHook(): void
    {
        add_action('wp_enqueue_scripts', function (): void {
            add_filter('script_loader_src', function (mixed $source, string $handle): mixed {
                global $wp_scripts;
                return $this->optimizedSource($wp_scripts, $source, $handle);
            }, 9, 2);
        }, 100);
    }

    public function processScripts(): void
    {
        global $wp_scripts;
        $this->processQueue($wp_scripts);
    }

    /** Relative module imports, source maps and currentScript depend on the original URL. */
    public static function canMove(string $contents): bool
    {
        return preg_match('~\b(?:import|export|currentScript)\b|sourceMappingURL\s*=|^#!~', $contents) === 0;
    }

    protected function minify(string $js): string
    {
        if (str_contains($js, "\u{2028}") || str_contains($js, "\u{2029}") || str_contains($js, '<!--')
            || str_contains($js, '-->') || str_starts_with($js, '#!')) {
            return $js;
        }
        $length = strlen($js);
        $buffer = '';
        $gap = false;
        $line = false;
        $afterRegex = false;
        $last = '';
        for ($i = 0; $i < $length;) {
            $start = $i;
            $char = $js[$i];
            $next = $js[$i + 1] ?? '';
            if (str_contains(self::WHITESPACE, $char)) {
                $i += strspn($js, self::WHITESPACE, $i);
                $line = $line || strcspn($js, "\r\n", $start, $i - $start) < $i - $start;
                $gap = true;
                continue;
            }
            if ($char === '/' && ($next === '/' || $next === '*')) {
                if ($next === '/') {
                    $i += strcspn($js, "\n\r", $i);
                } else {
                    $end = strpos($js, '*/', $i + 2);
                    if ($end === false) {
                        return $js;
                    }
                    $i = $end + 2;
                }
                $comment = substr($js, $start, $i - $start);
                if (($comment[2] ?? '') === '!' || preg_match('/@(?:license|preserve)\b/i', $comment)) {
                    // Inserting a newline after an inline license can change a return statement.
                    $buffer .= ($line ? "\n" : ($last === '/' ? ' ' : '')) . $comment;
                    $line = false;
                } else {
                    $line = $line || strpbrk($comment, "\r\n") !== false;
                }
                $gap = true;
                continue;
            }
            if ($line && $buffer !== '') {
                $buffer .= "\n";
            } elseif ($gap && $last !== '' && ($afterRegex || $this->needsSpace($last, $char))) {
                $buffer .= ' ';
            }
            $regex = false;
            if ($char === '/') {
                $regex = !$afterRegex ? $this->isRegexStart($last, $buffer) : false;
                if ($regex === null) {
                    return $js;
                }
                if (!$regex) {
                    $buffer .= '/';
                    $last = '/';
                    $gap = $line = $afterRegex = false;
                    ++$i;
                    continue;
                }
            }
            if (str_contains("/\"'\x60", $char)) {
                // Template substitutions can nest arbitrary JavaScript. Keep ambiguous files intact.
                if (preg_match(self::LITERAL, $js, $match, 0, $i) !== 1) {
                    return $js;
                }
                $i += strlen($match[0]);
                $buffer .= $match[0];
            } else {
                $i += strcspn($js, self::SPECIAL, $i);
                $buffer .= substr($js, $start, $i - $start);
            }
            $last = $js[$i - 1];
            $afterRegex = $regex;
            $gap = $line = false;
        }
        return $buffer !== '' && !str_contains($buffer, '<!--') && !str_contains($buffer, '-->') ? $buffer : $js;
    }

    /** An unclassified slash after control flow, a block or a postfix operator is ambiguous. */
    private function isRegexStart(string $last, string $buffer): ?bool
    {
        if (($last !== '' && str_contains(')}+-', $last)) || str_ends_with($buffer, '*/')) {
            return null;
        }
        if ($last === '' || str_contains('=([,;:!?&|^*/%<>~{', $last)) {
            return true;
        }
        return preg_match('/(?:^|[^.$\w])(?:return|throw|case|typeof|void|delete|do|else|await|yield|in|of|instanceof|new)\s*$/D', substr($buffer, -32)) === 1;
    }

    private function needsSpace(string $last, string $next): bool
    {
        if ($last === '/' && ($next === '/' || $next === '*')) {
            return true;
        }
        if (($last === '+' || $last === '-') && $last === $next) {
            return true;
        }
        // Keep word boundaries and the space in numeric member access such as 1 .toString().
        $separators = '{}()[],:;?^~!<>=+-*/%&|';
        return !str_contains($separators, $last) && !str_contains($separators, $next);
    }
}
