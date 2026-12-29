<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Admin;

use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Admin\Settings\SettingsController;
use WPSCache\Admin\Settings\SettingsHistory;
use WPSCache\Admin\Settings\SettingsValidator;
use WPSCache\Admin\Settings\SettingValues;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class SettingsControllerTest extends TestCase
{
    public function testBootRegistersItsWordPressBoundaries(): void
    {
        (new SettingsController(new SettingsValidator()))->boot();

        $this->assertTrue(isset(\WPTestState::$hooks['admin_init']));
        $this->assertTrue(isset(\WPTestState::$hooks['admin_post_wpsc_refresh_stats']));
    }

    public function testSnapshotsAreBoundedAndRollingBackConsumesOnlyTheLatest(): void
    {
        (new SettingsController(new SettingsValidator()))->boot();
        for ($i = 1; $i <= 12; ++$i) {
            do_action('update_option_' . Settings::OPTION, ['cache_lifetime' => $i * 100]);
        }
        $this->assertSame(10, count(SettingsHistory::snapshots()));
        $this->assertSame(300, SettingsHistory::snapshots()[0]['settings']['cache_lifetime']);
        $this->assertTrue(SettingsHistory::restoreLatest());
        $this->assertSame(1200, get_option(Settings::OPTION)['cache_lifetime']);
        $this->assertSame(9, count(SettingsHistory::snapshots()));
        $this->assertTrue(SettingsHistory::restoreLatest());
        $this->assertSame(1100, get_option(Settings::OPTION)['cache_lifetime']);
    }

    public function testFirstChangeFromPersistedDefaultsUsesTheWordPressUpdateHook(): void
    {
        require_once __DIR__ . '/view-functions.php';
        (new SettingsController(new SettingsValidator()))->register();
        $persisted = Settings::defaults();
        \WPTestState::$options[Settings::OPTION] = $persisted;
        // update_option takes the add_option path when these values are identical.
        $missing = apply_filters('default_option_' . Settings::OPTION, false);
        $this->assertFalse($missing === $persisted);
        $sanitized = apply_filters('sanitize_option_' . Settings::OPTION, ['cache_lifetime' => 1]);
        $this->assertSame(60, $sanitized['cache_lifetime']);
        $this->assertSame($persisted['preload_interval'], $sanitized['preload_interval']);
    }

    public function testSnapshotCanRestoreAFieldThatWasEmptyBeforeEnteringASecret(): void
    {
        foreach (['redis_password', 'cf_api_token', 'uptime_heartbeat_url', 'media_offload_secret_key'] as $key) {
            $this->assertSame('saved', SettingValues::sanitize($key, '', '', 'saved'));
            $this->assertSame('', SettingValues::sanitize($key, '', '', 'saved', keepBlankSecrets: false));
        }
    }

    public function testChangedSettingsInvalidateDashboardStats(): void
    {
        (new SettingsController(new SettingsValidator()))->boot();
        set_transient(MetricsCollector::CACHE_KEY, ['cached' => true]);
        do_action('wpscac_settings_updated', Settings::defaults());
        $this->assertFalse(get_transient(MetricsCollector::CACHE_KEY));
    }
}
