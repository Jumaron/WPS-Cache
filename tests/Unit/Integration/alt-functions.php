<?php

declare(strict_types=1);

namespace WPSCache\Integration\Media;

function metadata_exists(string $type, int $id, string $key): bool
{
    return array_key_exists($key, \WPTestState::$postMeta[$id] ?? []);
}

function wp_slash(string $text): string
{
    return addslashes($text);
}

function add_post_meta(int $id, string $key, string $text, bool $unique): int|false
{
    if ($unique && metadata_exists('post', $id, $key)) {
        return false;
    }
    \WPTestState::$postMeta[$id][$key] = stripslashes($text);
    return 1;
}
