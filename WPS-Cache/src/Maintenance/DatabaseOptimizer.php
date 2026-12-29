<?php

declare(strict_types=1);

namespace WPSCache\Maintenance;

/** Batched cleanup. Only the named operations below can supply query fragments. */
final readonly class DatabaseOptimizer
{
    // Match WordPress's wp_delete_auto_drafts() grace period.
    private const string OLD_AUTO_DRAFT = "post_status = 'auto-draft' AND post_date < DATE_SUB(NOW(), INTERVAL 7 DAY)";

    private const array POST_FILTERS = [
        'revisions' => "a.post_type = 'revision'",
        'auto_drafts' => self::OLD_AUTO_DRAFT,
        'trashed_posts' => "a.post_status = 'trash'",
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
                SUM(CASE WHEN post_status = 'trash' THEN 1 ELSE 0 END) as trashed_posts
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

        // Keep the total count index-only. Only expiration checks need the value column.
        $time = time();

        $expired_count = $wpdb->get_var(
            "SELECT COUNT(*) FROM $wpdb->options
             WHERE (option_name LIKE '\_transient\_timeout\_%' OR option_name LIKE '\_site\_transient\_timeout\_%')
             AND option_value < '$time'"
        );

        $total_count = $wpdb->get_var(
            "SELECT COUNT(*) FROM $wpdb->options
             WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'"
        );

        $stats["expired_transients"] = (int) $expired_count;
        $stats["all_transients"] = (int) $total_count;

        // Overhead
        $stats['optimize_tables'] = $this->getTableOverhead($wpdb);
        foreach ($this->orphanTables($wpdb) as $key => $tables) {
            $stats[$key] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $tables");
        }
        return $stats + array_fill_keys(array_keys(self::ITEMS), 0);
    }

    /** @return array<string, string> Shared by reporting and deletion. */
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
            if (isset($wpdb->$meta, $wpdb->$parent)) {
                $tables['orphan_' . $meta] = "{$wpdb->$meta} m LEFT JOIN {$wpdb->$parent} p ON m.{$type}_id=p.$key WHERE p.$key IS NULL";
            }
        }
        return $tables;
    }

    private function tableStatus(object $wpdb): string
    {
        $like = $wpdb->esc_like($wpdb->prefix) . '%';
        return $wpdb->prepare('SHOW TABLE STATUS WHERE Name LIKE %s AND Data_free > 0', $like);
    }

    private function getTableOverhead(object $wpdb): string|false
    {
        $tables = $wpdb->get_results($this->tableStatus($wpdb));
        return size_format(array_sum(array_column($tables, 'Data_free')));
    }

    /** @param list<string> $items */
    public function processCleanup(array $items): int
    {
        global $wpdb;
        $selected = array_intersect_key(self::ITEMS, array_fill_keys($items, true));
        if ($selected === []) {
            return 0;
        }

        $posts = array_intersect_key(self::POST_FILTERS, $selected);
        if ($posts !== []) {
            $where = implode(' OR ', $posts);
            $this->deleteContent(
                "$wpdb->posts a", 'a.ID', $where,
                "DELETE a,b,c FROM $wpdb->posts a
                 LEFT JOIN $wpdb->term_relationships b ON a.ID = b.object_id
                 LEFT JOIN $wpdb->postmeta c ON a.ID = c.post_id",
                'posts', 'post_meta',
            );
        }

        $comments = array_intersect_key(self::COMMENT_FILTERS, $selected);
        if ($comments !== []) {
            $types = implode(', ', $comments);
            $this->deleteContent(
                "$wpdb->comments c", 'c.comment_ID', "c.comment_approved IN ($types)",
                "DELETE c,m FROM $wpdb->comments c
                 LEFT JOIN $wpdb->commentmeta m ON c.comment_ID = m.comment_id",
                'comment', 'comment_meta',
            );
        }

        $removed = 0;
        // Full cleanup already covers the expired subset.
        if (isset($selected['all_transients'])) {
            $removed += $this->execute("DELETE FROM $wpdb->options WHERE option_name LIKE '\_transient\_%'");
            $removed += $this->execute("DELETE FROM $wpdb->options WHERE option_name LIKE '\_site\_transient\_%'");
        } elseif (isset($selected['expired_transients'])) {
            $now = time();
            foreach (['_transient_', '_site_transient_'] as $prefix) {
                $timeout = $prefix . 'timeout_';
                $pattern = str_replace('_', '\_', $timeout) . '%';
                $start = strlen($timeout) + 1;
                // Always remove the paired value, otherwise it becomes permanent.
                $removed += $this->execute("DELETE a,b FROM $wpdb->options a LEFT JOIN $wpdb->options b
                    ON b.option_name = CONCAT('$prefix', SUBSTRING(a.option_name, $start))
                    WHERE a.option_name LIKE '$pattern' AND a.option_value < '$now'");
            }
        }

        if ($removed > 0 && !wp_using_ext_object_cache()) {
            // Database-backed transient options also live in the current request.
            wp_cache_flush_group('options');
        }

        foreach (array_intersect_key($this->orphanTables($wpdb), $selected) as $tables) {
            $this->execute("DELETE m FROM $tables");
        }
        if (isset($selected['optimize_tables'])) {
            $tables = $wpdb->get_col($this->tableStatus($wpdb));
            foreach (array_chunk($tables, 20) as $chunk) {
                $names = array_map(static fn(string $name): string => $wpdb->prepare('%i', $name), $chunk);
                $this->execute('OPTIMIZE TABLE ' . implode(', ', $names));
            }
        }
        return count($selected);
    }

    /** Select bounded batches so we can invalidate exactly the affected objects. */
    private function deleteContent(
        string $table,
        string $id,
        string $where,
        string $delete,
        string $group,
        string $metaGroup,
    ): void {
        global $wpdb;

        $cursor = 0;
        do {
            $ids = $wpdb->get_col("SELECT $id FROM $table WHERE $id > $cursor AND ($where) ORDER BY $id LIMIT 250");
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Could not read the database maintenance batch.');
            }
            if (!$ids) {
                return;
            }

            $ids = array_map('intval', $ids);
            $cursor = end($ids);
            $list = implode(',', $ids);
            // Recheck the status in case an editor restored a post since the SELECT.
            if ($this->execute("$delete WHERE $id IN ($list) AND ($where)") > 0) {
                wp_cache_delete_multiple($ids, $group);
                wp_cache_delete_multiple($ids, $metaGroup);
                wp_cache_set_last_changed($group);
            }
        } while (count($ids) === 250);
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
        $items = array_filter(array_keys(self::ITEMS), fn(string $key): bool => !empty($this->settings['db_clean_' . $key]));
        $this->processCleanup(array_values($items));
    }
}
