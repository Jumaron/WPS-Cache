<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class AdvancedCacheTemplateTest extends TestCase
{
    public function testIdentityRequiresACompleteRegularFileAndStreamsLargeResponses(): void
    {
        $directory = $this->temporaryDirectory('identity-file');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test', 0755, true);
        $page = $root . 'html/example.test/index.html';
        file_put_contents($root . 'runtime.php', '<?php return ["metrics_enabled" => false];');
        $headers = ['HTTP_ACCEPT_ENCODING' => 'identity'];
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', $headers));
        mkdir($page);
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', $headers));
        rmdir($page);
        file_put_contents($page, '');
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', $headers));
        $large = str_repeat('rendered HTML ', 85000);
        file_put_contents($page, $large);
        $this->assertTrue($large === $this->runDropIn($directory, '', '/', $headers));
        $headers['HTTP_IF_NONE_MATCH'] = '"' . hash('xxh128', $large) . '"';
        $this->assertSame('', $this->runDropIn($directory, '', '/', $headers));
        $this->assertFalse(is_file($root . 'page-metrics.json'));
    }

    public function testResponseIsFinishedBeforeMetricsAnd304AddsNoBytes(): void
    {
        $directory = $this->temporaryDirectory('post-response');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test', 0755, true);
        file_put_contents($root . 'html/example.test/index.html', 'fresh');
        file_put_contents($root . 'runtime.php', '<?php return ["metrics_enabled" => true];');
        $reader = var_export(WPSC_PLUGIN_DIR . 'includes/advanced-cache-template.php', true);
        $setup = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.test', 'HTTP_ACCEPT_ENCODING' => 'identity'];
            function fastcgi_finish_request(): bool {
                $file = WP_CONTENT_DIR . '/cache/wps-cache/page-metrics.json';
                $counts = is_file($file) ? json_decode(file_get_contents($file), true) : [];
                echo '|finish-' . http_response_code() . '-' . ($counts['hits'] ?? 0);
                return true;
            }
            PHP;
        $this->assertSame('fresh|finish-200-0', $this->runScript($directory, $setup . "\nrequire $reader;"));
        $setup .= "\n\$_SERVER['HTTP_IF_NONE_MATCH'] = '*';";
        $this->assertSame('|finish-304-1', $this->runScript($directory, $setup . "\nrequire $reader;"));
        $metrics = json_decode(file_get_contents($root . 'page-metrics.json'), true);
        $this->assertSame(2, $metrics['hits']);
        $this->assertSame(5, $metrics['bytes_served']);
    }

    public function testWarmHomeCannotInterceptCommandsOrBackgroundJobs(): void
    {
        $directory = $this->temporaryDirectory('wp-command');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test', 0755, true);
        file_put_contents($root . 'html/example.test/index.html', 'hot');
        file_put_contents($root . 'runtime.php', '<?php return [];');
        $this->assertSame('hot', $this->runDropIn($directory, ''));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['REQUEST_METHOD' => null]));
        foreach (['WP_CLI', 'DOING_CRON', 'DOING_AJAX', 'WP_INSTALLING'] as $constant) {
            $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', [], $constant));
        }
    }

    public function testSelectsAnAcceptableAvailableEncodingOrDefersToWordPress(): void
    {
        $directory = $this->temporaryDirectory('encodings');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test', 0755, true);
        $page = $root . 'html/example.test/index.html';
        file_put_contents($root . 'runtime.php', '<?php return [];');
        file_put_contents($page, 'identity');
        file_put_contents($page . '.gz', 'gzip');
        file_put_contents($page . '.br', 'br');
        foreach ([
            'gzip, deflate, br, zstd' => 'br',
            'gzip;q=1, br;q=0.1' => 'gzip',
            'identity;q=1, gzip;q=0.2' => 'identity',
            'br;q=0, *;q=1' => 'gzip',
            'identity;q=0, *;q=0' => 'FALLTHROUGH',
            '*;q=0, identity' => 'identity',
            'gzip;q=0.001' => 'gzip',
        ] as $accept => $expected) {
            $this->assertSame($expected, $this->runDropIn($directory, '', '/', ['HTTP_ACCEPT_ENCODING' => $accept]));
        }
        unlink($page . '.br');
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['HTTP_ACCEPT_ENCODING' => 'br, identity;q=0']));
    }

    public function testDisabledPolicyAndSensitiveQueriesDoNotServePreviouslyCachedContent(): void
    {
        $directory = $this->temporaryDirectory('restricted');
        $root = $directory . '/wp-content/cache/wps-cache/';
        mkdir($root . 'html/example.test', 0755, true);
        file_put_contents($root . 'html/example.test/index.html', 'hot');
        $config = new \WPSCache\Infrastructure\WordPress\EarlyCacheConfig($root . 'runtime.php');
        $this->assertTrue($config->write(new \WPSCache\Config\Settings(['html_cache' => false])));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, ''));
        $this->assertTrue($config->write(new \WPSCache\Config\Settings([
            'cache_query_mode' => 'ignore', 'cache_query_denylist' => ['custom_*'],
        ])));
        $this->assertSame('hot', $this->runDropIn($directory, '', '/?utm_medium=email'));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['HTTPS' => 'off']));
        $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', ['HTTP_HOST' => 'example.test:8081']));
        $this->assertSame('hot', $this->runDropIn($directory, '', '/', ['HTTP_HOST' => 'example.test:443']));
        foreach (['unapproved', 'moderation-hash', 'PREVIEW', 'wc-ajax', 'wpsc_preview', 'custom_token', 'p', 'page_id', 'paged', 'lang', 'sitemap', 'robots', 'favicon'] as $name) {
            $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/?' . $name . '=1'));
        }
        foreach (['HTTP_X_WP_NONCE' => 'test', 'HTTP_RANGE' => 'bytes=0-8', 'HTTP_CACHE_CONTROL' => 'no-store'] as $key => $value) {
            $this->assertSame('FALLTHROUGH', $this->runDropIn($directory, '', '/', [$key => $value]));
        }
    }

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
            $first = $cache->processOutput('<html>nested</html>');
            $published = glob(WPSC_CACHE_DIR . 'html/example.test/blog/*.html')[0];
            $lock = fopen($published . '.lock', 'c');
            flock($lock, LOCK_EX);
            $second = $cache->processOutput('<html>concurrent</html>');
            fclose($lock);
            if ($second !== '<html>concurrent</html>' || file_get_contents($published) !== $first) {
                throw new RuntimeException('Contending writer replaced another generation.');
            }
            echo $first;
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

    private function runDropIn(string $directory, string $cookie, string $uri = '/', array $server = [], string $constant = ''): string
    {
        $template = var_export(WPSC_PLUGIN_DIR . 'includes/advanced-cache-template.php', true);
        $server += [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'example.test',
            'HTTPS' => 'on',
            'HTTP_COOKIE' => $cookie,
            'HTTP_ACCEPT_ENCODING' => '',
        ];
        $script = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            PHP;
        if ($constant !== '') {
            $script .= "\ndefine(" . var_export($constant, true) . ", true);";
        }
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
