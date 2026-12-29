<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\ResponsePolicy;
use WPSCache\Tests\Framework\TestCase;

final class ResponsePolicyTest extends TestCase
{
    public function testPageCacheDoesNotDropOriginPrivacyOrVariationRequirements(): void
    {
        foreach ([
            'Set-Cookie: session=test', 'CACHE-CONTROL: public, s-maxage=0', 'Cache-Control: max-age="0"',
            'Cache-Control: must-revalidate, private', 'Vary: Origin', 'Vary: Accept-Encoding, Accept-Language',
            'Vary: *', 'Content-Encoding: deflate', 'Content-Disposition: attachment', 'Content-Range: bytes 0-5/100',
            'Content-Type: application/json', 'Content-Type: text/html; charset=ISO-8859-1', 'Cache-Control: no-transform',
        ] as $header) {
            $this->assertFalse(ResponsePolicy::supportsPageHeader($header), $header);
        }
        $this->assertFalse(ResponsePolicy::supportsPageHeader('Cache-Control: max-age=3600, s-maxage=30', 300));
        $this->assertTrue(ResponsePolicy::supportsPageHeader('Cache-Control: max-age=3600', 300));
        $this->assertTrue(ResponsePolicy::supportsPageHeader('Content-Type: application/rss+xml; charset=UTF-8', 300, true));
        $this->assertFalse(ResponsePolicy::supportsPageHeader('Content-Type: application/rss+xml; charset=UTF-8', 300));
        foreach (['Content-Type: text/html', 'Cache-Control: public, max-age=100', 'Vary: accept-encoding'] as $header) {
            $this->assertTrue(ResponsePolicy::supportsPageHeader($header), $header);
        }
    }
}
