<?php

declare(strict_types=1);

namespace WPSCache\Maintenance;

// Keep deletion doubles local to the maintenance namespace.
function wp_delete_post(int $id, bool $force): object
{
    $GLOBALS['wpdb']->deletedPosts[] = [$id, $force];
    return (object) ['ID' => $id];
}

function wp_delete_comment(int $id, bool $force): bool
{
    $GLOBALS['wpdb']->deletedComments[] = [$id, $force];
    return true;
}

function is_multisite(): bool
{
    return !empty($GLOBALS['wpdb']->network);
}

function get_sites(array $args): array
{
    return [(object) ['path' => '/'], (object) ['path' => '/other/']];
}

namespace WPSCache\Tests\Unit\Maintenance;

use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Scheduling\CronHooks;
use WPSCache\Tests\Framework\TestCase;

final class DatabaseOptimizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb'] = new class {
            public bool $network = false;
            public string $last_error = '';
            public array $queries = [];
            public array $batchIds = [];
            public array $rows = [];
            public array $deletedPosts = [];
            public array $deletedComments = [];
            public array $restored = [];
            public int|false $changed = 1;
            public function __get(string $table): string { return 'wp_' . $table; }
            public function __isset(string $table): bool { return true; }
            public function tables(string $scope): array { return $scope === 'blog' ? ['wp_posts'] : ['wp_users', 'wp_posts']; }
            public function prepare(string $sql, mixed $args): string
            {
                return str_replace('%i', '%s', $sql) . ' ' . implode(' ', (array) $args);
            }
            public function get_col(string $sql): array
            {
                $this->queries[] = $sql;
                return array_shift($this->batchIds) ?? [];
            }
            public function get_results(string $sql): array
            {
                $this->queries[] = $sql;
                return array_shift($this->rows) ?? [];
            }
            public function get_var(string $sql): ?int
            {
                $this->queries[] = $sql;
                preg_match('/ID = (\d+)/', $sql, $match);
                $id = (int) ($match[1] ?? 0);
                return in_array($id, $this->restored, true) ? null : $id;
            }
            public function query(string $sql): int|false
            {
                $this->queries[] = $sql;
                return $this->changed;
            }
        };
    }

    public function testOverlappingCategoriesRunOnlyTheNecessaryQueries(): void
    {
        global $wpdb;
        $optimizer = new DatabaseOptimizer([]);
        $count = $optimizer->processCleanup([
            'spam_comments', 'trashed_comments', 'spam_comments', 'unknown',
            'expired_transients', 'all_transients', 'orphan_commentmeta',
        ]);

        $this->assertSame(5, $count);
        $this->assertSame(4, count($wpdb->queries));
        $this->assertContains("IN ('spam', 'trash')", $wpdb->queries[0]);
        $this->assertContains("LIKE '\_transient\_%'", $wpdb->queries[1]);
        $this->assertContains('p.comment_ID IS NULL', $wpdb->queries[3]);
    }

    public function testDraftCleanupUsesStatusAndKeepsTheCoreEditingWindow(): void
    {
        global $wpdb;
        (new DatabaseOptimizer([]))->processCleanup(['auto_drafts']);
        $this->assertSame(1, count($wpdb->queries));
        $this->assertContains("post_status = 'auto-draft'", $wpdb->queries[0]);
        $this->assertContains('post_date < DATE_SUB(NOW(), INTERVAL 7 DAY)', $wpdb->queries[0]);
    }

    public function testBatchesUseCoreDeletionAndRecheckContentStatus(): void
    {
        global $wpdb;
        $wpdb->batchIds = [range(1, 50), [300], [56, 57]];
        $wpdb->restored = [300, 56];
        (new DatabaseOptimizer([]))->processCleanup(['trashed_posts', 'spam_comments']);
        $this->assertContains('ID > 50', $wpdb->queries[51]);
        $this->assertContains("ID = 300 AND (post_status = 'trash' AND post_type <> 'attachment')", $wpdb->queries[52]);
        $this->assertSame(array_map(fn($id) => [$id, true], range(1, 50)), $wpdb->deletedPosts);
        $this->assertSame([[57, true]], $wpdb->deletedComments);
    }

    public function testScheduledCleanupTargetsOnlySelectedCategoriesAndPairsTransientValues(): void
    {
        global $wpdb;
        $wpdb->batchIds = [[1], [2]];
        (new DatabaseOptimizer(['db_schedule' => 'daily', 'db_clean_expired_transients' => true]))->runScheduledCleanup();
        $this->assertSame(4, count($wpdb->queries));
        $this->assertContains('SUBSTRING(a.option_name, 20)', $wpdb->queries[1]);
        $this->assertContains('SUBSTRING(a.option_name, 25)', $wpdb->queries[3]);
        $this->assertContains('a.option_id IN (2)', $wpdb->queries[3]);
        $this->assertContains('a.option_value < ', $wpdb->queries[3]);
    }

    public function testFullCleanupPairsRawRowsAndInvalidatesOnlyOrphanMetadata(): void
    {
        global $wpdb;
        $wpdb->batchIds = [[17], []];
        $wpdb->rows = [[(object) ['row_id' => 130, 'owner_id' => 15], (object) ['row_id' => 140, 'owner_id' => 15]]];
        (new DatabaseOptimizer([]))->processCleanup(['all_transients', 'orphan_postmeta']);
        $this->assertContains("CONCAT('_transient_timeout_', SUBSTRING(a.option_name, 12))", $wpdb->queries[1]);
        $this->assertContains('p.ID IS NULL AND m.meta_id IN (130,140)', end($wpdb->queries));
        $this->assertSame(['post_meta' => [15]], \WPTestState::$evicted);
    }

    public function testNetworkSkipsGlobalTablesAndSiteTransients(): void
    {
        global $wpdb;
        $wpdb->network = true;
        $this->assertFalse(isset(DatabaseOptimizer::availableItems()['orphan_usermeta']));
        $selected = (new DatabaseOptimizer([]))->processCleanup(['orphan_usermeta', 'all_transients', 'optimize_tables']);
        $this->assertSame(2, $selected);
        $this->assertSame(2, count($wpdb->queries));
        $this->assertContains('Name IN (%s)', $wpdb->queries[1]);
        $this->assertContains('wp_posts', $wpdb->queries[1]);
        $this->assertFalse(str_contains($wpdb->queries[1], 'wp_users'));
    }

    public function testScheduledCleanupYieldsAfterABatchAndStopsWhenDisabledOrNoProgress(): void
    {
        global $wpdb;
        $wpdb->batchIds = [range(1, 50), range(51, 100)];
        $optimizer = new DatabaseOptimizer(['db_schedule' => 'daily', 'db_clean_revisions' => true]);
        $optimizer->runScheduledCleanup();
        $this->assertSame(50, count($wpdb->deletedPosts));
        $this->assertTrue(wp_next_scheduled(CronHooks::DATABASE_BATCH) !== false);
        wp_clear_scheduled_hook(CronHooks::DATABASE_BATCH);
        (new DatabaseOptimizer(['db_schedule' => 'disabled', 'db_clean_revisions' => true]))->runScheduledCleanup();
        $this->assertSame(1, count($wpdb->batchIds));
        $wpdb->restored = range(51, 100);
        $optimizer->runScheduledCleanup();
        $this->assertFalse(wp_next_scheduled(CronHooks::DATABASE_BATCH));
    }

    public function testReadOrWriteFailuresAbortCleanup(): void
    {
        global $wpdb;
        $optimizer = new DatabaseOptimizer([]);
        foreach (['read', 'write'] as $failure) {
            $wpdb->last_error = $failure === 'read' ? 'read failed' : '';
            $wpdb->batchIds = [[17]];
            $wpdb->changed = false;
            try {
                $optimizer->processCleanup(['all_transients']);
                $this->assertTrue(false);
            } catch (\RuntimeException $error) {
                $this->assertContains('database maintenance', $error->getMessage());
            }
        }
    }
}
