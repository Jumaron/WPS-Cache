<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

final class NoticeManager
{
    private function key(): string
    {
        return 'wpsc_admin_notices_' . get_current_user_id();
    }

    public function add(string $message, string $type = "success"): void
    {
        $key = $this->key();
        $notices = get_transient($key);
        $notices = is_array($notices) ? $notices : [];
        $notices[] = [
            "message" => $message,
            "type" => $type,
        ];
        set_transient($key, array_slice($notices, -10), 60);
    }

    public function renderNotices(): void
    {
        $key = $this->key();
        $notices = get_transient($key);

        if (!is_array($notices) || $notices === []) {
            return;
        }

        delete_transient($key);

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
