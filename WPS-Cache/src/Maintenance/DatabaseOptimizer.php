<?php

declare(strict_types=1);

namespace WPSCache\Maintenance;

use WPSCache\Scheduling\CronHooks;

/** Batched cleanup. Only the named operations below can supply query fragments. */
final readonly class DatabaseOptimizer
{
    // Match WordPress's wp_delete_auto_drafts() grace period.
    private const string OLD_AUTO_DRAFT = "post_status = 'auto-draft' AND post_date < DATE_SUB(NOW(), INTERVAL 7 DAY) AND post_type <> 'attachment'";
    private const string TRASHED_POST = "post_status = 'trash' AND post_type <> 'attachment'";

    private const array POST_FILTERS = [
        'revisions' => "post_type = 'revision'",
        'auto_drafts' => self::OLD_AUTO_DRAFT,
        'trashed_posts' => self::TRASHED_POST,
    ];
    private const array COMMENT_FILTERS = [
        'spam_comments' => "'spam'",
        'trashed_comments' => "'trash'",
    ];

    public const array ITEMS = [
        "revisions" => "Post Revisions",
        "auto_drafts" => "Auto Drafts Older Than 7 Days",
        "trashed_posts" => "Trashed Posts",
        "spam_comments" => "Spam Comments",
        "trashed_comments" => "Trashed Comments",
        "expired_transients" => "Expired Transients",
        "all_transients" => "All Transients",
        "optimize_tables" => "Optimize Tables",
        "orphan_postmeta" => "Orphaned Post Metadata",
        "orphan_commentmeta" => "Orphaned Comment Metadata",
        "orphan_termmeta" => "Orphaned Term Metadata",
        "orphan_usermeta" => "Orphaned User Metadata",
    ];

    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    /** @return array<string, string> A site admin must not clean shared network user data. */
    public static function availableItems(): array
    {
        $items = self::ITEMS;
        if (is_multisite() || defined('CUSTOM_USER_META_TABLE') || defined('CUSTOM_USER_TABLE')) {
            unset($items['orphan_usermeta']);
        }
        return $items;
    }

    /** @return array<string, int|string|false> */
    public function getStats(): array
    {
        global $wpdb;
        $stats = [];

        // Posts (Revisions, Auto Drafts, Trashed)
        $posts = $wpdb->get_row(
            "SELECT
                SUM(CASE WHEN post_type = 'revision' THEN 1 ELSE 0 END) as revisions,
                SUM(CASE WHEN " . self::OLD_AUTO_DRAFT . " THEN 1 ELSE 0 END) as auto_drafts,
                SUM(CASE WHEN " . self::TRASHED_POST . " THEN 1 ELSE 0 END) as trashed_posts
             FROM $wpdb->posts
             WHERE post_type = 'revision' OR post_status IN ('auto-draft', 'trash')"
        );

        $stats["revisions"] = (int) ($posts->revisions ?? 0);
        $stats["auto_drafts"] = (int) ($posts->auto_drafts ?? 0);
        $stats["trashed_posts"] = (int) ($posts->trashed_posts ?? 0);

        // Comments (Spam, Trash)
        $comments = $wpdb->get_row(
            "SELECT
                SUM(CASE WHEN comment_approved = 'spam' THEN 1 ELSE 0 END) as spam_comments,
                SUM(CASE WHEN comment_approved = 'trash' THEN 1 ELSE 0 END) as trashed_comments
             FROM $wpdb->comments
             WHERE comment_approved IN ('spam', 'trash')"
        );

        $stats["spam_comments"] = (int) ($comments->spam_comments ?? 0);
        $stats["trashed_comments"] = (int) ($comments->trashed_comments ?? 0);

        // A timeout row isn't a second transient. Keep the total count index-only.
        $expired = $values = [];
        foreach ($this->transientPrefixes() as $prefix) {
            $timeout = $prefix . 'timeout\_';
            $expired[] = "option_name LIKE '$timeout%'";
            $values[] = "(option_name LIKE '$prefix%' AND option_name NOT LIKE '$timeout%')";
        }
        $stats['expired_transients'] = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $wpdb->options WHERE (" . implode(' OR ', $expired) . ') AND option_value < ' . time()
        );
        $stats['all_transients'] = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $wpdb->options WHERE " . implode(' OR ', $values)
        );

        // Overhead
        $stats['optimize_tables'] = $this->getTableOverhead($wpdb);
        foreach ($this->orphanTables($wpdb) as $key => [$tables]) {
            $stats[$key] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $tables");
        }
        return $stats + array_fill_keys(array_keys(self::availableItems()), 0);
    }

    /** @return list<string> SQL LIKE prefixes for this site's options table. */
    private function transientPrefixes(): array
    {
        return is_multisite() ? ['\_transient\_'] : ['\_transient\_', '\_site\_transient\_'];
    }

    /** @return array<string, array{string, string}> Shared by reporting and deletion. */
    private function orphanTables(object $wpdb): array
    {
        $tables = [];
        foreach ([
            'post' => ['posts', 'ID'],
            'comment' => ['comments', 'comment_ID'],
            'term' => ['terms', 'term_id'],
            'user' => ['users', 'ID'],
        ] as $type => [$parent, $key]) {
            $meta = $type . 'meta';
            if (isset($wpdb->$meta, $wpdb->$parent, self::availableItems()['orphan_' . $meta])) {
                $tables['orphan_' . $meta] = [
                    "{$wpdb->$meta} m LEFT JOIN {$wpdb->$parent} p ON m.{$type}_id=p.$key WHERE p.$key IS NULL",
                    $type,
                ];
            }
        }
        return $tables;
    }

    private function tableStatus(object $wpdb): string
    {
        // A prefix match on a main site would include every subsite's tables.
        $names = $wpdb->tables(is_multisite() || defined('CUSTOM_USER_TABLE') || defined('CUSTOM_USER_META_TABLE') ? 'blog' : 'all');
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));
        return $wpdb->prepare("SHOW TABLE STATUS WHERE Name IN ($placeholders) AND Data_free > 0", array_values($names));
    }

    private function getTableOverhead(object $wpdb): string|false
    {
        $tables = $wpdb->get_results($this->tableStatus($wpdb));
        return size_format(array_sum(array_column($tables ?? [], 'Data_free')));
    }

    /** @param list<string> $items */
    public function processCleanup(array $items): int
    {
        $selected = array_intersect_key(self::availableItems(), array_fill_keys($items, true));
        $this->clean($selected, false);
        return count($selected);
    }

    /** @param array<string, string> $selected Returns true if another scheduled pass is needed. */
    private function clean(array $selected, bool $scheduled): bool
    {
        global $wpdb;
        if ($selected === []) {
            return false;
        }
        $more = false;
        $posts = array_intersect_key(self::POST_FILTERS, $selected);
        if ($posts !== []) {
            $more = $this->deleteContent($wpdb->posts, 'ID', implode(' OR ', $posts), $scheduled);
        }
        $comments = array_intersect_key(self::COMMENT_FILTERS, $selected);
        if ($comments !== []) {
            $where = 'comment_approved IN (' . implode(', ', $comments) . ')';
            $more = $this->deleteContent($wpdb->comments, 'comment_ID', $where, $scheduled) || $more;
        }

        if (isset($selected['all_transients']) || isset($selected['expired_transients'])) {
            $more = $this->deleteTransients(isset($selected['all_transients']), $scheduled) || $more;
        }
        foreach (array_intersect_key($this->orphanTables($wpdb), $selected) as [$tables, $type]) {
            $more = $this->deleteOrphans($tables, $type, $scheduled) || $more;
        }
        // Rebuild tables only once, after all deletion batches finish.
        if (!$more && isset($selected['optimize_tables'])) {
            $tables = $wpdb->get_col($this->tableStatus($wpdb));
            $this->checkRead();
            foreach ($tables as $table) {
                $results = $wpdb->get_results($wpdb->prepare('OPTIMIZE TABLE %i', $table));
                $this->checkRead();
                foreach ($results as $result) {
                    if ($result->Msg_type === 'error') {
                        throw new \RuntimeException('A WordPress table could not be optimized.');
                    }
                }
            }
        }
        return $more;
    }

    /** Core reassigns children, updates term counts, runs deletion hooks and clears object caches. */
    private function deleteContent(string $table, string $id, string $where, bool $scheduled): bool
    {
        global $wpdb;
        $cursor = 0;
        do {
            $ids = $wpdb->get_col("SELECT $id FROM $table WHERE $id > $cursor AND ($where) ORDER BY $id LIMIT 50");
            $this->checkRead();
            $deleted = false;
            foreach ($ids as $value) {
                $cursor = (int) $value;
                // Earlier deletion hooks or an editor may have restored this item.
                $eligible = $wpdb->get_var("SELECT $id FROM $table WHERE $id = $cursor AND ($where)");
                $this->checkRead();
                if ($eligible === null) {
                    continue;
                }
                $result = $id === 'ID' ? wp_delete_post($cursor, true) : wp_delete_comment($cursor, true);
                if (!$result && $wpdb->last_error !== '') {
                    throw new \RuntimeException('A content deletion failed.');
                }
                $deleted = $deleted || (bool) $result;
            }
            if ($scheduled) {
                return $deleted && count($ids) === 50;
            }
        } while (count($ids) === 50);
        return false;
    }

    private function deleteTransients(bool $all, bool $scheduled): bool
    {
        global $wpdb;
        $now = time();
        $more = false;
        $removed = 0;
        try {
            foreach ($this->transientPrefixes() as $pattern) {
                $prefix = str_replace('\\', '', $pattern);
                $timeout = $pattern . 'timeout\_';
                $where = $all ? "a.option_name LIKE '$pattern%'" : "a.option_name LIKE '$timeout%' AND a.option_value < $now";
                $valueName = "CONCAT('$prefix', SUBSTRING(a.option_name, " . (strlen($prefix) + 9) . '))';
                $timeoutName = "CONCAT('{$prefix}timeout_', SUBSTRING(a.option_name, " . (strlen($prefix) + 1) . '))';
                $paired = $all ? "IF(a.option_name LIKE '$timeout%', $valueName, $timeoutName)" : $valueName;
                $cursor = 0;
                do {
                    $ids = $wpdb->get_col("SELECT a.option_id FROM $wpdb->options a
                        WHERE a.option_id > $cursor AND $where ORDER BY a.option_id LIMIT 250");
                    $this->checkRead();
                    if (!$ids) {
                        break;
                    }
                    $cursor = (int) end($ids);
                    $list = implode(',', array_map('intval', $ids));
                    // Remove the timeout and value atomically, even at a batch boundary.
                    $count = $this->execute("DELETE a,b FROM $wpdb->options a LEFT JOIN $wpdb->options b
                        ON b.option_name = $paired WHERE a.option_id IN ($list) AND $where");
                    $removed += $count;
                    if ($scheduled) {
                        $more = $more || ($count > 0 && count($ids) === 250);
                        break;
                    }
                } while (count($ids) === 250);
            }
        } finally {
            if ($removed > 0 && !wp_using_ext_object_cache()) {
                wp_cache_flush_group('options');
            }
        }
        return $more;
    }

    private function deleteOrphans(string $tables, string $type, bool $scheduled): bool
    {
        global $wpdb;
        $key = $type === 'user' ? 'umeta_id' : 'meta_id';
        $cursor = 0;
        do {
            $rows = $wpdb->get_results("SELECT m.$key AS row_id, m.{$type}_id AS owner_id FROM $tables
                AND m.$key > $cursor ORDER BY m.$key LIMIT 250");
            $this->checkRead();
            if (!$rows) {
                return false;
            }

            $cursor = (int) end($rows)->row_id;
            $ids = implode(',', array_map('intval', array_column($rows, 'row_id')));
            $count = $this->execute("DELETE m FROM $tables AND m.$key IN ($ids)");
            if ($count > 0) {
                $owners = array_unique(array_map('intval', array_column($rows, 'owner_id')));
                wp_cache_delete_multiple(array_values($owners), $type . '_meta');
            }
            if ($scheduled) {
                return $count > 0 && count($rows) === 250;
            }
        } while (count($rows) === 250);
        return false;
    }

    private function checkRead(): void
    {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not read the database maintenance batch.');
        }
    }

    private function execute(string $sql): int
    {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) {
            throw new \RuntimeException('A database maintenance query failed.');
        }
        return (int) $result;
    }

    public function runScheduledCleanup(): void
    {
        if (($this->settings['db_schedule'] ?? 'disabled') === 'disabled') {
            return;
        }
        $selected = array_filter(self::availableItems(), fn(string $key): bool => !empty($this->settings['db_clean_' . $key]), ARRAY_FILTER_USE_KEY);
        try {
            if ($this->clean($selected, true) && wp_next_scheduled(CronHooks::DATABASE_BATCH) === false) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS, CronHooks::DATABASE_BATCH);
            }
        } catch (\RuntimeException) {
            // A failed operation must not stall unrelated cron events or spin on retries.
            error_log('[WPS-Cache] Scheduled database cleanup failed. The next regular run will retry.');
        }
    }
}
