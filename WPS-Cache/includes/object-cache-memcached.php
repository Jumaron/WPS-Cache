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

        // WordPress and Query Monitor read these public, request-local counters.
        public int $cache_hits = 0;
        public int $cache_misses = 0;
        private int $persistentHits = 0;

        /** @return array{hits:int, misses:int, persistent_hits:int, connected:bool} */
        public function wpscRequestStats(): array
        {
            return [
                'hits' => $this->cache_hits,
                'misses' => $this->cache_misses,
                'persistent_hits' => $this->persistentHits,
                'connected' => $this->client !== null,
            ];
        }

        private const int BATCH_SIZE = 512;

        private ?Memcached $client = null;
        private array $cache = [];
        private array $globalGroups = [];
        private array $nonPersistentGroups = [];
        private array $groupPrefixes = [];
        private string $prefix;
        private string $blogPrefix;
        private string $salt;
        private string $namespaceVersion;

        public function __construct()
        {
            global $blog_id, $table_prefix;

            $file = WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php';
            try {
                $config = is_link($file) ? null : (is_file($file) ? @include $file : []);
            } catch (Throwable) {
                $config = null;
            }
            if (!is_array($config)) {
                $config = ['backend' => 'disabled'];
            }
            $this->blogPrefix = is_multisite() ? (string) ($blog_id ?? 1) : (string) ($table_prefix ?? 'wp_');
            $this->salt = defined('AUTH_KEY') && AUTH_KEY !== '' ? (string) AUTH_KEY
                : (defined('WP_CACHE_KEY_SALT') ? (string) WP_CACHE_KEY_SALT : (defined('DB_PASSWORD') ? (string) DB_PASSWORD : ''));
            $scope = ($table_prefix ?? 'wp_') . "\0" . (defined('DB_NAME') ? DB_NAME : '')
                . "\0" . (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '') . "\0" . $this->salt;
            if (is_string($config['generation'] ?? null)) {
                $scope .= "\0" . $config['generation'];
            }
            $this->prefix = (string) ($config['memcached_prefix'] ?? 'wpsc:') . substr(hash('sha256', $scope), 0, 16) . ':';
            $this->addGlobalGroups([
                'blog-details', 'blog-id-cache', 'blog-lookup', 'global-posts', 'networks', 'rss',
                'sites', 'site-details', 'site-lookup', 'site-options', 'site-transient', 'users',
                'useremail', 'userlogins', 'usermeta', 'user_meta', 'userslugs',
            ]);

            if (!class_exists('Memcached') || $this->salt === '' || ($config['backend'] ?? 'memcached') !== 'memcached') {
                return;
            }

            try {
                $persistentId = (string) ($config['memcached_persistent_id'] ?? 'wps-cache');
                $host = (string) ($config['memcached_host'] ?? '127.0.0.1');
                $port = (int) ($config['memcached_port'] ?? 11211);
                // A worker can survive an endpoint change. Never reuse the previous pool.
                $client = $persistentId === '' ? new Memcached() : new Memcached("wpsc:$persistentId:$host:$port");
                // Binary multi-gets can otherwise wait for a delayed ACK per batch.
                // Apply once even to persistent sockets opened before an upgrade.
                if (defined('Memcached::OPT_TCP_NODELAY') && !$client->getOption(Memcached::OPT_TCP_NODELAY)) {
                    $client->setOption(Memcached::OPT_TCP_NODELAY, true);
                }
                if ($client->getServerList() === []) {
                    $client->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
                    $client->setOption(Memcached::OPT_CONNECT_TIMEOUT, 750);
                    $client->setOption(Memcached::OPT_POLL_TIMEOUT, 750);
                    $client->setOption(Memcached::OPT_RETRY_TIMEOUT, 1);
                    if (!$client->addServer($host, $port)) {
                        return;
                    }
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
            if (is_string($key) && trim($key) === '') {
                return false;
            }
            $group = $this->group($group);
            if ($this->persistent($group)) {
                try {
                    if (!$this->client->{$method}($this->key($key, $group), $this->encode($value, $expiration), $this->expiration($expiration))) {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                } catch (Throwable) {
                    unset($this->cache[$group][$key]);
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
            $found = false;
            if (is_string($key) && trim($key) === '') {
                return false;
            }
            $group = $this->group($group);
            $remote = $this->persistent($group, $force);
            if ((!$force || !$remote) && array_key_exists($key, $this->cache[$group] ?? [])) {
                ++$this->cache_hits;
                $found = true;
                return $this->copy($this->cache[$group][$key]);
            }

            if (!$remote) {
                ++$this->cache_misses;
                return false;
            }
            try {
                $result = $this->load($key, $group, $this->client->get($this->key($key, $group)), $found);
                if ($found) {
                    ++$this->cache_hits;
                    ++$this->persistentHits;
                } else {
                    ++$this->cache_misses;
                }
                return $result;
            } catch (Throwable) {
                ++$this->cache_misses;
                unset($this->cache[$group][$key]);
                return false;
            }
        }

        public function delete(string|int $key, string $group = ''): bool
        {
            $group = $this->group($group);
            $exists = array_key_exists($key, $this->cache[$group] ?? []);
            unset($this->cache[$group][$key]);
            try {
                return $this->persistent($group) ? $this->client->delete($this->key($key, $group)) : $exists;
            } catch (Throwable) {
                return false;
            }
        }

        public function flush(): bool
        {
            $this->cache = $this->groupPrefixes = [];
            if ($this->client === null) {
                return true;
            }

            try {
                $next = bin2hex(random_bytes(8));
                if (!$this->client->set($this->prefix . 'namespace-version', $next, 0)) {
                    return false;
                }
                $this->namespaceVersion = $next;
                return true;
            } catch (Throwable) {
                return false;
            }
        }

        public function flushRuntime(): bool
        {
            $this->cache = $this->groupPrefixes = [];
            if ($this->client !== null) {
                try {
                    $this->namespaceVersion = $this->version($this->prefix . 'namespace-version');
                } catch (Throwable) {
                    $this->client = null;
                    return false;
                }
            }
            return true;
        }

        public function flushGroup(string $group): bool
        {
            $group = $this->group($group);
            unset($this->cache[$group], $this->groupPrefixes[$group]);
            if ($this->client === null || isset($this->nonPersistentGroups[$group])) {
                return true;
            }

            try {
                $hash = $this->groupHash($group);
                $next = bin2hex(random_bytes(8));
                if (!$this->client->set($this->prefix . 'group-version:' . $hash, $next, 0)) {
                    return false;
                }
                $this->groupPrefixes[$group] = $this->prefix . $this->namespaceVersion . ':' . $hash . ':' . $next . ':';
                return true;
            } catch (Throwable) {
                return false;
            }
        }

        public function getMultiple(array $keys, string $group = '', bool $force = false): array
        {
            if ($keys === []) {
                return [];
            }
            $group = $this->group($group);
            $remote = $this->persistent($group, $force);
            $result = array_fill_keys($keys, false);
            // Count each valid output key once, including cached false and null.
            $reads = count($result);
            $localHits = $remoteHits = 0;
            $missing = [];
            foreach ($result as $key => $_) {
                if (is_string($key) && trim($key) === '') {
                    --$reads;
                    continue;
                }
                if ((!$force || !$remote) && array_key_exists($key, $this->cache[$group] ?? [])) {
                    ++$localHits;
                    $result[$key] = $this->copy($this->cache[$group][$key]);
                } elseif ($remote) {
                    $missing[$key] = $this->key($key, $group);
                }
            }

            if ($missing !== []) {
                $batches = count($missing) <= self::BATCH_SIZE ? [$missing] : array_chunk($missing, self::BATCH_SIZE, true);
                foreach ($batches as $batch) {
                    try {
                        $values = $this->client->getMulti(array_values($batch));
                    } catch (Throwable) {
                        $values = [];
                    }
                    foreach ($batch as $key => $physical) {
                        $result[$key] = $this->load($key, $group, $values[$physical] ?? null, $found);
                        $remoteHits += (int) $found;
                    }
                }
            }
            $this->cache_hits += $localHits + $remoteHits;
            $this->cache_misses += $reads - $localHits - $remoteHits;
            $this->persistentHits += $remoteHits;
            return $result;
        }

        public function setMultiple(array $data, string $group = '', int $expiration = 0): array
        {
            if (count($data) > self::BATCH_SIZE) {
                $result = [];
                foreach (array_chunk($data, self::BATCH_SIZE, true) as $batch) {
                    $result += $this->setMultiple($batch, $group, $expiration);
                }
                return $result;
            }
            $group = $this->group($group);
            $result = array_fill_keys(array_keys($data), false);
            $remote = $data !== [] && $this->persistent($group);
            $encoded = [];
            foreach ($data as $key => $value) {
                if (is_string($key) && trim($key) === '') {
                    continue;
                }
                if ($remote) {
                    try {
                        $encoded[$this->key($key, $group)] = $this->encode($value, $expiration);
                    } catch (Throwable) {
                        continue;
                    }
                }
                $result[$key] = true;
            }
            if ($encoded !== []) {
                try {
                    $ok = $this->client->setMulti($encoded, $this->expiration($expiration));
                } catch (Throwable) {
                    $ok = false;
                }
                if (!$ok) {
                    foreach ($data as $key => $_) {
                        unset($this->cache[$group][$key]);
                    }
                    return array_fill_keys(array_keys($data), false);
                }
            }
            foreach ($result as $key => $ok) {
                if ($ok) {
                    $this->cache[$group][$key] = $this->copy($data[$key]);
                }
            }
            return $result;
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
            if ($keys === []) {
                return [];
            }
            $group = $this->group($group);
            $remote = $this->persistent($group);
            $physical = [];
            $result = array_fill_keys($keys, false);
            foreach ($result as $key => $_) {
                $result[$key] = array_key_exists($key, $this->cache[$group] ?? []);
                unset($this->cache[$group][$key]);
                if ($remote) {
                    $physical[$key] = $this->key($key, $group);
                }
            }
            if ($physical !== []) {
                $batches = count($physical) <= self::BATCH_SIZE ? [$physical] : array_chunk($physical, self::BATCH_SIZE, true);
                foreach ($batches as $batch) {
                    try {
                        $statuses = $this->client->deleteMulti(array_values($batch));
                    } catch (Throwable) {
                        $statuses = [];
                    }
                    foreach ($batch as $key => $name) {
                        $result[$key] = ($statuses[$name] ?? false) === true;
                    }
                }
            }
            return $result;
        }

        public function increment(string|int $key, int $offset = 1, string $group = ''): int|false
        {
            $group = $this->group($group);
            if (!$this->persistent($group)) {
                if (!array_key_exists($key, $this->cache[$group] ?? [])) {
                    return false;
                }
                $value = $this->cache[$group][$key];
                return $this->cache[$group][$key] = max(0, (is_numeric($value) ? (int) $value : 0) + $offset);
            }
            // Signed values cannot use native arithmetic. Preserve the expiry
            // and never overwrite a counter changed by a competing request.
            $physical = $this->key($key, $group);
            try {
                for ($attempt = 0; $attempt < 5; ++$attempt) {
                    $item = $this->client->get($physical, null, Memcached::GET_EXTENDED);
                    $value = $this->load($key, $group, $item['value'] ?? null, $found, $expires);
                    if (!$found || !isset($item['cas'])) {
                        break;
                    }
                    $value = max(0, (is_numeric($value) ? (int) $value : 0) + $offset);
                    $ttl = $expires > 0 ? $expires - time() : 0;
                    if ($expires > 0 && $ttl <= 0) {
                        break;
                    }
                    if ($this->client->cas($item['cas'], $physical, $this->encode($value, $ttl), $expires)) {
                        return $this->cache[$group][$key] = $value;
                    }
                    if ($this->client->getResultCode() !== Memcached::RES_DATA_EXISTS) {
                        break;
                    }
                }
            } catch (Throwable) {
                // A failed CAS must not leave the old value in this request.
            }
            unset($this->cache[$group][$key]);
            return false;
        }

        public function decrement(string|int $key, int $offset = 1, string $group = ''): int|false
        {
            return $this->increment($key, -$offset, $group);
        }

        public function switchToBlog(int $blogId): bool
        {
            if (!is_multisite()) {
                return false;
            }
            $this->cache = array_intersect_key($this->cache, $this->globalGroups);
            $this->groupPrefixes = array_intersect_key($this->groupPrefixes, $this->globalGroups);
            $this->blogPrefix = (string) $blogId;
            return true;
        }

        public function addGlobalGroups(string|array $groups): void
        {
            foreach ((array) $groups as $group) {
                $group = $this->group((string) $group);
                if (isset($this->globalGroups[$group])) {
                    continue;
                }
                // The old entries belong to the site-specific namespace.
                unset($this->cache[$group], $this->groupPrefixes[$group]);
                $this->globalGroups[$group] = true;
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
            // Let the extension manage persistent sockets across requests.
            return true;
        }

        private function key(string|int $key, string $group): string
        {
            return $this->groupPrefixes[$group] . hash('sha256', (string) $key);
        }

        private function groupHash(string $group): string
        {
            $scope = isset($this->globalGroups[$group]) ? 'global' : $this->blogPrefix;
            return hash('sha256', $scope . "\0" . $group);
        }

        private function version(string $key): string
        {
            $version = $this->client->get($key);
            if (is_string($version) && strlen($version) === 16) {
                return $version;
            }
            // Reusing version 1 after eviction can resurrect stale data.
            $next = bin2hex(random_bytes(8));
            if ($this->client->add($key, $next, 0)) {
                return $next;
            }
            $version = $this->client->get($key);
            if (!is_string($version) || strlen($version) !== 16) {
                throw new RuntimeException('Cache generation unavailable.');
            }
            return $version;
        }

        private function group(string $group): string
        {
            return $group === '' ? 'default' : $group;
        }

        private function persistent(string $group, bool $refresh = false): bool
        {
            if ($this->client === null || isset($this->nonPersistentGroups[$group])) {
                return false;
            }
            if ($refresh || !isset($this->groupPrefixes[$group])) {
                try {
                    $hash = $this->groupHash($group);
                    $groupKey = $this->prefix . 'group-version:' . $hash;
                    $version = null;
                    if ($refresh) {
                        // Another worker can rotate either generation while this request
                        // still has a prefix. Recheck both together on forced reads only.
                        $namespaceKey = $this->prefix . 'namespace-version';
                        $versions = $this->client->getMulti([$namespaceKey, $groupKey]);
                        if ($versions === false) {
                            throw new RuntimeException('Cache generations unavailable.');
                        }
                        $namespace = $versions[$namespaceKey] ?? null;
                        if (!is_string($namespace) || strlen($namespace) !== 16) {
                            $namespace = $this->version($namespaceKey);
                        }
                        if ($namespace !== $this->namespaceVersion) {
                            $this->namespaceVersion = $namespace;
                            $this->cache = array_intersect_key($this->cache, $this->nonPersistentGroups);
                            $this->groupPrefixes = [];
                        }
                        $version = $versions[$groupKey] ?? null;
                    }
                    if (!is_string($version) || strlen($version) !== 16) {
                        $version = $this->version($groupKey);
                    }
                    $prefix = $this->prefix . $this->namespaceVersion . ':' . $hash . ':' . $version . ':';
                    if ($refresh && ($this->groupPrefixes[$group] ?? null) !== $prefix) {
                        unset($this->cache[$group]);
                    }
                    $this->groupPrefixes[$group] = $prefix;
                } catch (Throwable) {
                    $this->cache = array_intersect_key($this->cache, $this->nonPersistentGroups);
                    $this->client = null;
                    return false;
                }
            }
            return true;
        }

        private function expiration(int $seconds): int
        {
            // Memcached interprets larger values as absolute Unix timestamps.
            return $seconds > 2592000 ? time() + $seconds : max(0, $seconds);
        }

        private function encode(mixed $value, int $ttl): string
        {
            $serialized = serialize($value);
            if ($ttl > 0) {
                $serialized = '@' . (time() + $ttl) . ':' . $serialized;
            }
            return hash_hmac('sha256', $serialized, $this->salt) . ':' . $serialized;
        }

        private function load(string|int $key, string $group, mixed $encoded, ?bool &$found, ?int &$expires = null): mixed
        {
            $found = false;
            $expires = 0;
            unset($this->cache[$group][$key]);
            if (!is_string($encoded) || strlen($encoded) < 67 || $encoded[64] !== ':') {
                return false;
            }

            $serialized = substr($encoded, 65);
            if (!hash_equals(hash_hmac('sha256', $serialized, $this->salt), substr($encoded, 0, 64))) {
                return false;
            }
            if ($serialized[0] === '@') {
                $end = strpos($serialized, ':');
                if ($end === false || ($expires = (int) substr($serialized, 1, $end - 1)) <= time()) {
                    return false;
                }
                $serialized = substr($serialized, $end + 1);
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
