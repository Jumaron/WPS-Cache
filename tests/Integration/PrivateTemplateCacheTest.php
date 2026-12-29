<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class PrivateTemplateCacheTest extends TestCase
{
    public function testSessionBoundTemplateReuseAndPurge(): void
    {
        $site = $this->temporaryDirectory('private-templates');
        mkdir($site . '/private');
        mkdir($site . '/public');
        $script = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/public/');
            define('WPSC_PRIVATE_CACHE_DIR', __DIR__ . '/private');
            require $argv[1];
            class WP_Post {
                public $ID = 8, $post_modified_gmt = '2026-01-01', $post_password = '', $post_status = 'publish';
            }
            function get_queried_object() { return $GLOBALS['post']; }
            function is_post_publicly_viewable($post) { return true; }
            function wp_get_current_user() { return $GLOBALS['user']; }
            function get_current_user_id() { return wp_get_current_user()->ID; }
            function wp_get_session_token() { return $GLOBALS['token']; }
            function wp_nonce_tick() { return 12; }
            function get_locale() { return 'en_US'; }
            function is_preview() { return false; }
            function is_embed() { return false; }
            function nocache_headers() { $GLOBALS['noStore']++; }
            $noStore = 0;
            $post = new WP_Post();
            $user = (object) ['ID' => 7, 'roles' => ['subscriber'], 'allcaps' => ['read' => true]];
            $token = 'session-alpha';
            WPTestState::$loggedIn = WPTestState::$singular = true;
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['REQUEST_URI'] = '/article/';
            http_response_code(200);
            $cache = new WPSCache\Cache\Page\PageCache(new WPSCache\Config\Settings(['cache_logged_in_roles' => ['subscriber']]));
            $cache->boot();
            function render($value) {
                $level = ob_get_level();
                ob_start();
                if (apply_filters('template_include', __FILE__) !== '') {
                    echo "<html>$value</html>";
                }
                while (ob_get_level() > $level + 1) ob_end_flush();
                return strip_tags(ob_get_clean());
            }
            $results = [render('first'), render('warm')];
            $token = 'session-beta';
            $results[] = render('separate session');
            $user->ID = 9;
            $results[] = render('other user');
            $user->roles = ['editor'];
            $results[] = render('ineligible role');
            $user->roles = ['subscriber'];
            $post->post_password = 'protected';
            $results[] = render('protected');
            $post->post_password = '';
            $results[] = render('still warm');
            $cache->purgeUrl(home_url('/article/'));
            $results[] = render('purged');
            $results[] = $noStore;
            $results[] = is_dir(WPSC_CACHE_DIR . 'html');
            echo json_encode($results);
            PHP;
        file_put_contents($site . '/exercise.php', $script);
        $output = $this->runPhp([PHP_BINARY, $site . '/exercise.php', dirname(__DIR__) . '/bootstrap.php']);
        $this->assertSame([
            'first', 'first', 'separate session', 'other user', 'ineligible role', 'protected', 'other user', 'purged', 6, false,
        ], json_decode($output, true));
    }
}
