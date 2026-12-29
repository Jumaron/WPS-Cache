<?php

declare(strict_types=1);

// Scope the doubles to these two modules, leaving the other test suites untouched.
namespace WPSCache\Optimization\WordPress;

function remove_action(string $hook, string $callback, int $priority = 10): void
{
    \WPTestState::$evicted['hooks'][] = "{$hook}:{$priority}:{$callback}";
}
function remove_filter(string $hook, string $callback, int $priority = 10): void
{
    remove_action($hook, $callback, $priority);
}
function wp_dequeue_style(string $handle): void { \WPTestState::$evicted['styles'][] = $handle; }
function wp_dequeue_script(string $handle): void { \WPTestState::$evicted['scripts'][] = $handle; }
function wp_deregister_script(string $handle): void { \WPTestState::$evicted['registered'][] = $handle; }
function home_url(string $path): string { return \home_url((string) get_option('test_home_path', '') . $path); }

namespace WPSCache\Optimization\Navigation;

function wp_print_inline_script_tag(string $data, array $attributes): void
{
    echo '<script ' . key($attributes) . '="' . esc_attr(current($attributes)) . '">' . $data . '</script>';
}
function doing_action(string $name): bool { return $name === 'wp_footer'; }
function home_url(string $path): string { return \home_url((string) get_option('test_home_path', '') . $path); }
