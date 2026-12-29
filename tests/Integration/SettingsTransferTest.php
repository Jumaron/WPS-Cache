<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Admin\SettingsTransferController;
use WPSCache\Tests\Framework\TestCase;

final class SettingsTransferTest extends TestCase
{
    public function testImportDecoderBoundsInputAndKeepsRecognizedValuesOnly(): void
    {
        $controller = new SettingsTransferController();
        $decode = new \ReflectionMethod($controller, 'decode');
        $payload = static fn(array $settings): string => json_encode(
            ['format' => 'wps-cache-settings', 'settings' => $settings],
            JSON_THROW_ON_ERROR
        );
        foreach ([
            '', '{', '{"format":"other","settings":{"html_cache":true}}', $payload(['unknown' => 'x']),
            $payload(['html_cache' => []]), $payload(['excluded_urls' => ['ok', ['nested']]]),
            $payload(['excluded_urls' => [str_repeat('a', 1_048_576)]]),
        ] as $invalid) {
            $this->assertSame([], $decode->invoke($controller, $invalid));
        }
        $valid = ['excluded_urls' => ['/one', '/two'], 'html_cache' => false, 'redis_password' => ''];
        $this->assertSame($valid, $decode->invoke($controller, $payload($valid + ['extra' => 'ignored'])));
    }

    public function testPresetIsDeterministicAndRollbackIsAllOrNothing(): void
    {
        $output = $this->request(<<<'PHP'
            $_POST = ['preset' => 'aggressive'];
            check($invoke('preset') === 'redirect');
            check($settings['js_defer_inline'] && $settings['remove_unused_css'] && $settings['media_lazy_backgrounds']);
            $_POST['preset'] = 'safe';
            check($invoke('preset') === 'redirect');
            foreach (['js_defer_inline', 'js_delay', 'js_defer', 'remove_unused_css', 'css_async', 'media_lazy_backgrounds'] as $key) {
                check(!$settings[$key]);
            }
            check($settings['settings_preset'] === 'safe' && $settings['cache_lifetime'] === 123);
            check($invoke('rollback') === 'redirect');
            check($settings['settings_preset'] === 'aggressive' && $settings['redis_password'] === 'private-password');
            $unchanged = $settings;
            WPSCache\Admin\Settings\SettingsHistory::record(['cf_enable' => true, 'cache_lifetime' => 999]);
            $before = count(WPSCache\Admin\Settings\SettingsHistory::snapshots());
            check($invoke('rollback') === 'redirect');
            check($settings === $unchanged && $before === count(WPSCache\Admin\Settings\SettingsHistory::snapshots()));
            echo 'ok';
            PHP);
        $this->assertSame('ok', $output);
    }

    public function testExportOmitsSecretsAndUnknownOptions(): void
    {
        $json = $this->request(<<<'PHP'
            $settings['cf_api_token'] = 'private-token';
            $settings['extra'] = 'private-extra';
            $settings['cdn_url'] = 'https://private-admin:private-pass@cdn.example.test';
            $controller->export();
            PHP);
        $this->assertFalse(str_contains($json, 'private-'));
        $payload = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        $this->assertSame('wps-cache-settings', $payload['format']);
        $this->assertSame(123, $payload['settings']['cache_lifetime']);
        $this->assertSame('', $payload['settings']['redis_password']);
        $this->assertFalse(isset($payload['settings']['extra']));
    }

    public function testActionsVerifyCapabilityNonceRequestMethodAndUploadSource(): void
    {
        $output = $this->request(<<<'PHP'
            $_POST = ['preset' => 'aggressive'];
            $before = $settings;
            foreach (['preset', 'rollback', 'export', 'import'] as $action) {
                $authorized = false;
                check($invoke($action) === '403');
                $authorized = true;
                $nonceValid = false;
                check($invoke($action) === 'nonce');
                $nonceValid = true;
                if ($action !== 'export') {
                    $_SERVER['REQUEST_METHOD'] = 'GET';
                    check($invoke($action) === '405');
                    $_SERVER['REQUEST_METHOD'] = 'POST';
                }
            }
            $_FILES['settings_file'] = ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__];
            check($invoke('import') === 'redirect');
            check($settings === $before);
            echo 'ok';
            PHP);
        $this->assertSame('ok', $output);
    }

    public function testMultisiteAdminCannotChangeSharedObjectCacheThroughPartialInput(): void
    {
        $this->assertSame('ok', $this->request(<<<'PHP'
            $multisite = true;
            $site = false;
            $network = true;
            $changes = ['redis_cache' => true, 'redis_host' => 'another.example.test', 'cache_lifetime' => 7200];
            $clean = $validator->sanitizeSettings($changes);
            check(!$clean['redis_cache'] && $clean['redis_host'] === '127.0.0.1' && $clean['cache_lifetime'] === 7200);
            $site = true;
            $network = false;
            check(!$validator->sanitizeSettings($changes)['redis_cache']);
            $network = true;
            check($validator->sanitizeSettings($changes)['redis_cache']);
            echo 'ok';
            PHP));
    }

    /** Simulate the option sanitizer and post-update hook in an isolated PHP process. */
    private function request(string $assertions): string
    {
        $script = <<<'PHP'
            <?php
            use WPSCache\Admin\Settings\SettingsValidator;
            use WPSCache\Admin\Settings\SettingsHistory;
            use WPSCache\Admin\SettingsTransferController;
            use WPSCache\Config\Settings;
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__);
            define('WPSC_VERSION', 'test');
            require __AUTOLOAD__;
            $validator = new SettingsValidator();
            $controller = new SettingsTransferController();
            $options = [];
            $settings = &$options[Settings::OPTION];
            $settings = ['cache_lifetime' => 123, 'redis_password' => 'private-password'] + Settings::defaults();
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $authorized = $nonceValid = $site = true;
            $multisite = $network = false;
            function check($condition) { if (!$condition) throw new Exception('Assertion failed'); }
            function is_multisite() { return $GLOBALS['multisite']; }
            function is_main_site() { return $GLOBALS['site']; }
            function current_user_can($capability) { return $capability === 'manage_network_options' ? $GLOBALS['network'] : $GLOBALS['authorized']; }
            function check_admin_referer($key) { if (!$GLOBALS['nonceValid']) throw new RuntimeException('nonce'); }
            function wp_die($message, $title, $args) { throw new RuntimeException((string) $args['response']); }
            function get_option($key, $fallback = false) { return $GLOBALS['options'][$key] ?? $fallback; }
            function update_option($key, $value, $autoload = null) {
                global $options, $validator;
                $previous = $options[$key] ?? null;
                if ($key === Settings::OPTION) $value = $validator->sanitizeSettings($value);
                if ($previous === $value) return false;
                $options[$key] = $value;
                if ($key === Settings::OPTION) SettingsHistory::record($previous);
                return true;
            }
            function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
            function esc_url_raw($value) { return $value; }
            function get_settings_errors() { return []; }
            function get_current_user_id() { return 1; }
            function get_transient() { return []; }
            function set_transient(...$args) {}
            function admin_url($url) { return $url; }
            function wp_safe_redirect($url) { throw new RuntimeException('redirect'); }
            function wp_json_encode($data, $flags) { return json_encode($data, $flags); }
            function nocache_headers() {}
            $invoke = static function ($method) use ($controller) {
                try { $controller->$method(); }
                catch (RuntimeException $exception) { return $exception->getMessage(); }
            };
            PHP;
        $file = $this->temporaryDirectory('settings-transfer') . '/case.php';
        $script = str_replace('__AUTOLOAD__', var_export(WPSC_PLUGIN_DIR . 'autoload.php', true), $script);
        file_put_contents($file, $script . "\n" . $assertions);
        return $this->runPhp([PHP_BINARY, '-n', $file]);
    }
}
