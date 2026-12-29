<?php

declare(strict_types=1);

namespace WPSCache\Cache;

/** Shared rules for responses that must stay out of public caches. */
final class ResponsePolicy
{
    public static function hasCredentials(): bool
    {
        return !empty($_SERVER['HTTP_AUTHORIZATION'])
            || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            || isset($_SERVER['PHP_AUTH_USER']);
    }

    public static function restrictedHeaders(): bool
    {
        foreach (headers_list() as $header) {
            if (preg_match('/^(?:Set-Cookie:|Cache-Control:.*\b(?:private|no-store|no-cache)\b)/i', $header)) {
                return true;
            }
        }
        return false;
    }
}
