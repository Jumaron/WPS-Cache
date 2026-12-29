<?php

declare(strict_types=1);

namespace WPSCache\Cache\Page;

use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Integration\WooCommerce\CacheBypass;

/** Opt-in reuse of template work within a single WordPress login, never an early HTTP hit. */
final readonly class PrivateTemplateCache
{
    private const int MAX_BYTES = 2097152;

    /** @param array<string, mixed> $settings */
    public function __construct(
        private array $settings,
        private string $prefix,
        private ?CacheBypass $commerce,
    ) {
    }

    public function render(mixed $template): mixed
    {
        if (!is_string($template) || $template === '' || !is_singular() || is_preview()
            || is_feed() || is_embed() || !is_user_logged_in() || !$this->eligible()) {
            return $template;
        }
        $post = get_queried_object();
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !is_post_publicly_viewable($post) || !apply_filters('wpsc_cache_private_template', true, $post)) {
            return $template;
        }

        $user = wp_get_current_user();
        $token = wp_get_session_token();
        $role = sanitize_key((string) ($user->roles[0] ?? ''));
        if ($user->ID <= 0 || $token === '' || $role === '' || !in_array($role, $this->settings['cache_logged_in_roles'], true)) {
            return $template;
        }

        // Never put credentials into a path. Changes in permissions, session,
        // locale, nonce period or the selected template invalidate the snapshot.
        $identity = serialize([
            $token, $_SERVER['HTTP_COOKIE'] ?? '', $user->allcaps, wp_nonce_tick(), get_locale(),
            $post->ID, $post->post_modified_gmt, $template, @filemtime($template),
        ]);
        $key = substr(hash_hmac('sha256', $identity, wp_salt('nonce')), 0, 32);
        $file = "{$this->prefix}-user-{$user->ID}-role-{$role}-{$key}.html";
        $root = PageCache::privateDirectory();
        if ($root === null || !$this->insideRoot(dirname($file), $root) || is_link($file)) {
            return $template;
        }

        $modified = @filemtime($file);
        $ttl = min(300, max(1, (int) ($this->settings['cache_lifetime'] ?? 300)));
        if ($modified !== false && $modified > time() - $ttl) {
            $html = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
            if (is_string($html) && strlen($html) <= self::MAX_BYTES && stripos($html, '</html>') !== false) {
                nocache_headers();
                header('X-WPS-Cache: PRIVATE-HIT');
                echo $html;
                return '';
            }
        }

        $complete = true;
        ob_start(function (string $html, int $phase) use ($file, $user, $token, &$complete): string {
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0 || ($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
                $complete = false;
            }
            if ($complete && strlen($html) <= self::MAX_BYTES && stripos($html, '</html>') !== false
                && $this->eligible() && get_current_user_id() === $user->ID && wp_get_session_token() === $token
                && AtomicFileWriter::replace($file, $html, 0600)) {
                nocache_headers();
                header('X-WPS-Cache: PRIVATE-MISS');
            }
            return $html;
        });
        return $template;
    }

    private function eligible(): bool
    {
        if (headers_sent() || http_response_code() !== 200 || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)
            || ($this->commerce?->shouldBypass() ?? false)) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (preg_match('/^(?:Set-Cookie|Location|Content-Encoding|Content-Disposition):/i', $header)) {
                return false;
            }
        }
        return true;
    }

    /** Do not follow a symlink out of the operator's private directory, even on first write. */
    private function insideRoot(string $directory, string $root): bool
    {
        while (!is_dir($directory)) {
            if (is_link($directory) || dirname($directory) === $directory) {
                return false;
            }
            $directory = dirname($directory);
        }
        $resolved = realpath($directory);
        return $resolved !== false && str_starts_with($resolved . DIRECTORY_SEPARATOR, $root);
    }
}
