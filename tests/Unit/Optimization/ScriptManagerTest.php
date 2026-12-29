<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Tests\Framework\TestCase;

final class ScriptManagerTest extends TestCase
{
    public function testPreviewValidationWaitsForWordPressPluggableFunctions(): void
    {
        $output = $this->runPhp([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1] . '/phpstan-bootstrap.php';
            require WPSC_PLUGIN_DIR . 'autoload.php';
            require $argv[1] . '/Framework/WordPress.php';
            $_GET['wpsc_preview'] = 'invalid';
            $settings = new WPSCache\Config\Settings([
                'optimization_safe_mode' => true, 'asset_unload_rules' => ['theme|style|*|*'],
            ]);
            (new WPSCache\Optimization\Assets\ScriptManager($settings))->boot();
            if (!function_exists('wp_verify_nonce')) {
                function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'valid' && $action === 'wpsc_optimization_preview'; }
            }
            if (!function_exists('wp_unslash')) {
                function wp_unslash(string $value): string { return $value; }
            }
            function wp_dequeue_style(string $handle): void { WPTestState::$evicted[] = $handle; }
            WPTestState::$admin = WPTestState::$loggedIn = true;
            do_action('wp_enqueue_scripts');
            $_GET['wpsc_preview'] = 'valid';
            do_action('wp_enqueue_scripts');
            echo json_encode(WPTestState::$evicted, JSON_THROW_ON_ERROR);
            PHP, dirname(__DIR__, 2)]);
        $this->assertSame(['theme'], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testMatchesPathsAndAllUserRolesBeforeTheCorePrintPass(): void
    {
        $output = $this->runPhp([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1] . '/phpstan-bootstrap.php';
            require WPSC_PLUGIN_DIR . 'autoload.php';
            require $argv[1] . '/Framework/WordPress.php';
            function wp_get_current_user(): object { return (object) ['roles' => ['reader', 'editor']]; }
            function wp_dequeue_style(string $handle): void { WPTestState::$evicted[] = "style/$handle"; }
            function wp_dequeue_script(string $handle): void { WPTestState::$evicted[] = "script/$handle"; }
            $settings = new WPSCache\Config\Settings(['asset_unload_rules' => [
                'album|style|/blog/*|visitor', 'writing|script|/blog/a|ed*', 'all|script|*|*',
                'other|style|/shop|*', 'invalid|script|*|*|extra', 'ignored|font|*|*',
            ]]);
            $events = [];
            add_action('wpsc_asset_unloaded', static function (...$args) use (&$events) { $events[] = $args; }, 10, 4);
            (new WPSCache\Optimization\Assets\ScriptManager($settings))->boot();
            $_SERVER['REQUEST_URI'] = '/blog/a?view=grid';
            do_action('wp_enqueue_scripts');
            WPTestState::$loggedIn = true;
            do_action('wp_enqueue_scripts');
            echo json_encode([WPTestState::$evicted, $events], JSON_THROW_ON_ERROR);
            PHP, dirname(__DIR__, 2)]);
        [$removed, $events] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['style/album', 'script/all', 'script/writing', 'script/all'], $removed);
        $this->assertSame(['album', 'style', '/blog/a', 'visitor'], $events[0]);
        $this->assertSame(['writing', 'script', '/blog/a', 'editor'], $events[2]);
        $this->assertSame(['all', 'script', '/blog/a', 'reader'], $events[3]);
    }
}
