<?php

/**
 * WPS-Cache Memcached Object Cache Backend
 *
 * Namespace generations provide selective, shared-server-safe invalidation.
 * Values are signed before unserialization to reject tampered cache payloads.
 *
 * @package WPSCache
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

$wpscObjectConfig = WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php';
$GLOBALS['wpsc_memcached_config'] = is_file($wpscObjectConfig) ? @include $wpscObjectConfig : [];
unset($wpscObjectConfig);

if (!function_exists('wp_cache_init')) {
    function wp_cache_supports(string $feature): bool
    {
        return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group'], true);
    }

    function wp_cache_init(): void
    {
        global $wp_object_cache;
        if (!($wp_object_cache instanceof WP_Object_Cache)) {
            $wp_object_cache = new WP_Object_Cache();
        }
    }

    function wp_cache_add(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->add($key, $value, $group, $expiration);
    }

    function wp_cache_replace(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->replace($key, $value, $group, $expiration);
    }

    function wp_cache_set(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->set($key, $value, $group, $expiration);
    }

    function wp_cache_get(string|int $key, string $group = '', bool $force = false, ?bool &$found = null): mixed
    {
        global $wp_object_cache;
        return $wp_object_cache->get($key, $group, $force, $found);
    }

    function wp_cache_delete(string|int $key, string $group = ''): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->delete($key, $group);
    }

    function wp_cache_flush(): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->flush();
    }

    function wp_cache_flush_runtime(): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->flushRuntime();
    }

    function wp_cache_flush_group(string $group): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->flushGroup($group);
    }

    function wp_cache_get_multiple(array $keys, string $group = '', bool $force = false): array
    {
        global $wp_object_cache;
        return $wp_object_cache->getMultiple($keys, $group, $force);
    }

    function wp_cache_set_multiple(array $data, string $group = '', int $expire = 0): array
    {
        global $wp_object_cache;
        return $wp_object_cache->setMultiple($data, $group, $expire);
    }

    function wp_cache_add_multiple(array $data, string $group = '', int $expire = 0): array
    {
        global $wp_object_cache;
        return $wp_object_cache->addMultiple($data, $group, $expire);
    }

    function wp_cache_delete_multiple(array $keys, string $group = ''): array
    {
        global $wp_object_cache;
        return $wp_object_cache->deleteMultiple($keys, $group);
    }

    function wp_cache_incr(string|int $key, int $offset = 1, string $group = ''): int|false
    {
        global $wp_object_cache;
        return $wp_object_cache->increment($key, $offset, $group);
    }

    function wp_cache_decr(string|int $key, int $offset = 1, string $group = ''): int|false
    {
        global $wp_object_cache;
        return $wp_object_cache->decrement($key, $offset, $group);
    }

    function wp_cache_switch_to_blog(int $blogId): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->switchToBlog($blogId);
    }

    function wp_cache_add_global_groups(string|array $groups): void
    {
        global $wp_object_cache;
        $wp_object_cache->addGlobalGroups($groups);
    }

    function wp_cache_add_non_persistent_groups(string|array $groups): void
    {
        global $wp_object_cache;
        $wp_object_cache->addNonPersistentGroups($groups);
    }

    function wp_cache_close(): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->close();
    }

    final class WP_Object_Cache
    {
        public const string WPSC_BACKEND = 'memcached';

        private ?Memcached $client = null;
        private array $cache = [];
        private array $globalGroups = [];
        private array $nonPersistentGroups = [];
        private array $groupPrefixes = [];
        private string $prefix;
        private string $blogPrefix;
        private string $salt;
        private int $namespaceVersion = 1;

        public function __construct()
        {
            global $blog_id, $table_prefix;

            $config = $GLOBALS['wpsc_memcached_config'] ?? [];
            $config = is_array($config) ? $config : [];
            $this->blogPrefix = is_multisite() ? (string) ($blog_id ?? 1) : (string) ($table_prefix ?? 'wp_');
            $this->salt = match (true) {
                defined('WP_CACHE_KEY_SALT') => (string) WP_CACHE_KEY_SALT,
                defined('AUTH_KEY') => (string) AUTH_KEY,
                default => hash('sha256', (string) (defined('DB_NAME') ? DB_NAME : 'wps-cache')),
            };
            $this->prefix = (string) ($config['memcached_prefix'] ?? 'wpsc:') . substr(hash('sha256', $this->salt), 0, 16) . ':';
            $this->addGlobalGroups([
                'blog-details', 'blog-id-cache', 'blog-lookup', 'global-posts', 'networks', 'rss',
                'sites', 'site-details', 'site-lookup', 'site-options', 'site-transient', 'users',
                'useremail', 'userlogins', 'usermeta', 'user_meta', 'userslugs',
            ]);

            if (!class_exists('Memcached')) {
                return;
            }

            try {
                $persistentId = (string) ($config['memcached_persistent_id'] ?? 'wps-cache');
                $client = $persistentId === '' ? new Memcached() : new Memcached($persistentId);
                $client->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
                if ($client->getServerList() === []) {
                    $client->addServer((string) ($config['memcached_host'] ?? '127.0.0.1'), (int) ($config['memcached_port'] ?? 11211));
                }
                $this->client = $client;
                $this->namespaceVersion = $this->version($this->prefix . 'namespace-version');
            } catch (Throwable) {
                $this->client = null;
            }
        }

        public function add(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
        {
            if (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()) {
                return false;
            }
            return $this->store('add', $key, $value, $group, $expiration);
        }

        public function replace(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
        {
            return $this->store('replace', $key, $value, $group, $expiration);
        }

        public function set(string|int $key, mixed $value, string $group = '', int $expiration = 0): bool
        {
            return $this->store('set', $key, $value, $group, $expiration);
        }

        private function store(string $method, string|int $key, mixed $value, string $group, int $expiration): bool
        {
            $group = $this->group($group);
            if ($this->persistent($group)) {
                if (!$this->client->{$method}($this->key($key, $group), $this->encode($value), $this->expiration($expiration))) {
                    return false;
                }
            } else {
                $exists = array_key_exists($key, $this->cache[$group] ?? []);
                if (($method === 'add' && $exists) || ($method === 'replace' && !$exists)) {
                    return false;
                }
            }

            $this->cache[$group][$key] = $this->copy($value);
            return true;
        }

        public function get(string|int $key, string $group = '', bool $force = false, ?bool &$found = null): mixed
        {
            $group = $this->group($group);
            $remote = $this->persistent($group);
            if ((!$force || !$remote) && array_key_exists($key, $this->cache[$group] ?? [])) {
                $found = true;
                return $this->copy($this->cache[$group][$key]);
            }

            $found = false;
            if (!$remote) {
                return false;
            }
            return $this->load($key, $group, $this->client->get($this->key($key, $group)), $found);
        }

        public function delete(string|int $key, string $group = ''): bool
        {
            $group = $this->group($group);
            unset($this->cache[$group][$key]);
            return !$this->persistent($group) || $this->client->delete($this->key($key, $group))
                || $this->client->getResultCode() === Memcached::RES_NOTFOUND;
        }

        public function flush(): bool
        {
            $this->cache = $this->groupPrefixes = [];
            if ($this->client === null) {
                return true;
            }

            $next = $this->client->increment($this->prefix . 'namespace-version', 1, $this->namespaceVersion + 1);
            if ($next === false) {
                return false;
            }
            $this->namespaceVersion = (int) $next;
            return true;
        }

        public function flushRuntime(): bool
        {
            $this->cache = [];
            return true;
        }

        public function flushGroup(string $group): bool
        {
            $group = $this->group($group);
            unset($this->cache[$group], $this->groupPrefixes[$group]);
            if (!$this->persistent($group)) {
                return true;
            }

            $hash = hash('sha256', $group);
            $next = $this->client->increment($this->prefix . 'group-version:' . $hash, 1, 2);
            if ($next === false) {
                return false;
            }
            $this->groupPrefixes[$group] = $this->prefix . $this->namespaceVersion . ':' . $hash . ':' . $next . ':';
            return true;
        }

        public function getMultiple(array $keys, string $group = '', bool $force = false): array
        {
            $group = $this->group($group);
            $remote = $this->persistent($group);
            $result = array_fill_keys($keys, false);
            $missing = [];
            foreach ($result as $key => $_) {
                if ((!$force || !$remote) && array_key_exists($key, $this->cache[$group] ?? [])) {
                    $result[$key] = $this->copy($this->cache[$group][$key]);
                } elseif ($remote) {
                    $missing[$key] = $this->key($key, $group);
                }
            }

            if ($missing !== []) {
                $values = $this->client->getMulti(array_values($missing));
                foreach ($missing as $key => $physical) {
                    $result[$key] = $this->load($key, $group, $values[$physical] ?? null, $found);
                }
            }
            return $result;
        }

        public function setMultiple(array $data, string $group = '', int $expiration = 0): array
        {
            $group = $this->group($group);
            if ($data !== [] && $this->persistent($group)) {
                $encoded = [];
                foreach ($data as $key => $value) {
                    $encoded[$this->key($key, $group)] = $this->encode($value);
                }
                if (!$this->client->setMulti($encoded, $this->expiration($expiration))) {
                    return array_fill_keys(array_keys($data), false);
                }
            }
            foreach ($data as $key => $value) {
                $this->cache[$group][$key] = $this->copy($value);
            }
            return array_fill_keys(array_keys($data), true);
        }

        public function addMultiple(array $data, string $group = '', int $expiration = 0): array
        {
            $result = [];
            foreach ($data as $key => $value) {
                $result[$key] = $this->add($key, $value, $group, $expiration);
            }
            return $result;
        }

        public function deleteMultiple(array $keys, string $group = ''): array
        {
            $group = $this->group($group);
            $remote = $this->persistent($group);
            $physical = [];
            $result = array_fill_keys($keys, true);
            foreach ($keys as $key) {
                unset($this->cache[$group][$key]);
                if ($remote) {
                    $physical[$key] = $this->key($key, $group);
                }
            }
            if ($physical !== []) {
                $statuses = $this->client->deleteMulti(array_values($physical));
                foreach ($physical as $key => $name) {
                    $result[$key] = in_array($statuses[$name] ?? false, [true, Memcached::RES_NOTFOUND], true);
                }
            }
            return $result;
        }

        public function increment(string|int $key, int $offset = 1, string $group = ''): int|false
        {
            $value = $this->get($key, $group, true, $found);
            if (!$found) {
                return false;
            }
            $value = max(0, (is_numeric($value) ? (int) $value : 0) + $offset);
            return $this->set($key, $value, $group) ? $value : false;
        }

        public function decrement(string|int $key, int $offset = 1, string $group = ''): int|false
        {
            return $this->increment($key, -$offset, $group);
        }

        public function switchToBlog(int $blogId): bool
        {
            $this->cache = array_intersect_key($this->cache, $this->globalGroups);
            $this->blogPrefix = (string) $blogId;
            return true;
        }

        public function addGlobalGroups(string|array $groups): void
        {
            foreach ((array) $groups as $group) {
                $this->globalGroups[$this->group((string) $group)] = true;
            }
        }

        public function addNonPersistentGroups(string|array $groups): void
        {
            foreach ((array) $groups as $group) {
                $this->nonPersistentGroups[$this->group((string) $group)] = true;
            }
        }

        public function close(): bool
        {
            $this->cache = [];
            $this->client?->quit();
            return true;
        }

        private function key(string|int $key, string $group): string
        {
            if (!isset($this->groupPrefixes[$group])) {
                $hash = hash('sha256', $group);
                $version = $this->version($this->prefix . 'group-version:' . $hash);
                $this->groupPrefixes[$group] = $this->prefix . $this->namespaceVersion . ':' . $hash . ':' . $version . ':';
            }
            $scope = isset($this->globalGroups[$group]) ? 'global' : $this->blogPrefix;
            return $this->groupPrefixes[$group] . hash('sha256', $scope . '|' . $group . '|' . $key);
        }

        private function version(string $key): int
        {
            $version = (int) $this->client->get($key);
            if ($version > 0) {
                return $version;
            }
            if ($this->client->add($key, 1, 0)) {
                return 1;
            }
            return max(1, (int) $this->client->get($key));
        }

        private function group(string $group): string
        {
            return $group === '' ? 'default' : (string) preg_replace('/[^a-zA-Z0-9_.-]/', '_', $group);
        }

        private function persistent(string $group): bool
        {
            return $this->client !== null && !isset($this->nonPersistentGroups[$group]);
        }

        private function expiration(int $seconds): int
        {
            // Memcached interprets larger values as absolute Unix timestamps.
            return $seconds > 2592000 ? time() + $seconds : max(0, $seconds);
        }

        private function encode(mixed $value): string
        {
            $serialized = serialize($value);
            return hash_hmac('sha256', $serialized, $this->salt) . ':' . $serialized;
        }

        private function load(string|int $key, string $group, mixed $encoded, ?bool &$found): mixed
        {
            $found = false;
            unset($this->cache[$group][$key]);
            if (!is_string($encoded) || strlen($encoded) < 67 || $encoded[64] !== ':') {
                return false;
            }

            $serialized = substr($encoded, 65);
            if (!hash_equals(hash_hmac('sha256', $serialized, $this->salt), substr($encoded, 0, 64))) {
                return false;
            }

            try {
                $value = @unserialize($serialized);
            } catch (Throwable) {
                return false;
            }
            if ($value === false && $serialized !== 'b:0;') {
                return false;
            }

            $found = true;
            $this->cache[$group][$key] = $value;
            return $this->copy($value);
        }

        private function copy(mixed $value): mixed
        {
            return is_object($value) ? clone $value : $value;
        }
    }

    wp_cache_init();
}
