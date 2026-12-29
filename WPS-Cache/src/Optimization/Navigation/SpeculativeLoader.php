<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Navigation;

use WPSCache\Contracts\Module;

final readonly class SpeculativeLoader implements Module
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function id(): string
    {
        return 'speculative-navigation';
    }

    public function boot(): void
    {
        if (empty($this->settings['speculative_loading']) || is_admin()) {
            return;
        }

        if (!function_exists('wp_get_speculation_rules_configuration')) {
            add_action('wp_footer', [$this, 'injectSmartSpeculation'], 100);
            return;
        }

        // WordPress 6.8+ owns the document rule. Leave explicit choices and opt-outs alone.
        add_filter('wp_speculation_rules_configuration', static function ($config) {
            if (($config['mode'] ?? '') === 'auto' && ($config['eagerness'] ?? '') === 'auto'
                && !is_user_logged_in() && get_option('permalink_structure')) {
                $config['mode'] = 'prerender';
                $config['eagerness'] = 'moderate';
            }
            return $config;
        });

        add_filter('wp_speculation_rules_href_exclude_paths', function (array $paths): array {
            $blocked = $this->blockedPaths();
            // Core only reaches this filter for enabled rules. A hover fallback cannot
            // safely reproduce arbitrary URLPattern exclusions supplied by other plugins.
            if ($paths === [] && doing_action('wp_footer') && !is_user_logged_in() && get_option('permalink_structure')) {
                add_action('wp_footer', fn() => $this->printHoverFallback($blocked), 100);
            }

            return array_merge($paths, $this->patterns($blocked));
        }, PHP_INT_MAX);
    }

    /** WordPress 6.3–6.7 has no native document rule. */
    public function injectSmartSpeculation(): void
    {
        if (is_admin() || is_user_logged_in() || !get_option('permalink_structure')) {
            return;
        }

        $blocked = $this->blockedPaths();
        $base = addcslashes((string) parse_url(home_url('/'), PHP_URL_PATH), '+*?:{}()\\');
        $rules = ['prerender' => [[
            'source' => 'document',
            'where' => ['and' => [
                ['href_matches' => $base . '*'],
                ['not' => ['href_matches' => [
                    $base . '*\\?(.+)',
                    ...array_map(static fn(string $pattern): string => $base . ltrim($pattern, '/'), $this->patterns($blocked)),
                ]]],
                ['not' => ['selector_matches' => 'a[download], a[rel~="nofollow"], .no-prefetch, .no-prefetch a, .no-prerender, .no-prerender a']],
            ]],
            'eagerness' => 'moderate',
        ]]];

        wp_print_inline_script_tag((string) wp_json_encode($rules, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES), ['type' => 'speculationrules']);
        $this->printHoverFallback($blocked);
    }

    /** @return list<string> Paths relative to the site's home, including custom WooCommerce slugs. */
    private function blockedPaths(): array
    {
        $blocked = ['/cart', '/checkout', '/my-account', '/wc-api', '/wp-json', '/xmlrpc.php'];
        if (function_exists('wc_get_page_permalink')) {
            $base = (string) parse_url(home_url('/'), PHP_URL_PATH);
            foreach (['cart', 'checkout', 'myaccount'] as $page) {
                $path = (string) parse_url((string) wc_get_page_permalink($page, ''), PHP_URL_PATH);
                if (str_starts_with($path, $base) && $path !== $base) {
                    $blocked[] = '/' . trim(substr($path, strlen($base)), '/');
                }
            }
        }
        return array_values(array_unique($blocked));
    }

    /** @param list<string> $blocked @return list<string> */
    private function patterns(array $blocked): array
    {
        $patterns = ['/*logout*', '/*add-to-cart*', '/*wp-admin*', '/*wp-*.php', '/*wp-content/*', '/*wp-includes/*'];
        foreach ($blocked as $path) {
            $patterns[] = addcslashes($path, '+*?:{}()\\') . '*';
        }
        return $patterns;
    }

    /** @param list<string> $blocked */
    private function printHoverFallback(array $blocked): void
    {
        $options = wp_json_encode([parse_url(home_url('/'), PHP_URL_PATH), $blocked], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
        if (!$options) {
            return;
        }
        $script = <<<JS
        (() => {
            if (HTMLScriptElement.supports?.('speculationrules') || navigator.connection?.saveData) return;
            const [root, blocked] = {$options};
            const seen = new Set();
            let timer;
            document.addEventListener('mouseover', event => {
                clearTimeout(timer);
                const a = event.target.closest('a[href]');
                if (!a || seen.size >= 8 || a.closest('[download], [rel~="nofollow"], .no-prefetch, .no-prerender')) return;
                const {href, origin, search, hash, pathname} = a;
                if (origin !== location.origin || search || hash || pathname === location.pathname ||
                    !pathname.startsWith(root) || seen.has(href) ||
                    /wp-|logout|add-to-cart/i.test(pathname) ||
                    blocked.some(path => pathname.slice(root.length - 1).startsWith(path))) return;
                timer = setTimeout(() => {
                    if (!a.matches(':hover')) return;
                    seen.add(href);
                    const link = document.createElement('link');
                    link.rel = 'prefetch';
                    link.href = href;
                    document.head.appendChild(link);
                }, 200);
            }, {passive: true});
        })();
        JS;
        wp_print_inline_script_tag($script, ['id' => 'wpsc-smart-speculation']);
    }
}
