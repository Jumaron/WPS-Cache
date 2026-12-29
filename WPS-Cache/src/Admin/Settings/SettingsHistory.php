<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Config\Settings;

final class SettingsHistory
{
    private const string OPTION = 'wpsc_settings_history';
    private const int LIMIT = 10;
    private static bool $restoring = false;

    public static function isRestoring(): bool
    {
        return self::$restoring;
    }

    /** @return array<int, mixed> */
    public static function snapshots(): array
    {
        $history = get_option(self::OPTION, []);
        return is_array($history) ? $history : [];
    }

    /** WordPress calls this hook only after a changed option has been saved. */
    public static function record(mixed $previous): void
    {
        if (self::$restoring || !is_array($previous)) {
            return;
        }

        $history = self::snapshots();
        $history[] = ['created_at' => gmdate(DATE_ATOM), 'settings' => (new Settings($previous))->all()];
        update_option(self::OPTION, array_slice($history, -self::LIMIT), false);
    }

    public static function restoreLatest(): bool
    {
        $history = self::snapshots();
        $snapshot = array_pop($history);
        $previous = $snapshot['settings'] ?? null;
        if (!is_array($previous)) {
            return false;
        }

        // The registered option sanitizer still validates the restored configuration.
        // Suppress only the history entry so repeated rollbacks keep going backwards.
        self::$restoring = true;
        try {
            if (!update_option(Settings::OPTION, $previous) && get_option(Settings::OPTION) !== $previous) {
                return false;
            }
        } finally {
            self::$restoring = false;
        }
        return update_option(self::OPTION, $history, false);
    }
}
