<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Server;

use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;

/**
 * Removes legacy plugin-owned .htaccess rules and sends response headers.
 *
 * Page-cache hits are served by the advanced-cache.php drop-in. WPS Cache does
 * not add directives to the site's .htaccess file: SERVER_SOFTWARE tells us
 * which server is running, but not which directives a shared host permits via
 * AllowOverride/AllowOverrideList. Writing unverified directives there can
 * make the entire site return HTTP 500.
 */
final readonly class ApacheConfigManager
{
    private string $htaccessPath;

    public function __construct(?string $htaccessPath = null)
    {
        $this->htaccessPath = $htaccessPath ?? ABSPATH . '.htaccess';
    }

    /**
     * Kept as a lifecycle reconciliation entry point for upgrades. It only
     * removes rules written by older plugin releases.
     */
    public function applyConfiguration(): void
    {
        $this->cleanHtaccess();
    }

    public function removeConfiguration(): void
    {
        $this->cleanHtaccess();
    }

    /**
     * Sends security headers for dynamic PHP responses.
     */
    public function sendSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        // Match the early page reader. Transport, framing and browser features
        // are site-wide policies that a cache plugin cannot safely choose.
        $defaults = [
            'x-content-type-options' => 'X-Content-Type-Options: nosniff',
            'referrer-policy' => 'Referrer-Policy: strict-origin-when-cross-origin',
        ];
        foreach (headers_list() as $existing) {
            unset($defaults[strtolower(strtok($existing, ':'))]);
        }
        foreach ($defaults as $header) {
            header($header);
        }
    }

    private function cleanHtaccess(): void
    {
        if (!is_file($this->htaccessPath) || is_link($this->htaccessPath)) {
            return;
        }

        $content = @file_get_contents($this->htaccessPath);
        if (!is_string($content) || !str_contains($content, '# BEGIN WPS Cache')) {
            return;
        }

        $newContent = preg_replace(
            '/^[ \t]*# BEGIN WPS Cache[ \t]*\R(?:(?![ \t]*# (?:BEGIN|END) )[^\r\n]*\R)*[ \t]*# END WPS Cache[ \t]*(?:\R|$)/m',
            '',
            $content,
        );

        if (is_string($newContent) && $newContent !== $content) {
            if (!AtomicFileWriter::replace($this->htaccessPath, $newContent)) {
                error_log('[WPS-Cache] Could not remove legacy .htaccess rules.');
            }
        }
    }
}
