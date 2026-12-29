<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Optimization\OptimizationMode;

/** Rule-based per-page asset unloader. Rule format: handle|script/style|URL wildcard|role wildcard. */
final readonly class ScriptManager implements Module
{
    /** @var list<string> */
    private array $rules;

    public function __construct(private Settings $settings)
    {
        $this->rules = $settings->strings('asset_unload_rules');
    }

    public function id(): string
    {
        return 'script-manager';
    }

    public function boot(): void
    {
        if ($this->rules !== [] && !is_admin()
            && (!$this->settings->enabled('optimization_safe_mode') || isset($_GET['wpsc_preview']))) {
            add_action('wp_enqueue_scripts', [$this, 'applyRules'], PHP_INT_MAX);
        }
    }

    public function applyRules(): void
    {
        // Plugin construction precedes the pluggable nonce and current-user functions.
        if (!OptimizationMode::allows($this->settings)) {
            return;
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = is_string($uri) ? (parse_url($uri, PHP_URL_PATH) ?: '/') : '/';
        $roles = ['visitor'];
        if (is_user_logged_in()) {
            $assigned = function_exists('wp_get_current_user') ? wp_get_current_user()->roles : [];
            $roles = $assigned === [] ? ['logged-in'] : array_map('sanitize_key', $assigned);
        }
        foreach ($this->rules as $line) {
            $parts = array_map('trim', explode('|', $line));
            [$handle, $type, $urlPattern, $rolePattern] = array_pad($parts, 4, '*');
            if ($handle === '' || count($parts) > 4 || !in_array($type, ['style', 'script'], true)
                || !$this->matches($path, $urlPattern)) {
                continue;
            }
            foreach ($roles as $role) {
                if (!$this->matches($role, $rolePattern)) {
                    continue;
                }
                if ($type === 'style') {
                    wp_dequeue_style($handle);
                } else {
                    wp_dequeue_script($handle);
                }
                do_action('wpsc_asset_unloaded', $handle, $type, $path, $role);
                break;
            }
        }
    }

    private function matches(string $value, string $pattern): bool
    {
        if ($pattern === '*' || $pattern === '') {
            return true;
        }
        if (!str_contains($pattern, '*')) {
            return strcasecmp($value, $pattern) === 0;
        }
        return preg_match('/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/i', $value) === 1;
    }
}
