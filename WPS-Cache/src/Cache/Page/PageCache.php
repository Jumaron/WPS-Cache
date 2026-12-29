<?php

declare(strict_types=1);

namespace WPSCache\Cache\Page;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WPSCache\Cache\ResponsePolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Integration\WooCommerce\CacheBypass;
use WPSCache\Maintenance\ExpiredPages;
use WPSCache\Support\AbstractFilesystemModule;

final class PageCache extends AbstractFilesystemModule implements Module, Purgeable
{
    /** Never turn missing static assets into cached HTML pages. */
    private const array IGNORED_EXTENSIONS = [
        'xml' => true, 'json' => true, 'map' => true, 'css' => true, 'js' => true,
        'png' => true, 'jpg' => true, 'jpeg' => true, 'gif' => true, 'ico' => true,
        'svg' => true, 'webp' => true, 'avif' => true, 'woff' => true, 'woff2' => true,
        'ttf' => true, 'eot' => true, 'otf' => true, 'txt' => true, 'md' => true, 'xsl' => true,
    ];
    private const string VARIANT = '/^index(?:-mobile|-tablet)?(?:-user-\d+-role-[a-z0-9_-]+)?(?:-[a-f0-9]{32})?\.html(?:\.gz|\.br|\.lock)?$/D';

    private readonly string $cacheDir;
    private ?string $file = null;
    private string $device = '';
    private bool $private = false;
    private bool $partial = false;

    public function __construct(Settings|array $settings, private readonly ?CacheBypass $cacheBypass = null)
    {
        parent::__construct($settings);
        $this->cacheDir = (defined('WPSC_CACHE_DIR') ? WPSC_CACHE_DIR : WP_CONTENT_DIR . '/cache/wps-cache/') . 'html/';
    }

    public function id(): string
    {
        return 'page';
    }

    public function cachesFeeds(): bool
    {
        return !empty($this->settings['cache_feeds']);
    }

    public function boot(): void
    {
        if ($this->file !== null) {
            return;
        }

        $this->file = $this->requestFile();
        if ($this->file !== null) {
            if ($this->private) {
                // Run the full WordPress request, including authentication, redirects,
                // permission checks and no-store headers, before considering template reuse.
                $templates = new PrivateTemplateCache($this->settings, $this->file, $this->cacheBypass);
                add_filter('template_include', [$templates, 'render'], PHP_INT_MAX);
                return;
            }
            if (is_multisite()) {
                // Defer the read until WordPress has selected the blog and its origin.
                $wpscSitePolicy = EarlyCacheConfig::policy(new Settings($this->settings));
                require WPSC_PLUGIN_DIR . 'includes/advanced-cache-template.php';
            }
            ob_start([$this, 'processOutput']);
        }
    }

    /** Resolve identity once, before WordPress can rewrite request parameters. */
    private function requestFile(): ?string
    {
        if (
            empty($this->settings['html_cache']) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' ||
            (defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON) ||
            (defined('DOING_AJAX') && DOING_AJAX) || (defined('WP_INSTALLING') && WP_INSTALLING) ||
            is_admin() || ResponsePolicy::hasCredentials() || $this->bypassResponse() ||
            isset($_SERVER['HTTP_RANGE']) || (isset($_SERVER['HTTP_CACHE_CONTROL'])
                && preg_match('/\bno-store\b/i', (string) $_SERVER['HTTP_CACHE_CONTROL']))
        ) {
            return null;
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (
            str_contains($uri, '/wp-admin') || str_contains($uri, '/wp-login.php') ||
            str_contains($uri, '/xmlrpc.php') || $this->containsSetting($uri, 'excluded_urls')
        ) {
            return null;
        }

        [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
        $authority = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $https = is_ssl();
        $origin = ($https ? 'https://' : 'http://') . $authority
            . (str_contains($authority, ':') ? '' : ($https ? ':443' : ':80'));
        if ($origin !== EarlyCacheConfig::origin()) {
            return null;
        }
        $directory = $this->relativeDirectory($authority, $path);
        if ($directory === null || isset(self::IGNORED_EXTENSIONS[strtolower(pathinfo($path, PATHINFO_EXTENSION))])) {
            return null;
        }

        $this->private = is_user_logged_in();
        $cookie = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
        $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (
            ($cookie !== '' && (
                (!$this->private && (str_contains($cookie, 'wordpress_logged_in_')
                    || (defined('LOGGED_IN_COOKIE') && LOGGED_IN_COOKIE !== '' && str_contains($cookie, LOGGED_IN_COOKIE)))) ||
                str_contains($cookie, 'wp-postpass_') || str_contains($cookie, 'comment_author_') ||
                (!empty($this->settings['woo_support']) && (
                    str_contains($cookie, 'woocommerce_items_in_cart') || str_contains($cookie, 'woocommerce_cart_hash') ||
                    str_contains($cookie, 'wp_woocommerce_session_')
                )) ||
                $this->containsSetting($cookie, 'cache_bypass_cookies')
            )) ||
            ($agent !== '' && $this->containsSetting($agent, 'cache_bypass_user_agents', true))
        ) {
            return null;
        }

        if (empty($this->settings['cache_feeds']) && preg_match('~/(?:feed|rss2?|atom|rdf)/?$|/feed/~i', $path)) {
            return null;
        }
        $query = $this->canonicalQuery($query);
        if ($query === null) {
            return null;
        }

        $this->device = DeviceClassifier::suffix($agent, (string) ($this->settings['cache_device_mode'] ?? 'mobile'));
        $suffix = $this->device;
        $root = $this->cacheDir;
        if ($this->private) {
            if (empty($this->settings['cache_logged_in_roles']) || str_contains($uri, '?') || $_GET !== []) {
                return null;
            }
            $root = self::privateDirectory();
            return $root === null ? null : $root . $directory . 'index' . $suffix;
        }

        return $root . $directory . 'index' . $suffix . ($query === '' ? '' : '-' . md5($query)) . '.html';
    }

    private function canonicalQuery(string $query): ?string
    {
        if ($query === '' && $_GET === []) {
            return '';
        }
        if (strlen($query) > QueryPolicy::MAX_LENGTH) {
            return null;
        }

        // WordPress may slash or extend $_GET. Hash the raw URI, as the reader does.
        parse_str($query, $parameters);
        $policy = new QueryPolicy($this->settings);
        if (
            (isset($parameters['s']) && empty($this->settings['cache_search'])) ||
            (isset($parameters['feed']) && empty($this->settings['cache_feeds'])) ||
            $policy->shouldBypass($parameters, $query) ||
            ($_GET !== $parameters && $policy->shouldBypass($_GET, $query))
        ) {
            return null;
        }

        return $policy->canonical($parameters);
    }

    private function relativeDirectory(string $host, string $path): ?string
    {
        $host = strtolower(explode(':', $host, 2)[0]);
        if (
            !preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*$/D', $host) ||
            strcasecmp((string) parse_url(home_url('/'), PHP_URL_HOST), $host) !== 0 ||
            !str_starts_with($path, '/') || str_starts_with($path, '//') ||
            preg_match('~[\\\\:\x00-\x1f]|/\.\.?(?:/|$)~', $path)
        ) {
            return null;
        }

        return $host . rtrim($path, '/') . '/';
    }

    private function containsSetting(string $value, string $key, bool $ignoreCase = false): bool
    {
        foreach ((array) ($this->settings[$key] ?? []) as $fragment) {
            if (!is_string($fragment) || $fragment === '') {
                continue;
            }

            if ($ignoreCase ? stripos($value, $fragment) !== false : str_contains($value, $fragment)) {
                return true;
            }
        }
        return false;
    }

    public static function isVariant(string $name): bool
    {
        return preg_match(self::VARIANT, $name) === 1;
    }

    public static function privateDirectory(): ?string
    {
        if (!defined('WPSC_PRIVATE_CACHE_DIR') || !is_string(WPSC_PRIVATE_CACHE_DIR)
            || !preg_match('~^(?:/|[A-Za-z]:[/\\\\])~', WPSC_PRIVATE_CACHE_DIR)) {
            return null;
        }

        $directory = realpath((string) WPSC_PRIVATE_CACHE_DIR);
        if ($directory === false || !is_dir($directory) || dirname($directory) === $directory) {
            return null;
        }

        $directory .= DIRECTORY_SEPARATOR;
        foreach ([ABSPATH, WP_CONTENT_DIR, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
            $resolved = $root !== '' ? realpath($root) : false;
            if ($resolved === false) {
                continue;
            }
            $public = rtrim($resolved, '/\\') . DIRECTORY_SEPARATOR;
            $length = min(strlen($directory), strlen($public));
            if ((DIRECTORY_SEPARATOR === '\\' ? strncasecmp($directory, $public, $length)
                : strncmp($directory, $public, $length)) === 0) {
                return null;
            }
        }

        return $directory;
    }

    /** A plugin can mark the response private after the initial request check. */
    private function bypassResponse(): bool
    {
        return (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)
            || (defined('REST_REQUEST') && REST_REQUEST)
            || ($this->cacheBypass?->shouldBypass() ?? false);
    }

    public function processOutput(string $buffer, int $phase = PHP_OUTPUT_HANDLER_FINAL): string
    {
        // Streaming responses can invoke this callback repeatedly. Never cache just the tail.
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0 || ($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
            $this->partial = true;
            return $buffer;
        }

        if (
            $this->partial || $buffer === '' || http_response_code() !== 200 ||
            $this->bypassResponse() || headers_sent() ||
            (empty($this->settings['cache_search']) && function_exists('did_action') && did_action('wp') && is_search())
        ) {
            return $buffer;
        }

        $this->file ??= $this->requestFile();
        if ($this->file === null || $this->private || is_user_logged_in()) {
            return $buffer;
        }
        $feed = stripos($buffer, '</html>') === false;
        if ($feed && (empty($this->settings['cache_feeds']) ||
            (stripos($buffer, '</rss>') === false && stripos($buffer, '</feed>') === false
                && stripos($buffer, '</rdf:RDF>') === false))) {
            return $buffer;
        }

        $ttl = max(60, min(31536000, (int) ($this->settings['cache_lifetime'] ?? 3600)));
        foreach (headers_list() as $header) {
            if (!ResponsePolicy::supportsPageHeader($header, $ttl, $feed)) {
                return $buffer;
            }
        }

        $content = $buffer . sprintf(
            "\n<!-- WPS Cache: %s (%s) -->",
            gmdate('Y-m-d H:i:s'),
            $this->device === '' ? 'Desktop' : ucfirst(substr($this->device, 1)),
        );
        if (!$this->writeCacheFile($this->file, $content)) {
            return $buffer;
        }

        // Only a successful, complete response can be a public MISS. Redirects and
        // late opt-outs are still possible when WordPress runs the send_headers hook.
        $this->sendMissHeaders($ttl);
        if (!empty($this->settings['enable_metrics'])) {
            $this->recordMiss();
        }

        return $content;
    }

    private function writeCacheFile(string $file, string $content): bool
    {
        if (!$this->ensureDirectory(dirname($file)) || is_link($file . '.lock')) {
            return false;
        }
        // The stale reader's marker also serializes concurrent writers. A losing
        // request can send its own HTML immediately without duplicating compression.
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            return false;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return false;
        }
        try {
            // Previous encodings must disappear before publishing a new identity.
            foreach (['.gz', '.br'] as $extension) {
                if (is_file($file . $extension) && !@unlink($file . $extension)) {
                    return false;
                }
            }
            if (!AtomicFileWriter::cache($file, $content)) {
                return false;
            }
            if (function_exists('gzencode') && is_string($gzip = gzencode($content, 6))) {
                AtomicFileWriter::cache($file . '.gz', $gzip);
                unset($gzip);
            }
            if (function_exists('brotli_compress') && is_string($brotli = brotli_compress($content, 4))) {
                AtomicFileWriter::cache($file . '.br', $brotli);
            }
            return true;
        } finally {
            @unlink($file . '.lock');
            fclose($lock);
        }
    }

    private function recordMiss(): void
    {
        $path = dirname($this->cacheDir) . '/page-metrics.json';
        $handle = @fopen($path, 'r+b') ?: @fopen($path, 'c+b');
        if ($handle === false) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return;
            }

            $raw = (string) stream_get_contents($handle);
            $metrics = json_decode($raw, true);
            $metrics = is_array($metrics) ? $metrics : [];
            $metrics['misses'] = (int) ($metrics['misses'] ?? 0) + 1;
            $metrics['last_miss'] = time();
            rewind($handle);
            $json = (string) json_encode($metrics);
            if (fwrite($handle, $json) === strlen($json) && strlen($json) < strlen($raw)) {
                ftruncate($handle, strlen($json));
            }
        } finally {
            fclose($handle);
        }
    }

    private function sendMissHeaders(int $ttl): void
    {
        header('Cache-Control: public, max-age=' . $ttl);
        header('X-WPS-Cache: MISS');
        $shared = ($this->settings['cache_device_mode'] ?? 'mobile') === 'shared';
        header('Vary: Accept-Encoding, Cookie' . ($shared ? '' : ', User-Agent'), false);
    }

    public function purge(): void
    {
        if (is_multisite() && !is_network_admin()) {
            // Share the maintenance walker's path exclusions for nested sites.
            (new ExpiredPages(new Settings($this->settings), true))->sweep([], PHP_INT_MAX);
            return;
        }
        $this->recursiveDelete($this->cacheDir);
        self::purgePrivate();
    }

    public static function purgePrivate(): void
    {
        // A user-configured private directory may contain unrelated files.
        $private = self::privateDirectory();
        if ($private === null || !is_readable($private)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($private, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($files as $file) {
            if (!$file->isLink() && str_contains($file->getFilename(), '-user-') && self::isVariant($file->getFilename())) {
                @unlink($file->getPathname());
            }
        }
    }

    /** Invalidate numeric archive pages while leaving independent child URLs intact. */
    public function purgePagination(string $url): bool
    {
        $base = (string) ($GLOBALS['wp_rewrite']->pagination_base ?? 'page');
        $parsed = parse_url($url);
        if (!isset($parsed['host']) || !preg_match('~^[\w-]+$~D', $base)) {
            return false;
        }
        $path = rtrim($parsed['path'] ?? '/', '/') . '/' . $base . '/';
        $directory = $this->relativeDirectory($parsed['host'], $path);
        if ($directory === null) {
            return false;
        }

        $numbers = [];
        foreach ([$this->cacheDir, self::privateDirectory()] as $root) {
            if ($root === null || !is_dir($root . $directory) || is_link(rtrim($root . $directory, '/'))) {
                continue;
            }
            foreach (new FilesystemIterator($root . $directory) as $entry) {
                if (ctype_digit($entry->getFilename()) && !$entry->isLink() && $entry->isDir()) {
                    $numbers[$entry->getFilename()] = true;
                }
            }
        }

        $success = true;
        foreach ($numbers as $number => $_) {
            $success = $this->purgeUrl($path . $number . '/') && $success;
        }
        return $success;
    }

    /** Remove this URL's variants only. Child directories represent independent pages. */
    public function purgeUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if ($parsed === false) {
            return false;
        }

        $host = $parsed['host'] ?? (string) parse_url(home_url('/'), PHP_URL_HOST);
        $directory = $this->relativeDirectory($host, $parsed['path'] ?? '/');
        if ($directory === null) {
            return false;
        }

        $success = true;
        foreach ([$this->cacheDir, self::privateDirectory()] as $root) {
            if ($root === null || !is_dir($root . $directory)) {
                continue;
            }

            $target = realpath($root . $directory);
            $base = realpath($root);
            if ($target === false || $base === false || !str_starts_with($target, $base . DIRECTORY_SEPARATOR)) {
                $success = false;
                continue;
            }

            foreach (new FilesystemIterator($target) as $entry) {
                $name = $entry->getFilename();
                if ($root !== $this->cacheDir && !str_contains($name, '-user-')) {
                    continue;
                }
                if (self::isVariant($name) && !$entry->isDir() && !@unlink($entry->getPathname())) {
                    $success = false;
                }
            }
        }

        do_action('wpsc_url_purged', $url);
        return $success;
    }
}
