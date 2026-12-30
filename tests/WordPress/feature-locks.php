<?php

// wp eval-file tests/WordPress/feature-locks.php <provider> <locked-csv|-> <available-csv> <object-lock:0|1>
// Read-only assertions on a disposable WordPress site. Run in a new request after changing the provider.
use WPSCache\Bootstrap\Application;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\WordPress\DropInManager;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' || count($args) !== 4) {
    throw new RuntimeException('Run on a local WordPress installation with four arguments.');
}

[$provider, $paused, $available, $object] = $args;
$locks = FeatureConflicts::detect();
$settings = (new SettingsRepository())->load();
$defaults = Settings::defaults();
$saved = get_option(Settings::OPTION);
$loaded = (new ReflectionProperty(Application::class, 'settings'))->getValue(Application::boot());
$files = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$check($loaded->all() === $settings->all(), 'Plugin load order changed the effective settings.');
$check(($files->objectCacheConflict() !== null) === (bool) (int) $object, 'Wrong object cache owner.');
foreach ($paused === '-' ? [] : explode(',', $paused) as $key) {
    $check(isset($locks[$key]) && str_contains($locks[$key], $provider), 'Expected lock for ' . $key);
    $expected = $key === 'preload_interval' ? 'disabled' : (is_bool($defaults[$key]) ? false : $defaults[$key]);
    $check($settings->get($key) === $expected, 'Still running ' . $key);
}
foreach (explode(',', $available) as $key) {
    $check(array_key_exists($key, $defaults) && !isset($locks[$key]), 'Unexpected lock for ' . $key);
    $check($settings->get($key) === ($saved[$key] ?? $defaults[$key]), 'Lost value for ' . $key);
}
if ($paused === '-') {
    $check(!$locks, 'Unexpected locks on ' . implode(', ', array_keys($locks)));
}
$check($files->owns('advanced-cache.php') === $settings->enabled('html_cache'), 'Wrong early page reader.');
$check(!$settings->enabled('html_cache') || (defined('WP_CACHE') && WP_CACHE), 'WordPress skipped the early page reader.');
$check((bool) wp_next_scheduled('wpsc_scheduled_preload') === ($settings->enabled('html_cache')
    && $settings->string('preload_interval') !== 'disabled'), 'Wrong preload state.');
WP_CLI::success($provider . ' verified with ' . count($locks) . ' protected settings and object lock ' . $object . '.');
