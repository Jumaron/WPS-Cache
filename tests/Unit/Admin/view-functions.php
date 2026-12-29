<?php

declare(strict_types=1);

// WordPress presentation helpers needed only by the admin screen tests.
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
