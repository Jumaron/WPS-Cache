<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\Page\DeviceClassifier;
use WPSCache\Tests\Framework\TestCase;

final class DeviceClassifierTest extends TestCase
{
    public function testCreatesConfiguredDeviceVariants(): void
    {
        foreach ([
            ['Mozilla/5.0 (iPhone) Mobile', 'shared', ''],
            ['Mozilla/5.0 (iPhone) Mobile', 'mobile', '-mobile'],
            ['Mozilla/5.0 (iPad)', 'mobile', '-mobile'],
            ['Mozilla/5.0 (iPad)', 'tablet', '-tablet'],
            ['Mozilla/5.0 (iPad; CPU OS 17_2 like Mac OS X) Mobile/15E148', 'tablet', '-tablet'],
            ['Mozilla/5.0 (Linux; Android 15) Chrome/133.0', 'tablet', '-tablet'],
            ['Mozilla/5.0 (Linux; Android 15) Mobile Safari', 'tablet', '-mobile'],
            ['Mozilla/5.0 (Windows NT 10.0)', 'tablet', ''],
            ['Silk/1.0', 'tablet', '-tablet'],
            ['', 'tablet', ''],
        ] as [$agent, $mode, $expected]) {
            $this->assertSame($expected, DeviceClassifier::suffix($agent, $mode));
        }
    }
}
