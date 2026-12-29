<?php

declare(strict_types=1);

namespace WPSCache\Cache;

/** Case-insensitive literal and '*' matches used by URL and query policies. */
final class PatternSet
{
    /** @var array<string, true> */
    private array $exact = [];
    /** @var list<string> */
    private array $wildcards = [];

    public function __construct(mixed $patterns)
    {
        foreach (is_array($patterns) ? $patterns : [] as $pattern) {
            if (!is_string($pattern) || $pattern === '') {
                continue;
            }

            if (str_contains($pattern, '*')) {
                $this->wildcards[] = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/iD';
            } else {
                $this->exact[strtolower($pattern)] = true;
            }
        }
    }

    public function matches(string $value): bool
    {
        if (isset($this->exact[strtolower($value)])) {
            return true;
        }

        foreach ($this->wildcards as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }
}
