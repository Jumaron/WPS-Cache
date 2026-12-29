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
        if (!is_array($history)) {
            return [];
        }
        $entries = [];
        foreach (array_slice($history, -self::LIMIT) as $entry) {
            if (is_array($entry['settings'] ?? null) && array_intersect_key($entry['settings'], Settings::defaults())) {
                // Older versions kept unredacted snapshots. Migrate on the next history write.
                $entries[] = self::snapshot($entry['settings'], $entry);
            }
        }
        return $entries;
    }

    private static function snapshot(array $settings, array $original = []): array
    {
        $defaults = Settings::defaults();
        $known = array_intersect_key($settings, $defaults);
        $secrets = is_array($original['secrets'] ?? null) ? $original['secrets'] : SettingValues::populatedSecrets($known);
        return [
            'created_at' => is_string($original['created_at'] ?? null) ? $original['created_at'] : gmdate(DATE_ATOM),
            'settings' => SettingValues::withoutSecrets($known),
            'secrets' => $secrets,
        ];
    }

    /** WordPress calls this hook only after a changed option has been saved. */
    public static function record(mixed $previous): void
    {
        if (self::$restoring || !is_array($previous) || !array_intersect_key($previous, Settings::defaults())) {
            return;
        }

        $history = self::snapshots();
        $history[] = self::snapshot($previous);
        update_option(self::OPTION, array_slice($history, -self::LIMIT), false);
    }

    public static function restoreLatest(): bool
    {
        $history = self::snapshots();
        $snapshot = array_pop($history);
        $previous = $snapshot['settings'] ?? null;
        if (!is_array($previous) || $previous === []) {
            return false;
        }
        $current = get_option(Settings::OPTION, []);
        $current = (new Settings(is_array($current) ? $current : []))->all();
        $previous = array_replace(Settings::defaults(), $previous);
        foreach (SettingValues::populatedSecrets($current) as $key) {
            if (in_array($key, $snapshot['secrets'], true)) {
                $previous[$key] = $current[$key];
            }
        }
        if (!SettingValues::canReuseCredentials($previous, $current, false)) {
            return false;
        }

        // The registered option sanitizer still validates the restored configuration.
        // Suppress only the history entry so repeated rollbacks keep going backwards.
        self::$restoring = true;
        try {
            update_option(Settings::OPTION, $previous);
            if (get_option(Settings::OPTION) !== $previous) {
                return false;
            }
        } finally {
            self::$restoring = false;
        }
        return update_option(self::OPTION, $history, false);
    }
}
