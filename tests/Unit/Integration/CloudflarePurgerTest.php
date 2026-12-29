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
        foreach ([403, 429, 500, 200] as $status) {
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
        $this->assertContains('comment_author_', $request['args']['body']);
        $rule = json_decode($request['args']['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains('not any(http.request.headers["authorization"][*] ne "")', $rule['expression']);
    }

    private function purger(): CloudflarePurger
    {
        return new CloudflarePurger(new Settings([
            'cf_enable' => true, 'cf_edge_cache' => true, 'cf_zone_id' => 'test', 'cf_api_token' => 'test',
        ]));
    }
}
