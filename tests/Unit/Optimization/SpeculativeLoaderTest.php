<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Config\Settings;
use WPSCache\Optimization\Navigation\SpeculativeLoader;
use WPSCache\Tests\Framework\TestCase;

final class SpeculativeLoaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/tweaks-functions.php';
    }

    public function testDisabledAndAdminRequestsLeaveCoreAlone(): void
    {
        $loader = new SpeculativeLoader(Settings::defaults());
        $this->assertSame('speculative-navigation', $loader->id());
        $loader->boot();
        \WPTestState::$admin = true;
        (new SpeculativeLoader(['speculative_loading' => true]))->boot();
        $this->assertSame([], \WPTestState::$hooks);
    }

    public function testLegacyRuleUsesSiteBaseOptOutSelectorsAndOnlyPrettyGuestLinks(): void
    {
        (new SpeculativeLoader(['speculative_loading' => true]))->boot();
        $this->assertSame('', $this->footer());
        \WPTestState::$options = ['test_home_path' => '/site', 'permalink_structure' => '/%postname%/'];
        \WPTestState::$loggedIn = true;
        $this->assertSame('', $this->footer());
        \WPTestState::$loggedIn = false;
        $html = $this->footer();
        $this->assertSame(1, substr_count($html, 'type="speculationrules"'));
        preg_match('~<script type="speculationrules">(.+?)</script>~s', $html, $match);
        $rules = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $rule = $rules['prerender'][0];
        $this->assertSame('moderate', $rule['eagerness']);
        $conditions = $rule['where']['and'];
        $this->assertSame('/site/*', $conditions[0]['href_matches']);
        foreach (['/site/*\\?(.+)', '/site/*wp-admin*', '/site/checkout*', '/site/my-account*', '/site/*add-to-cart*'] as $path) {
            $this->assertTrue(in_array($path, $conditions[1]['not']['href_matches'], true), $path);
        }
        foreach (['nofollow', 'download', '.no-prefetch', '.no-prerender'] as $selector) {
            $this->assertContains($selector, $conditions[2]['not']['selector_matches']);
        }
        $this->assertContains('wpsc-smart-speculation', $html);
        $this->assertContains('origin !== location.origin', $html);
        $this->assertContains('saveData', $html);
    }

    public function testNativeRulesRespectExplicitConfigurationsAndOtherPluginExclusions(): void
    {
        // Isolate feature detection so native APIs do not leak into pre-6.8 test cases.
        $result = $this->runPhp([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1] . '/phpstan-bootstrap.php';
            require WPSC_PLUGIN_DIR . 'autoload.php';
            require $argv[1] . '/Framework/WordPress.php';
            require $argv[1] . '/Unit/Optimization/tweaks-functions.php';
            function wp_get_speculation_rules_configuration(): ?array { return null; }
            function wc_get_page_permalink(string $page, string $fallback): string {
                return $page === 'checkout' ? home_url('/site/kasse/') : $fallback;
            }
            WPTestState::$options = ['test_home_path' => '/site', 'permalink_structure' => '/%postname%/'];
            (new WPSCache\Optimization\Navigation\SpeculativeLoader(['speculative_loading' => true]))->boot();
            $auto = ['mode' => 'auto', 'eagerness' => 'auto'];
            $explicit = ['mode' => 'prefetch', 'eagerness' => 'conservative'];
            $filter = 'wp_speculation_rules_configuration';
            $results = [
                'disabled' => apply_filters($filter, null),
                'explicit' => apply_filters($filter, $explicit),
                'auto' => apply_filters($filter, $auto),
                'paths' => apply_filters('wp_speculation_rules_href_exclude_paths', ['/private/*']),
                'customFallback' => isset(WPTestState::$hooks['wp_footer']),
            ];
            apply_filters('wp_speculation_rules_href_exclude_paths', []);
            ob_start();
            do_action('wp_footer');
            $results['footer'] = ob_get_clean();
            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP, dirname(__DIR__, 2)]);
        $data = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(null, $data['disabled']);
        $this->assertSame(['mode' => 'prefetch', 'eagerness' => 'conservative'], $data['explicit']);
        $this->assertSame(['mode' => 'prerender', 'eagerness' => 'moderate'], $data['auto']);
        $this->assertTrue(in_array('/private/*', $data['paths'], true));
        $this->assertTrue(in_array('/kasse*', $data['paths'], true));
        $this->assertFalse($data['customFallback']);
        $this->assertFalse(str_contains($data['footer'], 'type="speculationrules"'));
        $this->assertContains('wpsc-smart-speculation', $data['footer']);
    }

    private function footer(): string
    {
        ob_start();
        try {
            do_action('wp_footer');
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
