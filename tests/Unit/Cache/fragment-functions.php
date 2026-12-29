<?php

declare(strict_types=1);

namespace WPSCache\Cache\Fragment;

// Scope the clock and object-cache doubles to the fragment API.
function time(): int
{
    return 1800000000;
}

function wp_cache_get(string $key, string $group, bool $force, bool &$found): mixed
{
    $found = isset(\WPTestState::$transients[$group][$key]);
    return $found ? \WPTestState::$transients[$group][$key]['value'] : false;
}

function wp_cache_set(string $key, mixed $value, string $group, int $ttl): bool
{
    \WPTestState::$transients[$group][$key] = compact('value', 'ttl');
    return true;
}

function wp_cache_delete(string $key, string $group): bool
{
    unset(\WPTestState::$transients[$group][$key]);
    return true;
}
