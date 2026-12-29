<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Config;

use WPSCache\Admin\Settings\SettingsValidator;
use WPSCache\Admin\Settings\SettingValues;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Tests\Framework\TestCase;

final class SettingsValidatorTest extends TestCase
{
    public function testRejectsNonArrayPayloadWithoutThrowing(): void
    {
        $clean = (new SettingsValidator())->sanitizeSettings('invalid');

        $this->assertSame(Settings::defaults(), $clean);
    }

    public function testSanitizesRangesEnumsHostsAndSecrets(): void
    {
        \WPTestState::$options[Settings::OPTION] = array_replace(Settings::defaults(), [
            'redis_password' => 'keep-me',
            'cf_api_token' => 'keep-token',
        ]);

        $clean = (new SettingsValidator())->sanitizeSettings([
            'cache_lifetime' => 5,
            'redis_port' => 99999,
            'redis_host' => ' redis.example.test<script> ',
            'preload_interval' => 'sometimes',
            'redis_password' => '',
            'cf_api_token' => '',
            'excluded_urls' => "/cart\n/account\n",
        ]);

        $this->assertSame(60, $clean['cache_lifetime']);
        $this->assertSame(65535, $clean['redis_port']);
        $this->assertSame('redis.example.test', $clean['redis_host']);
        $this->assertSame('daily', $clean['preload_interval']);
        $this->assertSame('keep-me', $clean['redis_password']);
        $this->assertSame('keep-token', $clean['cf_api_token']);
        $this->assertSame(['/cart', '/account'], $clean['excluded_urls']);
    }

    public function testMemcachedSelectionIsExclusiveAndNewRangesAreBounded(): void
    {
        $clean = (new SettingsValidator())->sanitizeSettings([
            'redis_cache' => '1',
            'memcached_cache' => '1',
            'memcached_host' => ' cache.internal<script> ',
            'memcached_port' => 70000,
            'image_adaptive_quality' => 200,
            'image_adaptive_max_width' => 0,
            'css_profile_retention' => 0,
            'pagespeed_strategy' => 'television',
        ]);

        $this->assertTrue($clean['memcached_cache']);
        $this->assertFalse($clean['redis_cache']);
        $this->assertSame('cache.internal', $clean['memcached_host']);
        $this->assertSame(65535, $clean['memcached_port']);
        $this->assertSame(100, $clean['image_adaptive_quality']);
        $this->assertSame(1, $clean['image_adaptive_max_width']);
        $this->assertSame(1, $clean['css_profile_retention']);
        $this->assertSame('mobile', $clean['pagespeed_strategy']);
    }

    public function testProtectsAndSanitizesExternalServiceCredentials(): void
    {
        \WPTestState::$options[Settings::OPTION] = array_replace(Settings::defaults(), [
            'openai_api_key' => 'sk-existing.secret',
            'media_offload_secret_key' => 'existing/s3+secret',
        ]);

        $clean = (new SettingsValidator())->sanitizeSettings([
            'openai_api_key' => '',
            'openai_vision_model' => '../../not a model',
            'media_offload_secret_key' => '',
            'media_offload_bucket' => 'Valid-Bucket!',
        ]);

        $this->assertSame('sk-existing.secret', $clean['openai_api_key']);
        $this->assertSame('gpt-5.6', $clean['openai_vision_model']);
        $this->assertSame('existing/s3+secret', $clean['media_offload_secret_key']);
        $this->assertSame('', $clean['media_offload_bucket']);
    }

    public function testRejectsAnUnhealthyNewObjectCacheAndPreservesKnownSettingsOnARejectedChange(): void
    {
        \WPTestState::$externalObjectCache = false;
        $directory = $this->temporaryDirectory('settings-object-cache');
        mkdir($directory . '/templates');
        mkdir($directory . '/content');
        mkdir($directory . '/cache');
        file_put_contents($directory . '/templates/object-cache.php', '<?php // WPS Cache Redis object template');
        file_put_contents($directory . '/templates/object-cache-memcached.php', '<?php // WPS-Cache Memcached Object Cache Backend');
        $dropIns = new DropInManager($directory . '/templates', $directory . '/content');
        $compatibility = new ObjectCacheCompatibility(
            $dropIns,
            $directory . '/cache/object-runtime.php',
            static fn(string $backend, Settings $settings): ?string => 'Backend unavailable.',
        );
        $validator = new SettingsValidator($compatibility, $dropIns);

        $clean = $validator->sanitizeSettings(['redis_cache' => '1']);
        $this->assertFalse($clean['redis_cache']);

        \WPTestState::$options[Settings::OPTION] = array_replace(Settings::defaults(), [
            'redis_cache' => true,
            'redis_host' => 'known-good.internal',
        ]);
        $clean = $validator->sanitizeSettings([
            'redis_cache' => '1',
            'redis_host' => 'bad-change.internal',
        ]);
        $this->assertTrue($clean['redis_cache']);
        $this->assertSame('known-good.internal', $clean['redis_host']);
        // A dormant backend edit must not probe or reset the active Redis connection.
        $clean = $validator->sanitizeSettings(['memcached_host' => 'unused.internal']);
        $this->assertSame('unused.internal', $clean['memcached_host']);
        $this->removeDirectory($directory);
    }

    public function testConflictRejectsSubmittedConnectionSettingsWhileKeepingPageChanges(): void
    {
        \WPTestState::$externalObjectCache = false;
        update_option('active_plugins', ['redis-cache/redis-cache.php']);
        update_option(Settings::OPTION, ['redis_password' => 'existing', 'redis_host' => 'previous.internal']);
        $manager = new DropInManager(WPSC_PLUGIN_DIR . 'includes', $this->temporaryDirectory('locked-cache'));
        $validator = new SettingsValidator(new ObjectCacheCompatibility($manager, WPSC_CACHE_DIR . 'object-runtime.php'), $manager);
        foreach (['redis_cache', 'memcached_cache'] as $key) {
            $clean = $validator->sanitizeSettings([
                $key => '1', 'redis_password' => 'replacement', 'redis_host' => 'new.internal', 'cache_lifetime' => '1800',
            ]);
            $this->assertFalse($clean['redis_cache']);
            $this->assertFalse($clean['memcached_cache']);
            $this->assertSame('existing', $clean['redis_password']);
            $this->assertSame('previous.internal', $clean['redis_host']);
            $this->assertSame(1800, $clean['cache_lifetime']);
        }
    }

    public function testRejectsFeatureFlagsWhoseRequiredParentOrConfigurationIsMissing(): void
    {
        $clean = (new SettingsValidator())->sanitizeSettings([
            'css_rendered_profiles' => '0',
            'css_critical_rendered' => '1',
            'css_linked_prune' => '1',
            'cf_enable' => '1',
            'cf_edge_cache' => '1',
            'cdn_enable' => '1',
            'image_ai_alt_provider' => '0',
            'image_ai_alt_openai' => '1',
            'media_offload_provider' => '0',
            'media_offload_delete_local' => '1',
            'media_offload_s3' => '1',
            'cache_logged_in_roles' => ['subscriber'],
        ]);

        foreach (['css_critical_rendered', 'css_linked_prune', 'cf_enable', 'cf_edge_cache', 'cdn_enable', 'image_ai_alt_openai', 'media_offload_delete_local', 'media_offload_s3'] as $key) {
            $this->assertFalse($clean[$key], 'Expected dependency guard to reject ' . $key);
        }
        $this->assertSame([], $clean['cache_logged_in_roles']);
    }

    public function testPartialAndMalformedValuesDoNotResetOtherTabsOrThrow(): void
    {
        \WPTestState::$options[Settings::OPTION] = [
            'cache_lifetime' => 7200,
            'redis_password' => 'stored-password',
            'css_minify' => true,
            'excluded_urls' => ['/existing'],
        ];
        $clean = (new SettingsValidator())->sanitizeSettings([
            'cache_lifetime' => ['900'],
            'redis_password' => [],
            'excluded_urls' => false,
            'cache_query_allowlist' => [" lang\n", [], '0', '', 'page'],
            'unknown_setting' => 'drop',
        ]);

        $this->assertSame(7200, $clean['cache_lifetime']);
        $this->assertSame('stored-password', $clean['redis_password']);
        $this->assertTrue($clean['css_minify']);
        $this->assertSame(['/existing'], $clean['excluded_urls']);
        $this->assertSame(['lang', '0', 'page'], $clean['cache_query_allowlist']);
        $this->assertFalse(isset($clean['unknown_setting']));
        $this->assertFalse(get_option('wpsc_settings_history'));
    }

    public function testBlankExportsRoundTripWithoutLosingCredentials(): void
    {
        $secrets = array_fill_keys([
            'redis_password', 'cf_api_token', 'pagespeed_api_key', 'uptime_heartbeat_url',
            'media_offload_access_key', 'media_offload_secret_key', 'openai_api_key',
        ], 'sensitive');
        \WPTestState::$options[Settings::OPTION] = $secrets;
        $safe = SettingValues::withoutSecrets($secrets + ['preload_interval' => 'hourly']);
        $this->assertFalse(in_array('sensitive', $safe, true));
        $clean = (new SettingsValidator())->sanitizeSettings($safe);
        foreach ($secrets as $key => $value) {
            $this->assertSame($value, $clean[$key]);
        }
        $this->assertSame('hourly', $clean['preload_interval']);
    }

    public function testPartialSaveDoesNotChangeOtherTabsWhenTheirDependenciesAreAbsent(): void
    {
        $stored = [
            'css_critical_rendered' => true, 'cache_logged_in_roles' => ['subscriber'],
            'cf_edge_cache' => true, 'media_offload_s3' => true, 'image_ai_alt_openai' => true,
        ];
        \WPTestState::$options[Settings::OPTION] = $stored;
        $clean = (new SettingsValidator())->sanitizeSettings(['metrics_retention' => '22']);
        foreach ($stored as $key => $value) {
            $this->assertSame($value, $clean[$key]);
        }
        $this->assertSame(22, $clean['metrics_retention']);
    }

    public function testRejectsMalformedNumbersBooleansAndCredentialsWithoutClobberingValues(): void
    {
        \WPTestState::$options[Settings::OPTION] = ['cache_lifetime' => 900, 'html_cache' => true, 'redis_password' => 'old'];
        $clean = (new SettingsValidator())->sanitizeSettings([
            'html_cache' => 'not-a-boolean', 'cache_lifetime' => '12snippets',
            'heartbeat_frequency' => -16, 'image_quality' => -77, 'redis_password' => "bad\0input",
            'excluded_urls' => "/one\n/one\n/two\n/one\n", 'media_offload_secret_key' => ' 100%<a>+ ',
        ]);
        $this->assertSame(900, $clean['cache_lifetime']);
        $this->assertTrue($clean['html_cache']);
        $this->assertSame(15, $clean['heartbeat_frequency']);
        $this->assertSame(1, $clean['image_quality']);
        $this->assertSame('old', $clean['redis_password']);
        $this->assertSame(' 100%<a>+ ', $clean['media_offload_secret_key']);
        $this->assertSame(['/one', '/two'], $clean['excluded_urls']);
    }

    public function testEditedActiveEndpointsAreRecheckedAndCredentialsNeverMoveImplicitly(): void
    {
        $saved = array_replace(Settings::defaults(), [
            'cdn_enable' => true, 'cdn_url' => 'https://cdn.example.test', 'redis_password' => 'secret',
            'media_offload_secret_key' => 'secret', 'cf_enable' => true, 'cf_api_token' => 'token',
            'cf_zone_id' => str_repeat('a', 32),
        ]);
        \WPTestState::$options[Settings::OPTION] = $saved;
        $clean = (new SettingsValidator())->sanitizeSettings([
            'cdn_url' => 'https://user:pass@example.com', 'cf_zone_id' => 'invalid',
            'media_offload_endpoint' => 'https://s3.example.test/path?query',
            'cdn_media_url' => '//cdn.example.test/path/', 'uptime_heartbeat_url' => 'https://monitor.example.test/ping?id=1',
        ]);
        $this->assertFalse($clean['cdn_enable']);
        $this->assertFalse($clean['cf_enable']);
        $this->assertSame('', $clean['media_offload_endpoint']);
        $this->assertSame('//cdn.example.test/path', $clean['cdn_media_url']);
        $this->assertSame('https://monitor.example.test/ping?id=1', $clean['uptime_heartbeat_url']);
        $this->assertFalse(SettingValues::canReuseCredentials(['redis_host' => 'other.example.test'], $saved));
        $this->assertFalse(SettingValues::canReuseCredentials(['media_offload_endpoint' => 'https://other.example.test'], $saved));
        $this->assertTrue(SettingValues::canReuseCredentials(['redis_password' => ''], $saved));
    }

    public function testCustomFoldersStayInsideContentAndListsOmitUrlCredentials(): void
    {
        $directory = wp_get_upload_dir()['basedir'];
        $clean = (new SettingsValidator())->sanitizeSettings([
            'image_custom_folders' => [$directory, dirname(WP_CONTENT_DIR), WP_CONTENT_DIR . '/..'],
        ]);
        $this->assertSame([realpath($directory)], $clean['image_custom_folders']);
        $safe = SettingValues::withoutSecrets([
            'preconnect_urls' => ['https://name:password@other.example', 'https://cdn.example'],
        ]);
        $this->assertSame(['https://cdn.example'], $safe['preconnect_urls']);
    }
}
