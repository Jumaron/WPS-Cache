<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

/** Detection describes ownership only. An active plugin may have no live connection. */
enum ObjectCacheConflict: string
{
    case RedisPlugin = 'The Redis Object Cache plugin is active.';
    case ObjectCachePro = 'Object Cache Pro is active.';
    case LiteSpeed = 'LiteSpeed Cache has object caching enabled.';
    case W3Total = 'W3 Total Cache has object caching enabled.';
    case RedisDropIn = 'The Redis Object Cache drop-in is installed.';
    case ForeignDropIn = 'Another plugin owns object-cache.php, or your host manages the file.';
    case ExternalRuntime = 'WordPress is using an external object cache.';

    public function message(): string
    {
        return $this->value . ' WPS Cache has locked its Redis and Memcached settings to prevent a conflict.';
    }
}
