<?php

/**
 * WPS-Cache advanced page cache. WordPress copies this file to wp-content
 * and calls it before plugins or the autoloader are available.
 */
declare(strict_types=1);

if (
    !defined('ABSPATH') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' ||
    (defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON) ||
    (defined('DOING_AJAX') && DOING_AJAX) || (defined('WP_INSTALLING') && WP_INSTALLING) ||
    (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || !empty($_SERVER['HTTP_AUTHORIZATION']) ||
    !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || isset($_SERVER['PHP_AUTH_USER']) ||
    !empty($_SERVER['HTTP_X_WP_NONCE']) || isset($_SERVER['HTTP_RANGE']) ||
    (isset($_SERVER['HTTP_CACHE_CONTROL']) && preg_match('/\b(?:no-cache|no-store|max-age\s*=\s*0)\b/i', (string) $_SERVER['HTTP_CACHE_CONTROL']))
) {
    return;
}

defined('WP_CONTENT_DIR') || define('WP_CONTENT_DIR', __DIR__);

// Keep all working variables out of WordPress's global namespace on a miss.
(static function (?array $sitePolicy): void {
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if (
        !str_starts_with($uri, '/') || str_starts_with($uri, '//') ||
        str_contains($uri, '/wp-admin') || str_contains($uri, '/wp-login.php') || str_contains($uri, '/xmlrpc.php')
    ) {
        return;
    }

    $authority = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = explode(':', $authority, 2)[0];
    [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
    if (
        !preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*$/D', $host) ||
        preg_match('~[\\\\:\x00-\x1f]|/\.\.?(?:/|$)~', $path) || strlen($query) > 2048
    ) {
        return;
    }

    $root = WP_CONTENT_DIR . '/cache/wps-cache/';
    $config = $sitePolicy ?? (@include $root . 'runtime.php');
    if (!is_array($config) || !empty($config['defer_to_site']) || !($config['enabled'] ?? true)) {
        // Without runtime policy, custom exclusions and query keys are unknown.
        return;
    }
    if (isset($config['origin'])) {
        $https = isset($_SERVER['HTTPS'])
            ? ($_SERVER['HTTPS'] === '1' || strcasecmp((string) $_SERVER['HTTPS'], 'on') === 0)
            : (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        $origin = ($https ? 'https://' : 'http://') . $authority
            . (str_contains($authority, ':') ? '' : ($https ? ':443' : ':80'));
        if ($origin !== $config['origin']) {
            return;
        }
    }

    if (!empty($config['trailing_slash']) && !str_ends_with($path, '/') && pathinfo($path, PATHINFO_EXTENSION) === '') {
        return; // Let WordPress issue the canonical redirect even when the slash variant is warm.
    }

    $cookies = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
    if ($cookies !== '') {
        $bypass = $config['bypass_cookies'] ?? [
            'wordpress_logged_in_', 'wp-postpass_', 'comment_author_',
            'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_',
        ];
        foreach ((array) $bypass as $fragment) {
            if (is_string($fragment) && $fragment !== '' && str_contains($cookies, $fragment)) {
                return;
            }
        }
    }

    foreach ((array) ($config['excluded_urls'] ?? []) as $excluded) {
        if (is_string($excluded) && $excluded !== '' && str_contains($uri, $excluded)) {
            return;
        }
    }

    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    foreach ((array) ($config['bypass_user_agents'] ?? []) as $blocked) {
        if (is_string($blocked) && $blocked !== '' && stripos($agent, $blocked) !== false) {
            return;
        }
    }

    // Mirror QueryPolicy. Avoid parsing, sorting or compiling patterns on clean URLs.
    $feed = preg_match('~/(?:feed|rss2?|atom|rdf)/?$|/feed/~i', $path) === 1;
    $feedType = '';
    if ($query !== '') {
        parse_str($query, $parameters);
        if (count($parameters) > 25 || isset($parameters['rest_route']) || isset($parameters['_wpnonce'])) {
            return;
        }

        $feed = $feed || isset($parameters['feed']);
        $feedType = is_string($parameters['feed'] ?? null) ? $parameters['feed'] : '';
        $matches = static function (string $key, array $patterns): bool {
            foreach ($patterns as $pattern) {
                if (!is_string($pattern) || $pattern === '') {
                    continue;
                }

                if (!str_contains($pattern, '*')) {
                    if (strcasecmp($key, $pattern) === 0) {
                        return true;
                    }
                    continue;
                }

                if (preg_match('/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/iD', $key)) {
                    return true;
                }
            }
            return false;
        };

        $mode = $config['query_mode'] ?? 'variants';
        // Generated policies keep the common literal checks constant-time.
        // Retain compatibility with a previous version's runtime.php during upgrades.
        $denied = (array) ($config['denied_wildcards'] ?? $config['query_denylist'] ?? ['add-to-cart', 'wp_nonce', 'preview', 's']);
        $allowed = (array) ($config['query_allowlist'] ?? []);
        $ignored = (array) ($config['ignored_query_params'] ?? ['utm_*', 'fbclid', 'gclid', 'dclid', 'msclkid', '_ga']);
        foreach ($parameters as $key => $_) {
            if (isset($config['denied_keys'][strtolower((string) $key)]) || ($denied !== [] && $matches((string) $key, $denied))) {
                return;
            }
            if ($mode === 'ignore' || $matches((string) $key, $ignored)) {
                if ($key === 'feed' || $key === 's' || isset($config['routing_keys'][$key])) {
                    return;
                }
                unset($parameters[$key]);
            } elseif ($mode === 'allowlist' && !$matches((string) $key, $allowed)) {
                return;
            }
        }

        $query = '';
        if ($parameters !== []) {
            $sort = static function (array &$values) use (&$sort): void {
                foreach ($values as $key => $value) {
                    if (is_array($value)) {
                        $sort($values[$key]);
                    }
                }
                ksort($values);
            };
            $sort($parameters);
            $query = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
    }
    if ($feed && empty($config['cache_feeds'])) {
        return;
    }

    $suffix = '';
    $device = $config['device_mode'] ?? 'mobile';
    if ($device !== 'shared' && $agent !== '') {
        $tablet = 'iPad|Tablet|Nexus (?:7|9|10)|Kindle|Silk/';
        if ($device === 'tablet' && preg_match('~' . $tablet . '|Android(?!.*Mobile)~i', $agent)) {
            $suffix = '-tablet';
        } elseif (preg_match('~Mobile|Android|iPhone|iPod|BlackBerry|Opera Mini|Opera Mobi|' . $tablet . '~i', $agent)) {
            $suffix = '-mobile';
        }
    }

    $file = $root . 'html/' . $host . rtrim($path, '/') . '/index' . $suffix . ($query === '' ? '' : '-' . md5($query)) . '.html';
    $accepted = (string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
    $identityOnly = $accepted === '' || $accepted === 'identity';
    if ($identityOnly) {
        // Pin the file first. Its own metadata supplies both the freshness
        // check and the content length, without a second path lookup.
        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            return;
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] <= 0) {
            fclose($stream);
            return;
        }
        $mtime = $stat['mtime'];
        $encoding = '';
    } else {
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return;
        }
    }

    $now = time();
    $ttl = max(60, min(31536000, (int) ($config['ttl'] ?? 3600)));
    $age = max(0, $now - $mtime);
    $stale = $age >= $ttl;
    if ($stale) {
        $grace = max(0, min(86400, (int) ($config['stale_ttl'] ?? 300)));
        if ($age >= $ttl + $grace) {
            return;
        }

        $lockFile = $file . '.lock';
        $lockTime = @filemtime($lockFile);
        $lockTtl = max(1, min(300, (int) ($config['regeneration_lock'] ?? 30)));
        if ($lockTime !== false && $now - $lockTime > $lockTtl) {
            @unlink($lockFile);
            $lockTime = false;
        }
        if ($lockTime === false) {
            $lock = @fopen($lockFile, 'x');
            if ($lock !== false) {
                fclose($lock);
                return; // Only the lock owner regenerates during the stale window.
            }
            if (!is_file($lockFile)) {
                return;
            }
        }
    }

    if (!$identityOnly) {
        // The compressed file must be at least as recent as its identity source.
        $order = match ($accepted) {
            'gzip', 'gzip, deflate' => ['gzip' => '.gz', '' => ''],
            'gzip, deflate, br', 'gzip, deflate, br, zstd' => ['br' => '.br', 'gzip' => '.gz', '' => ''],
            default => null,
        };
        if ($order === null) {
            $quality = [];
            foreach (explode(',', strtolower($accepted)) as $part) {
                if (preg_match('/^\s*(br|gzip|identity|\*)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/D', $part, $match)) {
                    $quality[$match[1]] = (float) ($match[2] ?? 1);
                }
            }
            $wildcard = $quality['*'] ?? null;
            $weighted = [
                'br' => $quality['br'] ?? $wildcard ?? 0,
                'gzip' => $quality['gzip'] ?? $wildcard ?? 0,
                '' => $quality['identity'] ?? 0,
            ];
            arsort($weighted, SORT_NUMERIC);
            $order = [];
            foreach ($weighted as $name => $weight) {
                if ($weight > 0) {
                    $order[$name] = match ($name) { 'br' => '.br', 'gzip' => '.gz', default => '' };
                }
            }
            if (!isset($quality['identity']) && $wildcard !== 0.0) {
                $order[''] = '';
            }
            if ($order === []) {
                return;
            }
        }

        // Pin the open file before headers so concurrent purges cannot truncate a hit.
        foreach ($order as $encoding => $extension) {
            $stream = @fopen($file . $extension, 'rb');
            if ($stream === false) {
                continue;
            }
            $stat = fstat($stream);
            if ($stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['size'] > 0 && $stat['mtime'] >= $mtime) {
                break;
            }
            fclose($stream);
        }
        if (!is_resource($stream)) {
            return;
        }
    }

    // Timestamps have one-second resolution. Two same-size edits in that
    // window must still produce distinct validators for the selected encoding.
    $size = $stat['size'];
    $body = null;
    if ($size <= 1048576) {
        $body = stream_get_contents($stream, $size);
        if ($body === false || strlen($body) !== $size) {
            fclose($stream);
            return;
        }
        $digest = hash('xxh128', $body);
    } else {
        // Keep memory bounded for large feeds and pages.
        $hash = hash_init('xxh128');
        if (hash_update_stream($hash, $stream) !== $size || !rewind($stream)) {
            fclose($stream);
            return;
        }
        $digest = hash_final($hash);
    }

    while (ob_get_level() > 0) {
        if (!@ob_end_clean()) {
            fclose($stream);
            return;
        }
    }

    // LSAPI can apply dynamic compression after PHP even when identity has
    // higher priority. Only promise byte equality when we control the bytes.
    $opaque = '"' . $digest . '"';
    $etag = PHP_SAPI === 'litespeed' && $encoding === '' && !$identityOnly
        && preg_match('/\b(?:gzip|br|zstd)\b|\*/i', $accepted) ? 'W/' . $opaque : $opaque;
    $unchanged = false;
    if (isset($_SERVER['HTTP_IF_NONE_MATCH'])) {
        foreach (explode(',', $_SERVER['HTTP_IF_NONE_MATCH']) as $validator) {
            $validator = trim($validator);
            if ($validator === '*' || $validator === $opaque || $validator === 'W/' . $opaque) {
                $unchanged = true;
                break;
            }
        }
    }
    // Apache's filters otherwise gzip an explicitly preferred identity response
    // after PHP has selected the representation and computed its validator.
    if ($encoding === '' && function_exists('apache_setenv')) {
        apache_setenv('no-gzip', '1');
        apache_setenv('no-brotli', '1');
    }
    http_response_code($unchanged ? 304 : 200);
    // Transport, embedding and permissions policies belong to the site operator.
    $defaults = ['x-content-type-options' => 'X-Content-Type-Options: nosniff',
        'referrer-policy' => 'Referrer-Policy: strict-origin-when-cross-origin'];
    foreach (headers_list() as $existing) {
        unset($defaults[strtolower(strtok($existing, ':'))]);
    }
    foreach ($defaults as $header) {
        header($header);
    }
    header('Cache-Control: public, max-age=' . max(0, $ttl - $age));
    header('ETag: ' . $etag);
    header('Vary: Accept-Encoding, Cookie' . ($device === 'shared' ? '' : ', User-Agent'));
    header('X-WPS-Cache: ' . ($stale ? 'STALE' : 'HIT'));

    if (!$unchanged) {
        $type = 'text/html';
        if ($feed) {
            $type = match (strtolower($feedType ?: basename($path))) {
                'atom' => 'application/atom+xml',
                'rdf' => 'application/rdf+xml',
                default => 'application/rss+xml',
            };
        }
        header('Content-Type: ' . $type . '; charset=UTF-8');
        if ($encoding !== '') {
            header('Content-Encoding: ' . $encoding);
        }
        header('Content-Length: ' . $size);
        if ($body === null) {
            fpassthru($stream);
        } else {
            echo $body;
        }
    }
    fclose($stream);

    if (!empty($config['metrics_enabled'])) {
        // Send the complete, length-delimited representation before touching
        // the metrics file. This can take longer than serving the cached page.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (PHP_SAPI !== 'cli') {
            flush();
        }
        $metricsPath = $root . 'page-metrics.json';
        $handle = @fopen($metricsPath, 'r+b') ?: @fopen($metricsPath, 'c+b');
        if ($handle !== false) {
            // Counters are approximate when another writer holds the lock.
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $raw = (string) stream_get_contents($handle);
                $metrics = json_decode($raw, true);
                $metrics = is_array($metrics) ? $metrics : [];
                $metrics['hits'] = (int) ($metrics['hits'] ?? 0) + 1;
                $metrics['stale_hits'] = (int) ($metrics['stale_hits'] ?? 0) + (int) $stale;
                $metrics['bytes_served'] = (int) ($metrics['bytes_served'] ?? 0) + ($unchanged ? 0 : $size);
                $metrics['last_hit'] = $now;
                rewind($handle);
                $json = (string) json_encode($metrics);
                if (fwrite($handle, $json) === strlen($json) && strlen($json) < strlen($raw)) {
                    ftruncate($handle, strlen($json));
                }
            }
            fclose($handle);
        }
    }

    exit;
})(defined('WPSC_VERSION') ? ($wpscSitePolicy ?? null) : null);
