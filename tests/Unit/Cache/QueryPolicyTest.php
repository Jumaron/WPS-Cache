<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\Page\QueryPolicy;
use WPSCache\Tests\Framework\TestCase;

final class QueryPolicyTest extends TestCase
{
    public function testPersonalizedQueriesRemainReservedEvenWithoutCustomRules(): void
    {
        $policy = new QueryPolicy(['cache_query_mode' => 'ignore', 'cache_query_denylist' => []]);
        foreach (['WPSC_preview', 'unapproved', 'wc-ajax', 'password', 'moderation-hash', 'add-to-cart'] as $key) {
            $this->assertTrue($policy->shouldBypass([$key => 'example']));
        }
    }

    public function testCanonicalizesVariantsAndRemovesTrackingParameters(): void
    {
        $policy = new QueryPolicy([
            'cache_query_mode' => 'variants',
            'cache_query_denylist' => ['preview', 'nonce_*'],
            'cache_ignored_query_params' => ['utm_*', 'fbclid'],
        ]);

        $this->assertFalse($policy->shouldBypass(['page' => '2', 'utm_source' => 'mail']));
        $this->assertSame('a=1&page=2', $policy->canonical(['page' => '2', 'utm_source' => 'mail', 'a' => '1']));
        $this->assertTrue($policy->shouldBypass(['nonce_checkout' => 'secret']));
    }

    public function testAllowlistRejectsUnknownParameters(): void
    {
        $policy = new QueryPolicy([
            'cache_query_mode' => 'allowlist',
            'cache_query_allowlist' => ['page', 'filter_*'],
            'cache_query_denylist' => [],
            'cache_ignored_query_params' => ['utm_*'],
        ]);

        $this->assertFalse($policy->shouldBypass(['filter_color' => 'blue', 'utm_medium' => 'email']));
        $this->assertTrue($policy->shouldBypass(['private' => '1']));
    }

    public function testNestedVariantsAreStableAndLimitsApplyBeforeIgnoreMode(): void
    {
        $variants = new QueryPolicy(['cache_ignored_query_params' => ['utm_*', 'fbclid']]);
        $this->assertSame(
            'filters%5Ba%5D=one&filters%5Bb%5D=two',
            $variants->canonical(['UTM_campaign' => 'spring', 'filters' => ['b' => 'two', 'a' => 'one'], 'FBCLID' => 'click']),
        );

        $ignore = new QueryPolicy(['cache_query_mode' => 'ignore', 'cache_query_denylist' => ['preview']]);
        $this->assertSame('', $ignore->canonical(['page' => '2']));
        $this->assertTrue($ignore->shouldBypass(['PREVIEW' => '1']));
        $this->assertTrue($ignore->shouldBypass(['feed' => 'rss2']));
        $this->assertTrue($ignore->shouldBypass(['p' => '12']));
        $this->assertTrue($ignore->shouldBypass(['page_id' => '33']));
        $this->assertFalse($variants->shouldBypass(['page_id' => '33']));
        $this->assertTrue($ignore->shouldBypass(range(1, 26)));
        $this->assertTrue($ignore->shouldBypass([], str_repeat('q', 2049)));
        $this->assertFalse($ignore->shouldBypass(range(1, 25), str_repeat('q', 2048)));
    }
}
