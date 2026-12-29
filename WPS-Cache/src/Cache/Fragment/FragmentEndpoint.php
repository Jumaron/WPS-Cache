<?php

declare(strict_types=1);

namespace WPSCache\Cache\Fragment;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;

/** Signed client-side hole punching for dynamic fragments inside static pages. */
final readonly class FragmentEndpoint implements Module
{
    private const int RATE_LIMIT = 120;
    private const int MAX_BYTES = 65536;

    public function __construct(private Settings $settings)
    {
    }

    public function id(): string
    {
        return 'fragment-endpoint';
    }

    public function boot(): void
    {
        if (!$this->settings->enabled('fragment_hole_punch')) {
            return;
        }
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action('wp_footer', [$this, 'renderLoader'], PHP_INT_MAX - 5);
    }

    public function registerRoute(): void
    {
        register_rest_route(FragmentCache::ROUTE, '/fragment/(?P<key>[a-z0-9_-]{1,64})', [
            'methods' => 'GET',
            'callback' => [$this, 'render'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function render(mixed $request): mixed
    {
        $validRequest = is_object($request) && method_exists($request, 'get_param');
        $key = $validRequest ? $request->get_param('key') : null;
        $token = $validRequest ? $request->get_param('token') : null;
        if (
            !is_string($key) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $key) ||
            !is_string($token) || !hash_equals(FragmentCache::token($key), $token)
        ) {
            return new \WP_Error('invalid_fragment', 'Invalid fragment token.', ['status' => 403]);
        }
        $rateKey = 'wpsc_fragment_rate_' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), wp_salt('nonce'));
        $rate = (int) get_transient($rateKey);
        if ($rate >= self::RATE_LIMIT) {
            return new \WP_Error('rate_limited', 'Fragment request rate exceeded.', ['status' => 429]);
        }
        set_transient($rateKey, $rate + 1, MINUTE_IN_SECONDS);
        $html = apply_filters('wpsc_render_fragment_' . $key, '', $key);
        $html = is_string($html) ? substr($html, 0, self::MAX_BYTES) : '';
        $response = rest_ensure_response(['html' => $html]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public function renderLoader(): void
    {
        ?>
        <script id="wpsc-fragment-loader">
        (() => {
            const requests = new Map();
            for (const element of document.querySelectorAll('[data-wpsc-fragment]')) {
                const url = element.dataset.wpscFragment;
                if (!url) continue;
                if (!requests.has(url)) {
                    requests.set(url, fetch(url, {mode: 'same-origin', headers: {Accept: 'application/json'}})
                        .then(response => response.ok ? response.json() : null)
                        .catch(() => null));
                }
                requests.get(url).then(data => {
                    if (typeof data?.html === 'string') element.innerHTML = data.html;
                });
            }
        })();
        </script>
        <?php
    }
}
