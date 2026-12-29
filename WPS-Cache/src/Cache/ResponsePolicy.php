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
            || isset($_SERVER['PHP_AUTH_USER'])
            || !empty($_SERVER['HTTP_X_WP_NONCE']);
    }

    public static function restrictedHeaders(): bool
    {
        foreach (headers_list() as $header) {
            if (self::restrictsSharing($header)) {
                return true;
            }
        }
        return false;
    }

    public static function restrictsSharing(string $header): bool
    {
        return preg_match('/^(?:Set-Cookie:|Cache-Control:.*\b(?:private|no-store|no-cache|(?:s-maxage|max-age)\s*=\s*"?0)\b)/i', $header) === 1;
    }

    /** The early page reader can only reproduce a small set of response variants. */
    public static function supportsPageHeader(string $header, int $lifetime = 0, bool $feed = false): bool
    {
        if (self::restrictsSharing($header)
            || preg_match('/^(?:Content-Disposition|Content-Encoding|Content-Range|Location|WWW-Authenticate|Expires|Content-Security-Policy|X-Frame-Options|Permissions-Policy|Access-Control-Allow-Origin):/i', $header)) {
            return false;
        }
        if (strncasecmp($header, 'Content-Type:', 13) === 0) {
            $type = strtolower(trim(explode(';', substr($header, 13), 2)[0]));
            return ($feed ? in_array($type, ['application/rss+xml', 'application/atom+xml', 'application/rdf+xml'], true)
                    : $type === 'text/html')
                && (!preg_match('/charset\s*=\s*["\']?([^\s;"\']+)/i', $header, $match)
                    || strcasecmp($match[1], 'utf-8') === 0);
        }
        if (strncasecmp($header, 'Cache-Control:', 14) === 0) {
            if (preg_match('/\b(?:must-revalidate|proxy-revalidate|no-transform)\b/i', $header)) {
                return false;
            }
            if (preg_match_all('/\b(?:s-maxage|max-age)\s*=\s*"?(\d+)/i', $header, $matches)
                && min($matches[1]) < $lifetime) {
                return false;
            }
        }
        if (strncasecmp($header, 'Vary:', 5) === 0) {
            foreach (explode(',', substr($header, 5)) as $field) {
                if (strcasecmp(trim($field), 'Accept-Encoding') !== 0) {
                    return false;
                }
            }
        }
        return true;
    }
}
