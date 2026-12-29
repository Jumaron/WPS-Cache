<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

final class NoticeManager
{
    private const string TRANSIENT_KEY = "wpsc_admin_notices";

    public function add(string $message, string $type = "success"): void
    {
        $notices = get_transient(self::TRANSIENT_KEY);
        $notices = is_array($notices) ? $notices : [];
        $notices[] = [
            "message" => $message,
            "type" => $type,
        ];
        set_transient(self::TRANSIENT_KEY, $notices, 60);
    }

    public function renderNotices(): void
    {
        $notices = get_transient(self::TRANSIENT_KEY);

        if (!is_array($notices) || $notices === []) {
            return;
        }

        delete_transient(self::TRANSIENT_KEY);

        echo '<div class="wpsc-notices-container">';

        foreach ($notices as $notice) {
            if (!is_string($notice['message'] ?? null)) {
                continue;
            }

            [$typeClass, $role, $icon] = match ($notice['type'] ?? null) {
                'error' => ['error', 'alert', 'dashicons-warning'],
                'warning' => ['warning', 'status', 'dashicons-flag'],
                default => ['success', 'status', 'dashicons-yes-alt'],
            };
            ?>
            <div class="wpsc-notice <?php echo esc_attr(
                $typeClass,
            ); ?>" role="<?php echo esc_attr($role); ?>">
                <div class="wpsc-notice-content">
                    <span class="dashicons <?php echo esc_attr(
                        $icon,
                    ); ?>" aria-hidden="true"></span>
                    <span><?php echo wp_kses_post($notice["message"]); ?></span>
                </div>

                <button type="button" class="wpsc-dismiss-btn"
                    aria-label="<?php echo esc_attr__(
                        "Dismiss",
                        "wps-cache",
                    ); ?>">
                    <span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
                </button>
            </div>
            <?php
        }

        echo "</div>";
    }
}
