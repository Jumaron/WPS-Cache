<?php

declare(strict_types=1);

namespace WPSCache\Admin;

/** Admin-post and AJAX have different nonce and response conventions. */
final class AdminRequest
{
    public static function authorize(string $nonce, string $capability = 'manage_options'): void
    {
        check_admin_referer($nonce);
        if (!current_user_can($capability)) {
            wp_die('Unauthorized', 'Unauthorized', ['response' => 403]);
        }
    }

    public static function authorizeAjax(string $capability = 'manage_options'): void
    {
        check_ajax_referer('wpsc_ajax_nonce');
        if (!current_user_can($capability)) {
            wp_send_json_error('Unauthorized', 403);
        }
    }

    public static function url(): string
    {
        $url = $_POST['url'] ?? '';
        return is_string($url) ? esc_url_raw(wp_unslash($url)) : '';
    }

    public static function redirectBack(): never
    {
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=wps-cache'));
        exit;
    }
}
