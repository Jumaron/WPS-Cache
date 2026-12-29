<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class TaxonomyCacheTest extends TestCase
{
    public function testPostUpdatesCaptureOldCategoryBeforeCoreChangesTheRelationship(): void
    {
        $this->exercise(<<<'PHP'
            $previous = clone $post;
            $manager->rememberPermalink(7);
            $post->post_name = 'new-slug';
            $manager->rememberTerms(7, 42, 'category');
            $manager->rememberTerms(7, [41], 'category');
            $assigned = [$b];
            $manager->termsChanged(7, [41], 'category');
            $manager->termsChanged(7, [2], [42], 'category');
            $manager->clearPreviousPermalink(7, $post, $previous);
            $manager->clearPost(7);
            check($cleared === [
                '/category/a/' => 1, '/a/original/' => 1, '/b/new-slug/' => 1,
                '/' => 1, '/category/b/' => 1,
            ]);
            PHP);
    }

    public function testDirectAppendAndRemovalOnlyClearAffectedTermsOnce(): void
    {
        $this->exercise(<<<'PHP'
            $manager->rememberTerms(7, 42, 'category');
            $assigned = [$a, $b];
            $manager->termsChanged(7, [2], [42], 'category');
            check($cleared === ['/a/original/' => 1, '/category/b/' => 1]);
            $cleared = [];
            $manager->rememberTerms(7, [41], 'category');
            $assigned = [$b];
            $manager->termsChanged(7, [41], 'category');
            check($cleared === ['/a/original/' => 1, '/b/original/' => 1, '/category/a/' => 1]);
            $cleared = [];
            $manager->rememberTerms(7, [42], 'category');
            $manager->termsChanged(7, [2], [42], 'category');
            check($cleared === []);
            PHP);
    }

    public function testUnpublishedPostsAndOtherBlogsCannotConsumePendingLinks(): void
    {
        $this->exercise(<<<'PHP'
            $manager->rememberTerms(7, 42, 'category');
            $assigned = [$b];
            $blog = 2;
            $manager->termsChanged(7, [2], [42], 'category');
            check($cleared === []);
            $blog = 1;
            $manager->termsChanged(7, [2], [42], 'category');
            check(isset($cleared['/a/original/'], $cleared['/b/original/']));
            $cleared = [];
            $post->post_status = 'trash';
            $manager->rememberTerms(7, [42], 'category');
            $assigned = [];
            $manager->termsChanged(7, [42], 'category');
            check($cleared === []);
            PHP);
    }

    private function exercise(string $assertions): void
    {
        $directory = $this->temporaryDirectory('taxonomy-purge');
        $script = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            require __AUTOLOAD__;
            class WP_Post {
                public $post_type = 'post', $post_status = 'publish', $post_name = 'original';
            }
            function check($ok) { if (!$ok) throw new Exception(json_encode($GLOBALS['cleared'])); }
            function get_current_blog_id() { return $GLOBALS['blog']; }
            function get_post($id) { return $GLOBALS['post']; }
            function get_post_status($id) { return get_post($id)->post_status; }
            function get_post_type($id) { return get_post($id)->post_type; }
            function get_post_type_archive_link($type) { return false; }
            function get_object_taxonomies($type) { return ['category']; }
            function is_object_in_taxonomy($type, $taxonomy) { return $taxonomy === 'category'; }
            function get_the_terms($id, $taxonomy) { return $GLOBALS['assigned']; }
            function get_term_link($term) { return home_url('/category/' . $term->slug . '/'); }
            function home_url($path) { return 'https://example.test' . $path; }
            function get_permalink($id) {
                $post = is_object($id) ? $id : get_post($id);
                // Core always looks up live category relationships, even for an old WP_Post.
                return home_url('/' . ($GLOBALS['assigned'][0]->slug ?? 'default') . '/' . $post->post_name . '/');
            }
            function do_action($hook, $url, $success) {
                $path = parse_url($url, PHP_URL_PATH);
                $GLOBALS['cleared'][$path] = ($GLOBALS['cleared'][$path] ?? 0) + 1;
            }
            $blog = 1;
            $manager = new WPSCache\Cache\CacheManager();
            $post = new WP_Post();
            $a = (object) ['term_id' => 1, 'term_taxonomy_id' => 41, 'slug' => 'a'];
            $b = (object) ['term_id' => 2, 'term_taxonomy_id' => 42, 'slug' => 'b'];
            $assigned = [$a];
            $cleared = [];
            PHP;
        $script = str_replace('__AUTOLOAD__', var_export(WPSC_PLUGIN_DIR . 'autoload.php', true), $script);
        $file = $directory . '/test.php';
        file_put_contents($file, $script . "\n" . $assertions . "\necho 'ok';");
        $this->assertSame('ok', $this->runPhp([PHP_BINARY, '-n', $file]));
    }
}
