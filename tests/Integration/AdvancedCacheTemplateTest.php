<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class AdvancedCacheTemplateTest extends TestCase
{
    public function testServesFreshCacheAndBypassesWooCommerceState(): void
    {
        $directory = $this->temporaryDirectory('advanced-cache');
        $content = $directory . '/wp-content';
        $cache = $content . '/cache/wps-cache/html/example.test';
        mkdir($cache, 0755, true);
        file_put_contents($cache . '/index.html', '<html>cached</html>');
        $runtime = $content . '/cache/wps-cache/runtime.php';
        file_put_contents($runtime, "<?php return ['ttl' => 3600, 'bypass_cookies' => ['wp_woocommerce_session_'], 'excluded_urls' => []];");

        $served = $this->runDropIn($directory, '');
        $this->assertSame('<html>cached</html>', $served);

        $bypassed = $this->runDropIn($directory, 'wp_woocommerce_session_hash=value');
        $this->assertSame('FALLTHROUGH', $bypassed);
    }

    public function testRedirectsAndUnresolvedNetworkPoliciesFallThrough(): void
    {
        $directory = $this->temporaryDirectory('advanced-cache-policy');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test/article', 0755, true);
        file_put_contents($root . 'html/example.test/article/index.html', 'cached');
        file_put_contents($root . 'runtime.php', '<?php return ["trailing_slash" => true];');
        $this->assertSame('cached', $this->runDropIn($directory, '', '/article/'));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/article'));
        file_put_contents($root . 'runtime.php', '<?php return ["defer_to_site" => true];');
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/article/'));
    }

    public function testUsesGeneratedTtlAndUrlExclusions(): void
    {
        $directory = $this->temporaryDirectory('advanced-cache-ttl');
        $content = $directory . '/wp-content';
        $cache = $content . '/cache/wps-cache/html/example.test';
        mkdir($cache, 0755, true);
        file_put_contents($cache . '/index.html', '<html>expired</html>');
        touch($cache . '/index.html', time() - 120);
        file_put_contents(
            $content . '/cache/wps-cache/runtime.php',
            "<?php return ['ttl' => 60, 'bypass_cookies' => [], 'excluded_urls' => ['/private']];",
        );

        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, ''));
        touch($cache . '/index.html');
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/private'));
    }

    public function testCanonicalizesTrackingQueriesAndRejectsDeniedQueries(): void
    {
        $directory = $this->temporaryDirectory('advanced-cache-query');
        $content = $directory . '/wp-content';
        $cache = $content . '/cache/wps-cache/html/example.test';
        mkdir($cache, 0755, true);
        file_put_contents($cache . '/index.html', '<html>canonical</html>');
        file_put_contents(
            $content . '/cache/wps-cache/runtime.php',
            "<?php return ['ttl' => 3600, 'query_mode' => 'variants', 'query_denylist' => ['preview'], 'ignored_query_params' => ['utm_*'], 'bypass_cookies' => []];",
        );

        $this->assertSame('<html>canonical</html>', $this->runDropIn($directory, '', '/?utm_source=newsletter'));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/?preview=1'));
    }

    public function testWriterAndReaderAgreeOnNestedQueryAndDeviceIdentity(): void
    {
        $directory = $this->temporaryDirectory('page-roundtrip');
        $bootstrap = var_export(dirname(__DIR__) . '/bootstrap.php', true);
        $writer = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            define('WPSC_CACHE_DIR', WP_CONTENT_DIR . '/cache/wps-cache/');
            PHP;
        $writer .= "\nrequire {$bootstrap};\n";
        $writer .= <<<'PHP'
            $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Android) Mobile';
            $_SERVER['REQUEST_URI'] = '/blog?filter[b]=two&filter[a]=one&utm_source=email';
            $settings = new WPSCache\Config\Settings();
            http_response_code(200);
            $cache = new WPSCache\Cache\Page\PageCache($settings);
            echo $cache->processOutput('<html>nested</html>');
            file_put_contents(WPSC_CACHE_DIR . 'runtime.php', '<?php return ["metrics_enabled" => true];');
            PHP;

        $html = $this->runScript($directory, $writer);
        $this->assertContains('WPS Cache:', $html);
        $uri = '/blog/?filter[a]=one&filter[b]=two';
        $agent = ['HTTP_USER_AGENT' => 'iPhone'];
        $this->assertSame($html, $this->runDropIn($directory, '', $uri, $agent));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', $uri));
        $this->assertSame($html, $this->runDropIn($directory, '', $uri, $agent + ['HTTP_ACCEPT_ENCODING' => 'br;q=0, gzip;q=0']));
        $gzip = $this->runDropIn($directory, '', $uri, $agent + ['HTTP_ACCEPT_ENCODING' => 'gzip']);
        $this->assertSame($html, gzdecode($gzip));

        $metrics = json_decode((string) file_get_contents($directory . '/wp-content/cache/wps-cache/page-metrics.json'), true);
        $this->assertSame(1, $metrics['misses']);
        $this->assertSame(3, $metrics['hits']);
        $this->assertSame(strlen($html) * 2 + strlen($gzip), $metrics['bytes_served']);
    }

    public function testExpiredEntryUsesOneRegenerationLockAndHonorsBypasses(): void
    {
        $directory = $this->temporaryDirectory('page-lock');
        $root = $directory . '/wp-content/cache/wps-cache/';
        $cache = $root . 'html/example.test/';
        mkdir($cache . 'feed/', 0755, true);
        file_put_contents($root . 'runtime.php', '<?php return ["ttl" => 60, "stale_ttl" => 300];');
        file_put_contents($cache . 'index.html', 'stale');
        file_put_contents($cache . 'feed/index.html', 'feed');
        touch($cache . 'index.html', time() - 90);

        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, ''));
        $this->assertFileExists($cache . 'index.html.lock');
        $this->assertSame('stale', $this->runDropIn($directory, ''));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/feed/'));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['HTTP_AUTHORIZATION' => 'Bearer x']));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['REQUEST_METHOD' => 'POST']));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, 'wordpress_logged_in_user=yes'));
    }

    private function runDropIn(string $directory, string $cookie, string $uri = '/', array $server = []): string
    {
        $template = var_export(WPSC_PLUGIN_DIR . 'includes/advanced-cache-template.php', true);
        $server += [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'example.test',
            'HTTP_COOKIE' => $cookie,
            'HTTP_ACCEPT_ENCODING' => '',
        ];
        $script = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            PHP;
        $script .= "\n\$_SERVER = " . var_export($server, true) . ";\ninclude {$template};\necho 'FALLTHROUGH';";
        return $this->runScript($directory, $script);
    }

    private function runScript(string $directory, string $script): string
    {
        $wrapper = $directory . '/run.php';
        file_put_contents($wrapper, $script);
        return $this->runPhp([PHP_BINARY, $wrapper]);
    }
}
