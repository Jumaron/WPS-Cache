<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

final class JsMinifier extends AssetMinifier
{
    private const T_WHITESPACE = 0;
    private const T_COMMENT = 1;
    private const T_STRING = 2;
    private const T_REGEX = 3;
    private const T_OPERATOR = 4;
    private const T_WORD = 5;
    private const T_TEMPLATE = 6;
    private const TOKENIZER_MASK = " \t\n\r\v\f/\"'`{}()[],:;?^~.!<>=+-*%&|";

    // Dispatch constants for O(1) lookup
    private const D_WHITESPACE = 0;
    private const D_SLASH = 1;
    private const D_QUOTE = 2;
    private const D_TEMPLATE = 3;
    private const D_SINGLE_OP = 4;
    private const D_COMPLEX_OP = 5;

    // Map special characters to their handler types
    private const DISPATCH_MAP = [
        " " => self::D_WHITESPACE,
        "\t" => self::D_WHITESPACE,
        "\n" => self::D_WHITESPACE,
        "\r" => self::D_WHITESPACE,
        "\v" => self::D_WHITESPACE,
        "\f" => self::D_WHITESPACE,
        "/" => self::D_SLASH,
        '"' => self::D_QUOTE,
        "'" => self::D_QUOTE,
        "`" => self::D_TEMPLATE,
        // Single Char Operators
        "{" => self::D_SINGLE_OP,
        "}" => self::D_SINGLE_OP,
        "(" => self::D_SINGLE_OP,
        ")" => self::D_SINGLE_OP,
        "[" => self::D_SINGLE_OP,
        "]" => self::D_SINGLE_OP,
        "," => self::D_SINGLE_OP,
        ":" => self::D_SINGLE_OP,
        ";" => self::D_SINGLE_OP,
        "?" => self::D_SINGLE_OP,
        "^" => self::D_SINGLE_OP,
        "~" => self::D_SINGLE_OP,
        // Complex Operators Start
        "." => self::D_COMPLEX_OP,
        "!" => self::D_COMPLEX_OP,
        "<" => self::D_COMPLEX_OP,
        ">" => self::D_COMPLEX_OP,
        "=" => self::D_COMPLEX_OP,
        "+" => self::D_COMPLEX_OP,
        "-" => self::D_COMPLEX_OP,
        "*" => self::D_COMPLEX_OP,
        "%" => self::D_COMPLEX_OP,
        "&" => self::D_COMPLEX_OP,
        "|" => self::D_COMPLEX_OP,
    ];

    private const REGEX_START_KEYWORDS = [
        "case" => true,
        "else" => true,
        "return" => true,
        "throw" => true,
        "typeof" => true,
        "void" => true,
        "delete" => true,
        "do" => true,
        "await" => true,
        "yield" => true,
        "if" => true,
        "while" => true,
        "for" => true,
        "in" => true,
        "instanceof" => true,
        "new" => true,
        "export" => true,
    ];

    public function id(): string
    {
        return 'js';
    }

    protected function registerQueueHook(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'processScripts'], 100);
    }

    public function processScripts(): void
    {
        global $wp_scripts;
        $this->processQueue($wp_scripts);
    }

    protected function minify(string $js): string
    {
        $buffer = '';
        $previous = null;
        foreach ($this->tokenize($js) as $token) {
            if ($token['type'] === self::T_COMMENT && str_starts_with($token['value'], '/*!')) {
                $buffer .= $token['value'] . "\n";
                $previous = null;
                continue;
            }
            if ($token['type'] === self::T_WHITESPACE || $token['type'] === self::T_COMMENT) {
                // Leave automatic semicolon insertion to the JS parser, including
                // newline-sensitive return, yield and control-flow statements.
                if ($previous !== null && strpbrk($token['value'], "\n\r") !== false) {
                    $buffer .= "\n";
                    $previous = null;
                }
                continue;
            }
            if ($previous !== null && $this->needsSpace($previous, $token)) {
                $buffer .= ' ';
            }
            $buffer .= $token['value'];
            $previous = $token;
        }
        return $buffer !== '' ? $buffer : $js;
    }

    private function tokenize(string $js): \Generator
    {
        $len = strlen($js);
        $i = 0;
        $lastMeaningfulToken = null;

        while ($i < $len) {
            $char = $js[$i];
            $dispatch = self::DISPATCH_MAP[$char] ?? null;

            if ($dispatch !== null) {
                if ($dispatch === self::D_WHITESPACE) {
                    $start = $i;
                    $i += strspn($js, " \t\n\r\v\f", $i);
                    // Bound the search to this token, even in a one-line bundle.
                    $hasNewline = strcspn($js, "\n\r", $start, $i - $start) < $i - $start;
                    yield [
                        "type" => self::T_WHITESPACE,
                        "value" => $hasNewline ? "\n" : " ",
                    ];
                    continue;
                }
                if ($dispatch === self::D_SLASH) {
                    $next = $js[$i + 1] ?? "";
                    if ($next === "/" || $next === "*") {
                        $start = $i;
                        $i += 2;
                        if ($next === "/") {
                            $i += strcspn($js, "\n\r", $i);
                        } else {
                            $pos = strpos($js, "*/", $i);
                            if ($pos === false) {
                                $i = $len;
                            } else {
                                $i = $pos + 2;
                            }
                        }
                        yield [
                            "type" => self::T_COMMENT,
                            "value" => substr($js, $start, $i - $start),
                        ];
                        continue;
                    }
                    if ($this->isRegexStart($lastMeaningfulToken)) {
                        $start = $i;
                        $i++;
                        $inClass = false;
                        while ($i < $len) {
                            $len_chunk = strcspn(
                                $js,
                                $inClass ? "\\\n\r]" : "\\\n\r/[",
                                $i,
                            );
                            $i += $len_chunk;
                            if ($i >= $len) {
                                break;
                            }
                            $c = $js[$i];
                            if ($c === "\\") {
                                $i += 2;
                                continue;
                            }
                            if ($c === "[") {
                                $inClass = true;
                                $i++;
                                continue;
                            }
                            if ($c === "]") {
                                $inClass = false;
                                $i++;
                                continue;
                            }
                            if ($c === "/") {
                                $i++;
                                while ($i < $len && ctype_alpha($js[$i])) {
                                    $i++;
                                }
                                break;
                            }
                            break;
                        }
                        yield ($lastMeaningfulToken = [
                            "type" => self::T_REGEX,
                            "value" => substr($js, $start, $i - $start),
                        ]);
                        continue;
                    }
                    yield ($lastMeaningfulToken = [
                        "type" => self::T_OPERATOR,
                        "value" => "/",
                    ]);
                    $i++;
                    continue;
                }
                if ($dispatch === self::D_QUOTE) {
                    $start = $i++;
                    $mask = "\\\n\r" . $char;
                    while ($i < $len) {
                        $i += strcspn($js, $mask, $i);
                        if ($i >= $len) {
                            break;
                        }
                        $c = $js[$i];
                        if ($c === $char) {
                            $i++;
                            break;
                        }
                        if ($c === "\\") {
                            $i += 2;
                            continue;
                        }
                        break;
                    }
                    yield ($lastMeaningfulToken = [
                        "type" => self::T_STRING,
                        "value" => substr($js, $start, $i - $start),
                    ]);
                    continue;
                }
                if ($dispatch === self::D_TEMPLATE) {
                    $start = $i++;
                    $mask = "\\`";
                    while ($i < $len) {
                        $i += strcspn($js, $mask, $i);
                        if ($i >= $len) {
                            break;
                        }
                        if ($js[$i] === "`") {
                            $i++;
                            break;
                        }
                        $i += 2;
                    }
                    yield ($lastMeaningfulToken = [
                        "type" => self::T_TEMPLATE,
                        "value" => substr($js, $start, $i - $start),
                    ]);
                    continue;
                }
                if ($dispatch === self::D_SINGLE_OP) {
                    yield ($lastMeaningfulToken = [
                        "type" => self::T_OPERATOR,
                        "value" => $char,
                    ]);
                    $i++;
                    continue;
                }
                $start = $i;
                $i += strspn($js, ".!<>=+-*%&|", $i);
                yield ($lastMeaningfulToken = [
                    "type" => self::T_OPERATOR,
                    "value" => substr($js, $start, $i - $start),
                ]);
                continue;
            }

            // T_WORD (Fallback)
            $start = $i;
            while ($i < $len) {
                $i += strcspn($js, self::TOKENIZER_MASK, $i);
                if ($i >= $len) {
                    break;
                }
                if ($js[$i] === ".") {
                    if (
                        $i > $start &&
                        ctype_digit($js[$i - 1]) &&
                        isset($js[$i + 1]) &&
                        ctype_digit($js[$i + 1])
                    ) {
                        $i++;
                        continue;
                    }
                }
                break;
            }
            $isProp =
                $lastMeaningfulToken !== null &&
                $lastMeaningfulToken["type"] === self::T_OPERATOR &&
                $lastMeaningfulToken["value"] === ".";
            yield ($lastMeaningfulToken = [
                "type" => self::T_WORD,
                "value" => substr($js, $start, $i - $start),
                "is_property" => $isProp,
            ]);
        }
    }

    private function isRegexStart(?array $last): bool
    {
        if ($last === null) {
            return true;
        }
        if ($last["value"] === ")" || $last["value"] === "]") {
            return false;
        }
        if ($last["type"] === self::T_OPERATOR) {
            return $last["value"] !== "++" && $last["value"] !== "--";
        }
        if ($last["type"] !== self::T_WORD || !empty($last["is_property"])) {
            return false;
        }
        return isset(self::REGEX_START_KEYWORDS[$last["value"]]);
    }

    private function needsSpace(array $p, array $c): bool
    {
        if (($p["type"] === self::T_WORD || $p["type"] === self::T_REGEX) && $c["type"] === self::T_WORD) {
            return true;
        }
        if (
            $p["type"] === self::T_WORD &&
            is_numeric($p["value"][0]) &&
            $c["value"] === "."
        ) {
            return true;
        }
        if ($p['value'] === '/' && str_starts_with($c['value'], '/')) {
            return true;
        }
        return ($p['value'] === '+' && str_starts_with($c['value'], '+'))
            || ($p['value'] === '-' && str_starts_with($c['value'], '-'));
    }
}
