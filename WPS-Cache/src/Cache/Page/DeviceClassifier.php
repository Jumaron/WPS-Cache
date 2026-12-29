<?php

declare(strict_types=1);

namespace WPSCache\Cache\Page;

/** Filename suffix shared by the page writer and the standalone early reader. */
final class DeviceClassifier
{
    private const string TABLET = 'iPad|Tablet|Nexus (?:7|9|10)|Kindle|Silk/';
    private const string MOBILE = 'Mobile|Android|iPhone|iPod|BlackBerry|Opera Mini|Opera Mobi';

    public static function suffix(string $userAgent, string $mode): string
    {
        if ($mode === 'shared' || $userAgent === '') {
            return '';
        }

        if ($mode === 'tablet' && preg_match('~' . self::TABLET . '|Android(?!.*Mobile)~i', $userAgent)) {
            return '-tablet';
        }

        return preg_match('~' . self::MOBILE . '|' . self::TABLET . '~i', $userAgent) ? '-mobile' : '';
    }
}
