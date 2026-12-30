<?php

/** WPS-Cache Redis Object Cache Backend. Runs before the plugin autoloader. */

declare(strict_types=1);

defined('ABSPATH') || exit;

if (!function_exists('wp_cache_init')) {
    function wp_cache_supports(string $feature): bool
    {
        if ($feature === 'flush_group' && defined('WP_REDIS_DISABLE_GROUP_FLUSH') && WP_REDIS_DISABLE_GROUP_FLUSH) {
            return false;
        }
        return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group'], true);
    }

    function wp_cache_init(): void
    {
        global $wp_object_cache;
        if ($wp_object_cache instanceof WP_Object_Cache) {
            return;
        }

        foreach (['WP_REDIS_PREFIX', 'WP_REDIS_SELECTIVE_FLUSH', 'WP_REDIS_MAXTTL'] as $name) {
            if (defined($name) || ($value = getenv($name)) === false || $value === '') {
                continue;
            }
            define($name, match ($name) {
                'WP_REDIS_SELECTIVE_FLUSH' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                'WP_REDIS_MAXTTL' => (int) $value,
                default => $value,
            });
        }
        $wp_object_cache = new WP_Object_Cache();
    }

    function wp_cache_add(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->add($key, $value, $group, $expiration);
    }

    function wp_cache_replace(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->replace($key, $value, $group, $expiration);
    }

    function wp_cache_set(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->set($key, $value, $group, $expiration);
    }

    function wp_cache_get(string|int $key, string $group = 'default', bool $force = false, ?bool &$found = null): mixed
    {
        global $wp_object_cache;
        return $wp_object_cache->get($key, $group, $force, $found);
    }

    function wp_cache_delete(string|int $key, string $group = 'default'): bool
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
        return $wp_object_cache->flush_runtime();
    }

    function wp_cache_flush_group(string $group): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->flush_group($group);
    }

    function wp_cache_get_multiple(array $keys, string $group = 'default', bool $force = false): array
    {
        global $wp_object_cache;
        return $wp_object_cache->getMultiple($keys, $group, $force);
    }

    function wp_cache_set_multiple(array $data, string $group = 'default', int $expire = 0): array
    {
        global $wp_object_cache;
        return $wp_object_cache->setMultiple($data, $group, $expire);
    }

    function wp_cache_add_multiple(array $data, string $group = 'default', int $expire = 0): array
    {
        global $wp_object_cache;
        return $wp_object_cache->addMultiple($data, $group, $expire);
    }

    function wp_cache_delete_multiple(array $keys, string $group = 'default'): array
    {
        global $wp_object_cache;
        return $wp_object_cache->deleteMultiple($keys, $group);
    }

    function wp_cache_incr(string|int $key, int $offset = 1, string $group = 'default'): int|false
    {
        global $wp_object_cache;
        return $wp_object_cache->increment($key, $offset, $group);
    }

    function wp_cache_decr(string|int $key, int $offset = 1, string $group = 'default'): int|false
    {
        global $wp_object_cache;
        return $wp_object_cache->decrement($key, $offset, $group);
    }

    function wp_cache_switch_to_blog(int $blog_id): bool
    {
        global $wp_object_cache;
        return $wp_object_cache->switchToBlog($blog_id);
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

    class WP_Object_Cache
    {
        public const string WPSC_BACKEND = 'redis';
        public const string WPSC_USER_META_GENERATION = 'wpsc:meta-generation:';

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
                'connected' => $this->redis !== null,
            ];
        }

        private const int BATCH_SIZE = 512;

        // WordPress increments existing keys only and clamps results at zero.
        // Keep the check, adjustment and potential clamp atomic, retaining the original TTL.
        private const string ADJUST_COUNTER = <<<'LUA'
            local key = KEYS[1]
            if redis.call('EXISTS', key) == 0 then return false end
            local result = redis.pcall('INCRBY', key, ARGV[1])
            if type(result) == 'number' and result >= 0 then
                return redis.call('GET', key)
            end
            local value = 0
            if type(result) ~= 'number' then
                -- WordPress treats non-numeric contents as zero.
                value = math.max(0, tonumber(ARGV[1]))
            end
            local ttl = redis.call('PTTL', key)
            if ttl >= 0 then
                redis.call('PSETEX', key, math.max(1, ttl), value)
            else
                redis.call('SET', key, value)
            end
            return value
            LUA;

        private Redis|Predis\Client|null $redis = null;
        private array $cache = [];
        private array $globalGroups = [];
        private array $ignoredGroups = [];
        private array $groupPrefixes = [];
        private string $namespace;
        private string $globalPrefix;
        private string $blogPrefix;
        private string $salt;
        private ?string $macKey = null;
        private ?HashContext $hmac = null;
        private bool $canBatchExpiry = true;
        /** @var array<string, array> Exact signed bytes to flat, reference-free arrays. */
        private array $decoded = [];
        private int $decodedBytes = 0;

        public function __construct()
        {
            global $blog_id, $table_prefix;

            // Generated settings stay local. Defining WP_REDIS_* from them would
            // cause a settings save to preflight the previous server and password.
            $file = WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php';
            try {
                $config = is_link($file) ? null : (is_file($file) ? @include $file : []);
            } catch (Throwable) {
                $config = null;
            }
            if (!is_array($config)) {
                $config = ['backend' => 'disabled'];
            }
            $this->salt = $this->signingKey();
            if (function_exists('sodium_crypto_generichash')) {
                $this->macKey = hash_hmac('sha256', 'WPS-Cache Redis values v1', $this->salt, true);
            }
            $prefix = defined('WP_REDIS_PREFIX') ? (string) WP_REDIS_PREFIX
                : (string) ($config['prefix'] ?? (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : ''));
            $multisite = is_multisite();
            $scope = ($table_prefix ?? 'wp_') . "\0" . (defined('DB_NAME') ? DB_NAME : '')
                . "\0" . (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '') . "\0" . $this->salt;
            if (is_string($config['generation'] ?? null)) {
                $scope .= "\0" . $config['generation'];
            }
            $this->namespace = $prefix . 'wpsc-v2:' . substr(hash('sha256', $scope), 0, 24) . ':';
            $this->globalPrefix = $this->namespace . 'global:';
            $this->blogPrefix = $multisite ? $this->namespace . ($blog_id ?? 1) . ':' : $this->globalPrefix;

            $this->addGlobalGroups([
                'blog-details', 'blog-id-cache', 'blog-lookup', 'global-posts', 'networks',
                'rss', 'sites', 'site-details', 'site-lookup', 'site-options', 'site-transient',
                'users', 'useremail', 'userlogins', 'usermeta', 'user_meta', 'userslugs', 'redis-cache',
            ]);
            if (defined('WP_REDIS_GLOBAL_GROUPS') && is_array(WP_REDIS_GLOBAL_GROUPS)) {
                $this->addGlobalGroups(WP_REDIS_GLOBAL_GROUPS);
            }
            if (defined('WP_REDIS_IGNORED_GROUPS') && is_array(WP_REDIS_IGNORED_GROUPS)) {
                $this->ignoredGroups = array_fill_keys(WP_REDIS_IGNORED_GROUPS, true);
            }

            if ((defined('WP_REDIS_DISABLED') && WP_REDIS_DISABLED) || ($config['backend'] ?? 'redis') !== 'redis') {
                return;
            }
            try {
                $this->connect($config);
            } catch (Throwable $exception) {
                $this->failed($exception, 'connection');
            }
        }

        /** Dashboard diagnostics only. Never expose the client or the full server report. */
        public function wpscRedisStats(): ?array
        {
            if ($this->redis === null) {
                return null;
            }
            try {
                $info = $this->redis->info();
                if (is_array($info) && $info !== []) {
                    // Predis groups INFO fields by section. PhpRedis returns a flat map.
                    return [
                        'keyspace_hits' => $info['Stats']['keyspace_hits'] ?? $info['keyspace_hits'] ?? 0,
                        'keyspace_misses' => $info['Stats']['keyspace_misses'] ?? $info['keyspace_misses'] ?? 0,
                        'used_memory_human' => $info['Memory']['used_memory_human'] ?? $info['used_memory_human'] ?? 'Unknown',
                        'uptime_in_days' => $info['Server']['uptime_in_days'] ?? $info['uptime_in_days'] ?? 0,
                    ];
                }
            } catch (Throwable) {
                // Managed services may allow normal commands but deny INFO.
            }
            try {
                return $this->redis->ping() === false ? null : [];
            } catch (Throwable) {
                return null;
            }
        }

        public function get(string|int $key, string $group = 'default', bool $force = false, ?bool &$found = null): mixed
        {
            $group = $group === '' ? 'default' : $group;
            // Stored keys have already passed validation. Most calls reuse a local value.
            if (!$force && isset($this->cache[$group][$key])) {
                ++$this->cache_hits;
                $found = true;
                $value = $this->cache[$group][$key];
                return is_object($value) ? clone $value : $value;
            }
            $found = false;
            if (is_string($key) && trim($key) === '') {
                return false;
            }
            $remote = $this->persistent($group);
            if ((!$force || !$remote) && isset($this->cache[$group]) && array_key_exists($key, $this->cache[$group])) {
                ++$this->cache_hits;
                $found = true;
                return self::copy($this->cache[$group][$key]);
            }

            if (!$remote) {
                ++$this->cache_misses;
                return false;
            }

            try {
                $value = $this->redis->get($this->key($key, $group));
                $result = $this->load($key, $group, $value, $found);
                if ($found) {
                    ++$this->cache_hits;
                    ++$this->persistentHits;
                } else {
                    ++$this->cache_misses;
                }
                return $result;
            } catch (Throwable $exception) {
                ++$this->cache_misses;
                unset($this->cache[$group][$key]);
                $this->failed($exception);
                return false;
            }
        }

        public function getMultiple(array $keys, string $group = 'default', bool $force = false): array
        {
            $group = $group === '' ? 'default' : $group;
            $remote = $this->persistent($group);
            $result = array_fill_keys($keys, false);
            // Count each valid output key once, including cached false and null.
            $reads = count($result);
            $localHits = $remoteHits = 0;
            $local = $force && $remote ? [] : ($this->cache[$group] ?? []);
            $prefix = $remote ? $this->key('', $group) : '';
            $missing = [];
            foreach ($result as $key => $_) {
                if ($local && array_key_exists($key, $local)) {
                    ++$localHits;
                    $value = $local[$key];
                    $result[$key] = is_object($value) ? clone $value : $value;
                    continue;
                }
                if (is_string($key) && trim($key) === '') {
                    --$reads;
                    continue;
                }
                if ($remote) {
                    $missing[$key] = $prefix . $key;
                }
            }
            unset($local); // Avoid copying the group's array on the first remote result.

            if ($missing !== []) {
                try {
                    $batches = count($missing) <= self::BATCH_SIZE ? [$missing] : array_chunk($missing, self::BATCH_SIZE, true);
                    foreach ($batches as $batch) {
                        $values = $this->redis->mget(array_values($batch));
                        $index = 0;
                        foreach ($batch as $key => $_) {
                            $raw = $values[$index++] ?? null;
                            // Even a forced revalidation always reaches Redis. Only
                            // byte-identical, previously authenticated rows can skip decoding.
                            if ($force && is_string($raw) && isset($this->decoded[$raw])) {
                                ++$remoteHits;
                                $result[$key] = $this->cache[$group][$key] = $this->decoded[$raw];
                                continue;
                            }
                            $value = $this->load($key, $group, $raw, $found);
                            $remoteHits += (int) $found;
                            $result[$key] = $value;
                            if ($force && is_array($value) && is_string($raw)) {
                                $this->rememberDecoded($raw, $value);
                            }
                        }
                    }
                } catch (Throwable $exception) {
                    if ($force) {
                        foreach ($missing as $key => $_) {
                            unset($this->cache[$group][$key]);
                        }
                    }
                    $this->failed($exception);
                }
            }

            $this->cache_hits += $localHits + $remoteHits;
            $this->cache_misses += $reads - $localHits - $remoteHits;
            $this->persistentHits += $remoteHits;
            return $result;
        }

        /** Bound retention in long-running workers. Nested mutable data must be decoded afresh. */
        private function rememberDecoded(string $raw, array $value): void
        {
            $size = strlen($raw);
            if ($this->decodedBytes + $size > 65536 || count($this->decoded) >= 256 || count($value) > 32) {
                return;
            }
            foreach ($value as $key => $field) {
                if (is_object($field) || is_array($field) || ReflectionReference::fromArrayElement($value, $key) !== null) {
                    return;
                }
            }
            $this->decoded[$raw] = $value;
            $this->decodedBytes += $size;
        }

        private function forgetDecoded(): void
        {
            $this->decoded = [];
            $this->decodedBytes = 0;
        }

        /** Decode both single and bulk reads through the same signature check. */
        private function load(string|int $key, string $group, mixed $raw, ?bool &$found): mixed
        {
            $found = false;
            if ($raw === null || $raw === false) {
                unset($this->cache[$group][$key]);
                return false;
            }
            $value = $raw;
            if (is_string($raw) && str_starts_with($raw, 'S:')) {
                if (str_starts_with($raw, 'S:!')) {
                    // A fixed-width binary MAC keeps the signed envelope small.
                    if ($this->macKey === null || strlen($raw) < 36) {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                    $payload = substr($raw, 35);
                    if (!hash_equals(sodium_crypto_generichash($payload, $this->macKey, 32), substr($raw, 3, 32))) {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                } else {
                    if (strlen($raw) < 68 || $raw[66] !== ':') {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                    $payload = substr($raw, 67);
                    if (!hash_equals($this->legacyMac($payload), substr($raw, 2, 64))) {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                }
                $value = @unserialize($payload);
                if ($value === false && $payload !== 'b:0;') {
                    unset($this->cache[$group][$key]);
                    return false;
                }
            } elseif (is_string($raw) && ($raw[1] ?? '') === ':' && preg_match('/^[absiOCrdN]:[0-9]+/', $raw)) {
                unset($this->cache[$group][$key]);
                return false;
            }

            $found = true;
            $this->cache[$group][$key] = $value;
            return self::copy($value);
        }

        private function encode(mixed $value): string|int
        {
            // Keep counters native so INCRBY can update them atomically.
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && (!isset($value[1]) || $value[1] !== ':' || !preg_match('/^(?:S:|[absiOCrdN]:[0-9]+)/', $value))) {
                return $value;
            }

            $payload = serialize($value);
            if ($this->macKey !== null) {
                return 'S:!' . sodium_crypto_generichash($payload, $this->macKey, 32) . $payload;
            }
            return 'S:' . $this->legacyMac($payload) . ':' . $payload;
        }

        /** Existing values and hosts without sodium use the original HMAC format. */
        private function legacyMac(string $payload): string
        {
            $this->hmac ??= hash_init('sha256', HASH_HMAC, $this->salt);
            $context = hash_copy($this->hmac);
            hash_update($context, $payload);
            return hash_final($context);
        }

        public function add(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
        {
            if (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()) {
                return false;
            }
            return $this->store($key, $value, $group, $expiration, 'NX');
        }

        public function replace(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
        {
            return $this->store($key, $value, $group, $expiration, 'XX');
        }

        public function set(string|int $key, mixed $value, string $group = 'default', int $expiration = 0): bool
        {
            return $this->store($key, $value, $group, $expiration, '');
        }

        private function store(string|int $key, mixed $value, string $group, int $expiration, string $condition): bool
        {
            if (is_string($key) && trim($key) === '') {
                return false;
            }
            $group = $group === '' ? 'default' : $group;
            if (!$this->persistent($group)) {
                $exists = array_key_exists($key, $this->cache[$group] ?? []);
                if (($condition === 'NX' && $exists) || ($condition === 'XX' && !$exists)) {
                    return false;
                }
            } else {
                try {
                    $physical = $this->key($key, $group);
                    $encoded = $this->encode($value);
                    if ($this->redis instanceof Redis && !defined('WP_REDIS_MAXTTL') && $expiration > 0) {
                        $stored = $condition === ''
                            ? $this->redis->setex($physical, $expiration, $encoded)
                            : $this->redis->set($physical, $encoded, [$condition, 'EX' => $expiration]);
                    } elseif ($condition === '' && $expiration <= 0 && !defined('WP_REDIS_MAXTTL')) {
                        $stored = $this->redis->set($physical, $encoded);
                    } else {
                        $stored = $this->redis->set($physical, $encoded, ...$this->options($expiration, $condition));
                    }
                    if (!$stored) {
                        unset($this->cache[$group][$key]);
                        return false;
                    }
                } catch (Throwable $exception) {
                    unset($this->cache[$group][$key]);
                    $this->failed($exception);
                    return false;
                }
            }

            $this->cache[$group][$key] = self::copy($value);
            return true;
        }

        /** Redis SET applies the expiry and NX/XX condition in the same operation. */
        private function options(int $expiration, string $condition): array
        {
            $ttl = max(0, $expiration);
            if (defined('WP_REDIS_MAXTTL') && WP_REDIS_MAXTTL > 0) {
                $ttl = $ttl === 0 ? (int) WP_REDIS_MAXTTL : min($ttl, (int) WP_REDIS_MAXTTL);
            }
            $options = $condition === '' ? [] : [$condition];
            if ($ttl > 0) {
                $options['EX'] = $ttl;
            }
            if ($this->redis instanceof Redis) {
                return $options === [] ? [] : [$options];
            }

            $arguments = $ttl > 0 ? ['EX', $ttl] : [];
            if ($condition !== '') {
                $arguments[] = $condition;
            }
            return $arguments;
        }

        public function setMultiple(array $data, string $group = 'default', int $expiration = 0): array
        {
            return $this->storeMultiple($data, $group, $expiration, '');
        }

        public function addMultiple(array $data, string $group = 'default', int $expiration = 0): array
        {
            if (function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition()) {
                return array_fill_keys(array_keys($data), false);
            }
            // A post in this request may already have been deleted or replaced
            // in another request. Let Redis decide each add in the same pipeline.
            return $this->storeMultiple($data, $group, $expiration, 'NX');
        }

        private function storeMultiple(array $data, string $group, int $expiration, string $condition): array
        {
            $group = $group === '' ? 'default' : $group;
            $result = [];
            if ($data === [] || !$this->persistent($group)) {
                foreach ($data as $key => $value) {
                    $result[$key] = $this->store($key, $value, $group, $expiration, $condition);
                }
                return $result;
            }

            try {
                $options = $this->options($expiration, $condition);
                $prefix = $this->key('', $group);
                $ttl = $this->redis instanceof Redis ? ($options[0]['EX'] ?? 0) : 0;
                $batchExpiry = $ttl > 0 && $this->canBatchExpiry && method_exists($this->redis, 'rawCommand');
                $batches = count($data) <= self::BATCH_SIZE ? [$data] : array_chunk($data, self::BATCH_SIZE, true);
                foreach ($batches as $batch) {
                    $pending = [];
                    foreach ($batch as $key => $value) {
                        $result[$key] = false;
                        if (is_string($key) && trim($key) === '') {
                            continue;
                        }
                        // Mixed adds need individual NX results. Avoid a predictable
                        // bulk rejection without assuming a local key still exists.
                        if ($condition === 'NX' && isset($this->cache[$group][$key])) {
                            $batchExpiry = false;
                        }
                        $pending[$key] = $this->encode($value);
                    }
                    if (!$pending) {
                        continue;
                    }
                    $all = $batchExpiry && count($pending) >= 8 && $this->writeExpiringBatch($prefix, $pending, $ttl, $condition);
                    if (!$all) {
                        // One collision is enough to use per-key NX for the rest
                        // of this call, even when it spans several 512-row chunks.
                        $batchExpiry = false;
                        $pipe = $this->redis->pipeline();
                        $useSetex = $condition === '' && $ttl > 0 && method_exists($pipe, 'setex');
                        foreach ($pending as $key => $encoded) {
                            if ($useSetex) {
                                $pipe->setex($prefix . $key, $ttl, $encoded);
                            } else {
                                $pipe->set($prefix . $key, $encoded, ...$options);
                            }
                        }
                        $responses = $this->redis instanceof Redis ? $pipe->exec() : $pipe->execute();
                    }
                    $index = 0;
                    foreach ($pending as $key => $_) {
                        $result[$key] = $all || !empty($responses[$index++]);
                        if ($result[$key]) {
                            $this->cache[$group][$key] = self::copy($batch[$key]);
                        } else {
                            unset($this->cache[$group][$key]);
                        }
                    }
                }
            } catch (Throwable $exception) {
                foreach ($data as $key => $_) {
                    if (empty($result[$key])) {
                        unset($this->cache[$group][$key]);
                    }
                }
                $this->failed($exception);
                return $result + array_fill_keys(array_keys($data), false);
            }
            return $result;
        }

        /**
         * Redis 8.4+ can set a whole batch with one expiry. An NX collision
         * rejects the entire command, so the caller can still try per-key NX.
         * Never replay writes after a timeout or an ambiguous response.
         */
        private function writeExpiringBatch(string $prefix, array $pending, int $ttl, string $condition): bool
        {
            $args = ['MSETEX', count($pending)];
            foreach ($pending as $key => $encoded) {
                $args[] = $prefix . $key;
                $args[] = $encoded;
            }
            if ($condition !== '') {
                $args[] = $condition;
            }
            $args[] = 'EX';
            $args[] = $ttl;

            $this->redis->clearLastError();
            try {
                $reply = $this->redis->rawCommand(...$args);
                if ($reply === 1) {
                    return true;
                }
                if ($reply === 0 && $condition === 'NX') {
                    return false;
                }
                $error = (string) $this->redis->getLastError();
            } catch (RedisException $exception) {
                $error = $exception->getMessage();
            }
            if (preg_match('/^(?:ERR unknown command|NOPERM)\b/i', $error)) {
                $this->canBatchExpiry = false;
                $this->redis->clearLastError();
                return false;
            }
            throw new RuntimeException('Unexpected Redis batch write response.');
        }

        public function delete(string|int $key, string $group = 'default'): bool
        {
            if ($group === 'user_meta' && is_numeric($key)) {
                return $this->deleteMultiple([$key], $group)[$key];
            }
            $group = $group === '' ? 'default' : $group;
            if (!$this->persistent($group)) {
                $exists = array_key_exists($key, $this->cache[$group] ?? []);
                unset($this->cache[$group][$key]);
                return $exists;
            }

            unset($this->cache[$group][$key]);
            try {
                return (bool) $this->redis->del($this->key($key, $group));
            } catch (Throwable $exception) {
                $this->failed($exception);
                return false;
            }
        }

        public function deleteMultiple(array $keys, string $group = 'default'): array
        {
            $group = $group === '' ? 'default' : $group;
            $remote = $this->persistent($group);
            $result = array_fill_keys($keys, false);
            $generations = [];
            foreach ($result as $key => $_) {
                // Invalidate derived row IDs on all core metadata evictions, including
                // bulk deletes, CLI edits and requests where WooCommerce isn't loaded.
                if ($group === 'user_meta' && is_int($key)) {
                    $generations[$key] = self::WPSC_USER_META_GENERATION . $key;
                    unset($this->cache[$group][$generations[$key]]);
                }
                if (!$remote) {
                    $result[$key] = array_key_exists($key, $this->cache[$group] ?? []);
                }
                unset($this->cache[$group][$key]);
            }
            if (!$remote || $result === []) {
                return $result;
            }
            try {
                // A single multi-key DEL returns only a total, not per-key status.
                $keys = array_keys($result);
                $prefix = $this->key('', $group);
                $batches = count($keys) <= self::BATCH_SIZE ? [$keys] : array_chunk($keys, self::BATCH_SIZE);
                foreach ($batches as $batch) {
                    $pipe = $this->redis->pipeline();
                    foreach ($batch as $key) {
                        $pipe->del($prefix . $key);
                    }
                    // Keep the first N responses aligned with the caller's keys.
                    if ($generations) {
                        foreach ($batch as $key) {
                            if (isset($generations[$key])) {
                                $pipe->del($prefix . $generations[$key]);
                            }
                        }
                    }
                    $responses = $this->redis instanceof Redis ? $pipe->exec() : $pipe->execute();
                    foreach ($batch as $index => $key) {
                        $result[$key] = ($responses[$index] ?? 0) === 1;
                    }
                }
            } catch (Throwable $exception) {
                $this->failed($exception);
            }
            return $result;
        }

        public function increment(string|int $key, int $offset = 1, string $group = 'default'): int|false
        {
            $group = $group === '' ? 'default' : $group;
            if (!$this->persistent($group)) {
                if (!array_key_exists($key, $this->cache[$group] ?? [])) {
                    return false;
                }
                $current = $this->cache[$group][$key];
                return $this->cache[$group][$key] = max(0, (is_numeric($current) ? (int) $current : 0) + $offset);
            }

            try {
                $physical = $this->key($key, $group);
                $value = $this->redis instanceof Redis
                    ? $this->redis->eval(self::ADJUST_COUNTER, [$physical, $offset], 1)
                    : $this->redis->eval(self::ADJUST_COUNTER, 1, $physical, $offset);
                if ($value === false || $value === null) {
                    unset($this->cache[$group][$key]);
                    return false;
                }
                return $this->cache[$group][$key] = (int) $value;
            } catch (Throwable $exception) {
                $this->failed($exception);
                return false;
            }
        }

        public function decrement(string|int $key, int $offset = 1, string $group = 'default'): int|false
        {
            return $this->increment($key, -$offset, $group);
        }

        public function flush_runtime(): bool
        {
            $this->cache = [];
            $this->forgetDecoded();
            return true;
        }

        public function flush(): bool
        {
            $this->flush_runtime();
            return $this->redis === null || $this->purgePrefix($this->namespace);
        }

        public function flush_group(string $group): bool
        {
            $this->forgetDecoded();
            $group = $group === '' ? 'default' : $group;
            unset($this->cache[$group]);
            if (!$this->persistent($group)) {
                return true;
            }
            if (defined('WP_REDIS_DISABLE_GROUP_FLUSH') && WP_REDIS_DISABLE_GROUP_FLUSH) {
                return false;
            }
            return $this->purgePrefix($this->key('', $group));
        }

        /** Bounded batches avoid blocking Redis with a database-wide Lua loop. */
        private function purgePrefix(string $prefix): bool
        {
            if ($prefix === '') {
                return false;
            }

            $pattern = addcslashes($prefix, '\\*?[]') . '*';
            $cursor = null;
            try {
                do {
                    if ($this->redis instanceof Redis) {
                        $keys = $this->redis->scan($cursor, $pattern, 250);
                    } else {
                        [$cursor, $keys] = $this->redis->scan($cursor ?? 0, ['match' => $pattern, 'count' => 250]);
                    }
                    if ($keys && $this->redis->del(...$keys) === false) {
                        return false;
                    }
                } while ($cursor);
                return true;
            } catch (Throwable $exception) {
                $this->failed($exception);
                return false;
            }
        }

        public function addGlobalGroups(string|array $groups): void
        {
            foreach ((array) $groups as $group) {
                if (isset($this->globalGroups[$group])) {
                    continue;
                }
                // A late registration must not carry a site's local entries into
                // the shared namespace when WordPress switches blogs.
                if (isset($this->cache[$group]) && is_multisite()) {
                    unset($this->cache[$group]);
                }
                $this->globalGroups[$group] = true;
                unset($this->groupPrefixes[$group]);
            }
        }

        public function addNonPersistentGroups(string|array $groups): void
        {
            if (function_exists('apply_filters')) {
                $groups = apply_filters('redis_cache_add_non_persistent_groups', (array) $groups);
            }
            foreach ((array) $groups as $group) {
                $this->ignoredGroups[$group] = true;
            }
        }

        public function switchToBlog(int $blog_id): bool
        {
            if (!is_multisite()) {
                return false;
            }

            $this->forgetDecoded();
            $this->cache = array_intersect_key($this->cache, $this->globalGroups);
            $this->groupPrefixes = array_intersect_key($this->groupPrefixes, $this->globalGroups);
            $this->blogPrefix = $this->namespace . $blog_id . ':';
            if (function_exists('do_action')) {
                do_action('redis_object_cache_switch_blog', $blog_id);
            }
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        private function persistent(string $group): bool
        {
            return $this->redis !== null && !isset($this->ignoredGroups[$group]);
        }

        private function key(string|int $key, string $group): string
        {
            $prefix = $this->groupPrefixes[$group] ??= (isset($this->globalGroups[$group]) ? $this->globalPrefix : $this->blogPrefix)
                . strlen($group) . ':' . $group . ':';
            return $prefix . $key;
        }

        private static function copy(mixed $value): mixed
        {
            return is_object($value) ? clone $value : $value;
        }

        private function signingKey(): string
        {
            foreach (['WP_REDIS_SIGNING_KEY', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'WP_CACHE_KEY_SALT'] as $name) {
                if (defined($name) && constant($name) !== '') {
                    return (string) constant($name);
                }
            }
            $secret = (defined('DB_NAME') ? DB_NAME : '') . (defined('DB_USER') ? DB_USER : '')
                . (defined('DB_PASSWORD') ? DB_PASSWORD : '');
            return hash('sha256', $secret !== '' ? $secret : random_bytes(32));
        }

        private function connect(array $settings): void
        {
            $config = [
                'scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 6379, 'timeout' => 1.0,
                'read_timeout' => 1.0, 'retry_interval' => 0, 'database' => 0,
            ];
            foreach (['password', 'path', ...array_keys($config)] as $key) {
                $name = 'WP_REDIS_' . strtoupper($key);
                if (defined($name)) {
                    $config[$key] = constant($name);
                } elseif (isset($settings[$key])) {
                    $config[$key] = $settings[$key];
                }
            }

            if (!class_exists('Redis')) {
                if (!class_exists(Predis\Client::class)) {
                    throw new RuntimeException('No supported Redis client found.');
                }
                $config['read_write_timeout'] = $config['read_timeout'];
                if (($config['password'] ?? '') === '') {
                    unset($config['password']);
                }
                $client = new Predis\Client($config);
                $client->connect();
                $this->redis = $client;
                return;
            }

            $client = new Redis();
            $host = (string) $config['host'];
            if ($config['scheme'] === 'tls' && !str_starts_with($host, 'tls://')) {
                $host = 'tls://' . $host;
            }

            $unix = $config['scheme'] === 'unix';
            if (!$client->connect(
                $unix ? (string) ($config['path'] ?? '') : $host,
                $unix ? 0 : (int) $config['port'],
                (float) $config['timeout'],
                null,
                (int) $config['retry_interval'],
            )) {
                throw new RuntimeException('Could not connect to Redis.');
            }
            $client->setOption(Redis::OPT_READ_TIMEOUT, (float) $config['read_timeout']);
            if (isset($config['password']) && $config['password'] !== '' && !$client->auth($config['password'])) {
                throw new RuntimeException('Redis authentication failed.');
            }
            if ((int) $config['database'] !== 0 && !$client->select((int) $config['database'])) {
                throw new RuntimeException('Redis database selection failed.');
            }
            // No PING, INFO or script preloading on the normal request path.
            $this->redis = $client;
        }

        private function failed(Throwable $exception, string $context = ''): void
        {
            $this->redis = null;
            // Driver exceptions can include a connection URI or credentials.
            $message = $context === 'connection' ? 'Redis connection failed.' : 'Redis operation failed.';
            if (function_exists('do_action')) {
                do_action('redis_object_cache_error', $exception, $message);
            }
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('WP Redis: ' . $message);
            }
        }
    }
}
