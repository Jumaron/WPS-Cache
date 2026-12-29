<?php

declare(strict_types=1);

// WordPress presentation helpers needed only by the admin screen tests.
if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int { return (int) ($GLOBALS['wpsc_test_admin_id'] ?? 1); }
}
if (!function_exists('esc_attr__')) {
    function esc_attr__(string $value, string $domain): string { return esc_attr($value); }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post(string $value): string { return strip_tags($value); }
}
if (!function_exists('register_setting')) {
    function register_setting(string $group, string $key, array $args): void
    {
        add_filter('sanitize_option_' . $key, $args['sanitize_callback']);
        if (array_key_exists('default', $args)) {
            add_filter('default_option_' . $key, static fn() => $args['default']);
        }
    }
}
if (!function_exists('esc_html')) {
    function esc_html(mixed $value): string { return esc_attr($value); }
}
if (!function_exists('esc_html__')) {
    function esc_html__(string $value, string $domain): string { return esc_html($value); }
}
if (!function_exists('esc_textarea')) {
    function esc_textarea(string $value): string { return esc_html($value); }
}
if (!function_exists('esc_attr_e')) {
    function esc_attr_e(string $value, string $domain): void { echo esc_attr($value); }
}
if (!function_exists('checked')) {
    function checked(mixed $value, mixed $expected = true): void
    {
        if ((string) $value === (string) $expected) {
            echo 'checked="checked"';
        }
    }
}
if (!function_exists('settings_fields')) {
    function settings_fields(string $key): void { wp_nonce_field($key); }
}
if (!function_exists('settings_errors')) {
    function settings_errors(string $key): void {}
}
if (!function_exists('wp_referer_field')) {
    function wp_referer_field(): void {}
}
if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }
}
if (!function_exists('wp_nonce_url')) {
    function wp_nonce_url(string $url, string $action, string $key = '_wpnonce'): string
    {
        return add_query_arg($key, wp_create_nonce($action), $url);
    }
}
if (!function_exists('size_format')) {
    function size_format(int|float $bytes): string { return $bytes . ' B'; }
}
if (!function_exists('number_format_i18n')) {
    function number_format_i18n(int|float $number, int $decimals = 0): string
    {
        return number_format($number, $decimals, '.', ',');
    }
}
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(string $handle, string $url, array $deps, string $version): void
    {
        do_action('test_admin_asset', $url);
    }
}
if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script(string $handle, string $url, array $deps, string $version, array $options): void
    {
        do_action('test_admin_asset', $url);
    }
}
if (!function_exists('wp_localize_script')) {
    function wp_localize_script(string $handle, string $key, array $data): void {}
}
if (!function_exists('network_admin_url')) {
    function network_admin_url(string $path): string { return admin_url('network/' . $path); }
}
if (!function_exists('get_site_option')) {
    function get_site_option(string $key, mixed $default = false): mixed { return $default; }
}
