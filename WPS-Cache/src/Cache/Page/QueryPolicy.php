<?php

declare(strict_types=1);

namespace WPSCache\Cache\Page;

use WPSCache\Cache\PatternSet;

/** Keep limits and canonicalization in sync with advanced-cache-template.php. */
final readonly class QueryPolicy
{
    public const int MAX_LENGTH = 2048;
    private const int MAX_KEYS = 25;

    /** Core previews, moderation links and cart actions must never populate a shared variant. */
    public const array RESERVED = [
        'rest_route', '_wpnonce', 'wp_nonce', 'unapproved', 'moderation-hash', 'password',
        'preview', 'preview_id', 'preview_nonce', 'customize_changeset_uuid', 'wpsc_preview',
        'wc-ajax', 'wc-api', 'add-to-cart', 'remove_item', 'undo_item',
        'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'robots', 'favicon', 'tb', 'trackback',
    ];

    /** Never map a distinct WordPress resource to a warm query-free URL. */
    public const array ROUTING = [
        's', 'feed', 'p', 'name', 'page', 'paged', 'page_id', 'pagename', 'post_type',
        'attachment', 'attachment_id', 'author', 'author_name', 'cat', 'category_name', 'tag',
        'taxonomy', 'term', 'm', 'year', 'monthnum', 'day', 'cpage', 'embed', 'lang',
    ];

    private string $mode;
    private PatternSet $denied;
    private PatternSet $ignored;
    private ?PatternSet $allowed;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings)
    {
        $this->mode = (string) ($settings['cache_query_mode'] ?? 'variants');
        $this->denied = new PatternSet([...self::RESERVED, ...(array) ($settings['cache_query_denylist'] ?? [])]);
        $this->ignored = new PatternSet($settings['cache_ignored_query_params'] ?? []);
        $this->allowed = $this->mode === 'allowlist'
            ? new PatternSet($settings['cache_query_allowlist'] ?? [])
            : null;
    }

    /** @param array<array-key, mixed> $parameters */
    public function shouldBypass(array $parameters, string $rawQuery = ''): bool
    {
        if (count($parameters) > self::MAX_KEYS || strlen($rawQuery) > self::MAX_LENGTH) {
            return true;
        }

        foreach ($parameters as $key => $_) {
            $name = (string) $key;
            if ($this->denied->matches($name)) {
                return true;
            }

            // Never collapse a feed or search into an ordinary HTML variant.
            if (in_array($name, self::ROUTING, true) && ($this->mode === 'ignore' || $this->ignored->matches($name))) {
                return true;
            }

            if ($this->allowed !== null && !$this->allowed->matches($name) && !$this->ignored->matches($name)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $parameters */
    public function canonical(array $parameters): string
    {
        if ($this->mode === 'ignore') {
            return '';
        }

        foreach ($parameters as $key => $_) {
            if ($this->ignored->matches((string) $key)) {
                unset($parameters[$key]);
            }
        }

        self::sortRecursive($parameters);
        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /** @param array<array-key, mixed> $values */
    private static function sortRecursive(array &$values): void
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                self::sortRecursive($values[$key]);
            }
        }
        ksort($values);
    }
}
