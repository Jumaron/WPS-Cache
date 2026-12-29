<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\Cloudflare\CloudflarePurger;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class CloudflarePurgerTest extends TestCase
{
    private const string ENDPOINT = 'https://api.cloudflare.com/client/v4/zones/test/rulesets/phases/http_request_cache_settings/entrypoint';

    public function testFailedLookupNeverReplacesAZoneRuleset(): void
    {
        foreach ([403, 404, 429, 500, 200] as $status) {
            WPTestState::$remoteRequests = [];
            WPTestState::$responses[self::ENDPOINT] = ['response' => ['code' => $status], 'body' => 'not JSON'];
            $this->purger()->syncEdgeRule();
            $this->assertSame(1, count(WPTestState::$remoteRequests));
            $this->assertSame('GET', WPTestState::$remoteRequests[0]['args']['method']);
        }
    }

    public function testOnlyPatchesTheManagedRule(): void
    {
        WPTestState::$responses[self::ENDPOINT] = [
            'response' => ['code' => 200],
            'body' => json_encode(['result' => ['id' => 'group', 'rules' => [
                ['id' => 'preserve', 'ref' => 'other'], ['id' => 'managed', 'ref' => 'wps_cache_full_page'],
            ]]]),
        ];
        $this->purger()->syncEdgeRule();
        $request = WPTestState::$remoteRequests[1];
        $this->assertSame('PATCH', $request['args']['method']);
        $this->assertContains('/rulesets/group/rules/managed', $request['url']);
        $rule = json_decode($request['args']['body'], true, 512, JSON_THROW_ON_ERROR);
        foreach ([
            'not any(http.request.headers["authorization"][*] ne "")', 'http.cookie eq ""',
            'http.request.uri.query eq ""', 'http.host eq "example.test"', 'http.request.method eq "GET"',
            'x-wp-nonce', '/wp-json', '/checkout', '/members', 'lower(http.user_agent)', 'crawler',
        ] as $clause) {
            $this->assertContains($clause, $rule['expression']);
        }
        $this->assertTrue($rule['enabled']);
        $this->assertSame(['mode' => 'bypass_by_default'], $rule['action_parameters']['edge_ttl']);
        $this->assertSame(0, $request['args']['redirection']);
        $this->assertFalse(str_contains($request['args']['body'], 'preserve'));
        WPTestState::$responses[self::ENDPOINT]['body'] = json_encode(['result' => [
            'id' => 'group', 'rules' => [['id' => 'managed'] + $rule],
        ]]);
        $this->purger()->syncEdgeRule();
        $this->assertSame(3, count(WPTestState::$remoteRequests)); // Unchanged rule only needs a read.
    }

    public function testCreatesOnlyTheMissingRulesetOrRuleWithoutAReplacementPut(): void
    {
        WPTestState::$responses[self::ENDPOINT] = [
            'response' => ['code' => 404], 'body' => json_encode(['success' => false, 'errors' => [['code' => 1]]]),
        ];
        $this->purger()->syncEdgeRule();
        $created = WPTestState::$remoteRequests[1];
        $this->assertSame('POST', $created['args']['method']);
        $this->assertSame('https://api.cloudflare.com/client/v4/zones/test/rulesets', $created['url']);
        WPTestState::$responses[self::ENDPOINT] = [
            'response' => ['code' => 200], 'body' => json_encode(['result' => [
                'id' => 'group', 'rules' => [['id' => 'old', 'ref' => 'other']],
            ]]),
        ];
        $this->purger()->syncEdgeRule();
        $appended = WPTestState::$remoteRequests[3];
        $this->assertSame('POST', $appended['args']['method']);
        $this->assertContains('/rulesets/group/rules', $appended['url']);
        $this->assertSame(['index' => 1], json_decode($appended['args']['body'], true)['position']);
    }

    public function testTurningOffEdgeCachingOrChangingDevicePolicyDisablesOnlyTheManagedRule(): void
    {
        WPTestState::$responses[self::ENDPOINT] = [
            'response' => ['code' => 200], 'body' => json_encode(['result' => [
                'id' => 'group', 'rules' => [['id' => 'managed', 'ref' => 'wps_cache_full_page', 'enabled' => true]],
            ]]),
        ];
        foreach ([
            ['cf_enable' => false, 'cf_api_token' => ''], ['cf_edge_cache' => false],
            ['cache_device_mode' => 'mobile'], ['html_cache' => false], ['excluded_urls' => [str_repeat('a', 4500)]],
        ] as $changes) {
            WPTestState::$remoteRequests = [];
            $this->purger()->syncEdgeRule($changes + $this->settings());
            $this->assertSame(2, count(WPTestState::$remoteRequests));
            $patch = WPTestState::$remoteRequests[1];
            $this->assertSame('PATCH', $patch['args']['method']);
            $this->assertContains('/rulesets/group/rules/managed', $patch['url']);
            $this->assertSame('Bearer test', $patch['args']['headers']['Authorization']);
            $this->assertFalse(json_decode($patch['args']['body'], true)['enabled']);
        }
    }

    public function testPostAndArchiveUrlsAreDeduplicatedAndBatchedAtShutdown(): void
    {
        $this->purger()->boot();
        do_action('wpsc_cache_url_cleared', 'https://other.test/', true);
        for ($i = 0; $i < 205; ++$i) {
            do_action('wpsc_cache_url_cleared', home_url('/entry-' . $i), true);
        }
        do_action('wpsc_cache_url_cleared', home_url('/entry-204'), true);
        $this->assertSame(2, count(WPTestState::$remoteRequests));
        do_action('shutdown');
        $this->assertSame(3, count(WPTestState::$remoteRequests));
        $sizes = [];
        foreach (WPTestState::$remoteRequests as $request) {
            $this->assertSame('POST', $request['args']['method']);
            $this->assertContains('/purge_cache', $request['url']);
            $body = json_decode($request['args']['body'], true);
            $this->assertSame(['files'], array_keys($body));
            $sizes[] = count($body['files']);
        }
        $this->assertSame([100, 100, 5], $sizes);
    }

    public function testDirectUrlPurgeIsImmediateAndFullPurgeClearsPendingFiles(): void
    {
        $purger = $this->purger();
        $purger->boot();
        $purger->purgeUrl(home_url('/article'));
        $this->assertSame(['files' => [home_url('/article')]], json_decode(WPTestState::$remoteRequests[0]['args']['body'], true));
        do_action('wpsc_cache_url_cleared', home_url('/'), true);
        do_action('wpsc_cache_cleared', true);
        do_action('shutdown');
        $this->assertSame(2, count(WPTestState::$remoteRequests));
        $this->assertSame(['purge_everything' => true], json_decode(WPTestState::$remoteRequests[1]['args']['body'], true));
    }

    public function testDisabledIntegrationDoesNotCallAnyProvider(): void
    {
        $purger = new CloudflarePurger(new Settings());
        $purger->boot();
        do_action('wpscac_settings_updated', Settings::defaults());
        do_action('wpsc_cache_url_cleared', home_url('/'), true);
        do_action('wpsc_cache_cleared', true);
        do_action('shutdown');
        $this->assertSame([], WPTestState::$remoteRequests);
    }

    private function purger(): CloudflarePurger
    {
        return new CloudflarePurger(new Settings($this->settings()));
    }

    private function settings(): array
    {
        return [
            'cf_enable' => true, 'cf_edge_cache' => true, 'cf_zone_id' => 'test', 'cf_api_token' => 'test',
            'cache_device_mode' => 'shared', 'excluded_urls' => ['/members'], 'cache_bypass_user_agents' => ['Crawler'],
        ];
    }
}
