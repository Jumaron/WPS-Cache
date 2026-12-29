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
        // A fixed minute avoids extending a busy visitor's window on every hit.
        $bucket = ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|' . intdiv(time(), MINUTE_IN_SECONDS);
        $rateKey = 'wpsc_fragment_rate_' . hash_hmac('sha256', $bucket, wp_salt('nonce'));
        $rate = (int) get_transient($rateKey);
        if ($rate >= self::RATE_LIMIT) {
            return new \WP_Error('rate_limited', 'Fragment request rate exceeded.', ['status' => 429]);
        }
        set_transient($rateKey, $rate + 1, MINUTE_IN_SECONDS);
        $html = apply_filters('wpsc_render_fragment_' . $key, '', $key);
        if (!is_string($html) || strlen($html) > self::MAX_BYTES) {
            // Leave the fallback intact instead of cutting through HTML or UTF-8.
            return new \WP_Error('invalid_fragment_output', 'Invalid or oversized fragment.', ['status' => 500]);
        }
        $response = rest_ensure_response(['html' => $html]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public function renderLoader(): void
    {
        // Bind requests to this site's real REST URL, including plain permalinks.
        $template = add_query_arg('token', 'WPSC_TOKEN', rest_url(FragmentCache::ROUTE . '/fragment/WPSC_KEY'));
        $pattern = str_replace(['WPSC_KEY', 'WPSC_TOKEN', '\-'], ['[a-z0-9_-]{1,64}', '[a-f0-9]{64}', '-'], preg_quote($template));
        ?>
<script id="wpsc-fragment-loader">(() => {
    const elements = document.querySelectorAll('[data-wpsc-fragment]');
    if (!elements.length) return;
    const endpoint = new RegExp(<?php echo wp_json_encode('^' . $pattern . '$', JSON_HEX_TAG | JSON_HEX_AMP); ?>);
    const requests = new Map();
    for (const element of elements) {
        const url = element.dataset.wpscFragment;
        if (!endpoint.test(url)) continue;
        if (!requests.has(url)) {
            requests.set(url, fetch(url, {
                mode: 'same-origin', credentials: 'omit', cache: 'no-store', redirect: 'error',
                headers: {Accept: 'application/json'}
            }).then(response => response.ok ? response.json() : null).catch(() => null));
        }
        requests.get(url).then(data => {
            if (typeof data?.html === 'string') element.innerHTML = data.html;
        });
    }
})();</script>
        <?php
    }
}
