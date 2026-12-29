<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Maintenance;

use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class DatabaseOptimizerTest extends TestCase
{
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

    public function testBatchesInvalidateDeletedContentAndRecheckItsStatus(): void
    {
        global $wpdb;
        $wpdb->batchIds = [range(1, 250), [300]];
        (new DatabaseOptimizer([]))->processCleanup(['trashed_posts']);
        $this->assertSame(4, count($wpdb->queries));
        $this->assertContains('a.ID > 250', $wpdb->queries[2]);
        $this->assertContains("a.ID IN (300) AND (a.post_status = 'trash')", $wpdb->queries[3]);
        $expected = [...range(1, 250), 300];
        $this->assertSame($expected, \WPTestState::$evicted['posts']);
        $this->assertSame($expected, \WPTestState::$evicted['post_meta']);
    }

    public function testScheduledCleanupTargetsOnlySelectedCategoriesAndPairsTransientValues(): void
    {
        global $wpdb;
        (new DatabaseOptimizer(['db_clean_expired_transients' => true]))->runScheduledCleanup();
        $this->assertSame(2, count($wpdb->queries));
        $this->assertContains('SUBSTRING(a.option_name, 20)', $wpdb->queries[0]);
        $this->assertContains('SUBSTRING(a.option_name, 25)', $wpdb->queries[1]);
    }
}
