<?php

declare(strict_types=1);

namespace WPSCache\Cache\Object;

/** Cache the small filter lists on admin screens, never the underlying posts or permissions. */
final class AdminListCache
{
    private const string GROUP = 'wpsc-admin-lists';
    private const int TTL = 900;

    public function boot(): void
    {
        add_filter('pre_get_available_post_mime_types', [$this, 'mimeTypes'], PHP_INT_MAX, 2);
        add_filter('media_library_months_with_files', [$this, 'mediaMonths'], PHP_INT_MAX);
        add_filter('pre_months_dropdown_query', [$this, 'listMonths'], PHP_INT_MAX, 2);
        add_action('load-edit.php', [$this, 'bootPostCounts']);
    }

    public function bootPostCounts(): void
    {
        // WordPress 7.2+ provides a short circuit and still runs wp_count_posts filters.
        add_filter('pre_wp_count_posts', [$this, 'postCounts'], PHP_INT_MAX, 3);
    }

    public function postCounts(mixed $value, string $type, string $perm): mixed
    {
        if ($value !== null || !in_array($perm, ['', 'readable'], true) || !is_user_logged_in()
            || !empty($GLOBALS['_wp_suspend_cache_invalidation']) || wp_suspend_cache_addition()) {
            return $value;
        }

        // Respect core's private-post permission check and any existing request-local result.
        $coreKey = _count_posts_cache_key($type, $perm);
        wp_cache_get($coreKey, 'counts', false, $found);
        if ($found) {
            return $value;
        }
        $key = get_current_user_id() . ':status:' . $coreKey;
        $stamp = wp_cache_get_last_changed('posts');
        $counts = self::read($key, $stamp);
        if ($counts !== null) {
            return (object) $counts;
        }

        // Only persist the raw counts that core just put in its non-persistent
        // group. Never cache another provider's override or filtered display values.
        $capture = static function ($result, $postType, $permission) use (&$capture, $type, $perm, $coreKey, $key, $stamp) {
            if ($postType === $type && $permission === $perm) {
                remove_filter('wp_count_posts', $capture, PHP_INT_MIN);
                $raw = wp_cache_get($coreKey, 'counts');
                if ($raw instanceof \stdClass && $raw == $result) {
                    self::save($key, $stamp, (array) $raw);
                }
            }
            return $result;
        };
        add_filter('wp_count_posts', $capture, PHP_INT_MIN, 3);
        return null;
    }

    public function mimeTypes(mixed $value, string $type): mixed
    {
        if ($value !== null || $type !== 'attachment') {
            return $value;
        }
        global $wpdb;
        return $this->lookup('attachment:mime', static fn() => $wpdb->get_col(
            "SELECT DISTINCT post_mime_type FROM $wpdb->posts WHERE post_type = 'attachment' AND post_mime_type != ''"
        ));
    }

    public function mediaMonths(mixed $value): mixed
    {
        if ($value !== null) {
            return $value;
        }
        // The media modal includes all attachment statuses. Core adds localized labels later.
        global $wpdb;
        return $this->lookup('attachment:modal', static fn() => $wpdb->get_results(
            "SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month
             FROM $wpdb->posts WHERE post_type = 'attachment' ORDER BY post_date DESC"
        ));
    }

    public function listMonths(mixed $value, string $type): mixed
    {
        if ($value !== false || !post_type_exists($type)) {
            return $value;
        }
        $trash = ($_GET['post_status'] ?? '') === 'trash';
        $name = $type . ($trash ? ':trash' : ':list');
        $key = get_current_user_id() . ':' . $name;
        $stamp = wp_cache_get_last_changed('posts');
        $cached = self::read($key, $stamp);
        if ($cached !== null) {
            return $cached;
        }

        // Let WP_List_Table handle status conditions. Capture its raw result once,
        // before any downstream display filters, and never cache another provider's override.
        $capture = static function ($rows, $postType) use (&$capture, $type, $key, $stamp) {
            remove_filter('months_dropdown_results', $capture, PHP_INT_MIN);
            if ($postType === $type) {
                self::save($key, $stamp, $rows);
            }
            return $rows;
        };
        add_filter('months_dropdown_results', $capture, PHP_INT_MIN, 2);
        return false;
    }

    private function lookup(string $name, callable $query): mixed
    {
        $key = get_current_user_id() . ':' . $name;
        $stamp = wp_cache_get_last_changed('posts');
        $cached = self::read($key, $stamp);
        if ($cached !== null) {
            return $cached;
        }
        $rows = $query();
        self::save($key, $stamp, $rows);
        return $rows;
    }

    private static function read(string $key, string $stamp): ?array
    {
        $entry = wp_cache_get($key, self::GROUP);
        if (!is_array($entry) || ($entry['stamp'] ?? null) !== $stamp || !is_array($entry['rows'] ?? null)) {
            return null;
        }
        return self::copyRows($entry['rows']);
    }

    private static function save(string $key, string $stamp, mixed $rows): void
    {
        global $wpdb;
        if (is_array($rows) && !$wpdb->last_error) {
            // Reuse a bounded key across edits. A concurrent old result keeps its original stamp.
            wp_cache_set($key, ['stamp' => $stamp, 'rows' => self::copyRows($rows)], self::GROUP, self::TTL);
        }
    }

    private static function copyRows(array $rows): array
    {
        // Core adds localized text to the month objects. Never share those mutations.
        foreach ($rows as $i => $row) {
            if (is_object($row)) {
                $rows[$i] = clone $row;
            }
        }
        return $rows;
    }
}
