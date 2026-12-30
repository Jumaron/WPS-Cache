<?php
/** wp --require=tests/WordPress/customer-meta.php eval 'echo "Done\n";' on a disposable local site. */
use WPSCache\Integration\WooCommerce\CustomerDataStore;

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

$_SERVER['REQUEST_METHOD'] = 'GET';
WP_CLI::add_wp_hook('init', static function () {
    if (wp_get_environment_type() !== 'local' || !preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D', home_url())
        || !defined('WP_Object_Cache::WPSC_USER_META_GENERATION') || !class_exists('WC_Customer')) {
        throw new RuntimeException('Use disposable local WordPress with WooCommerce and WPS Redis.');
    }
    $checks = $reads = $filters = 0;
    $check = static function (bool $ok, string $reason) use (&$checks) {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
        ++$checks;
    };
    $id = wp_create_user('temp_' . bin2hex(random_bytes(6)), wp_generate_password());
    $check(is_int($id), 'fixture creation');
    $previous = get_current_user_id();
    $trace = static function ($sql) use (&$reads) {
        if (str_contains($sql, 'umeta_id as meta_id')) {
            ++$reads;
        }
        return $sql;
    };
    $observe = static function ($rows) use (&$filters) {
        ++$filters;
        return $rows;
    };
    try {
        wp_set_current_user($id);
        $check(apply_filters('woocommerce_customer_data_store', 'custom') === 'custom', 'preserve custom store');
        $check(apply_filters('woocommerce_customer_data_store', 'WC_Customer_Data_Store') === CustomerDataStore::class, 'stock store');
        add_user_meta($id, 'example', 'one');
        add_user_meta($id, 'other', ['x' => 42]);
        $second = add_user_meta($id, 'example', 'two');
        add_filter('query', $trace);
        add_filter('woocommerce_data_store_wp_user_read_meta', $observe);
        $load = static function (int $expected) use ($id, $check, &$reads, &$filters) {
            $before = $reads;
            $called = $filters;
            $customer = new WC_Customer($id);
            $check($reads === $before + $expected, 'unexpected SQL count at read ' . $called);
            $check($filters === $called + 1, 'WooCommerce filter must run once');
            $rows = (new WC_Customer_Data_Store())->read_meta($customer);
            $expectedData = array_values(array_map(static fn($r) => [(int) $r->meta_id, $r->meta_key, maybe_unserialize($r->meta_value)], $rows));
            $actual = array_values(array_map(static fn($m) => [$m->id, $m->key, $m->value], $customer->get_meta_data()));
            $check($actual === $expectedData, 'exact row IDs, order and values');
            return $customer;
        };
        $load(1);
        wp_cache_flush_runtime();
        $customer = $load(0);
        $check(empty($GLOBALS['_wp_suspend_cache_invalidation']), 'invalidation must stay enabled');
        $before = $reads;
        $customer->read_meta_data(true);
        $check($reads === $before + 1, 'forced read must reach SQL');
        $customer->update_meta_data('example', 'updated', $second);
        $customer->save_meta_data();
        $check(get_user_meta($id, 'example') === ['one', 'updated'], 'correct duplicate updated');
        $load(1);
        $load(0);
        $index = 'wpsc:wc-row-ids:' . $id;
        $old = wp_cache_get($index, 'user_meta');
        $check(!str_contains(serialize($old), 'updated'), 'no customer values copied');
        delete_metadata_by_mid('user', $second);
        $replacement = add_user_meta($id, 'example', 'updated');
        $check($replacement !== $second, 'new ID with identical data');
        $load(1);
        wp_cache_set($index, $old, 'user_meta', 60);
        $load(1); // Simulate a previous request completing its fill after eviction.
        $load(0);
        delete_user_meta($id, 'example', 'one');
        $load(1);
        $load(0);
        wp_cache_delete_multiple([$id], 'user_meta');
        $load(1);
        $load(0);
        clean_user_cache($id);
        $load(1);
        $load(0);
        wp_set_current_user(0);
        $load(1);
        echo "$checks WooCommerce metadata checks passed.\n";
    } finally {
        remove_filter('query', $trace);
        remove_filter('woocommerce_data_store_wp_user_read_meta', $observe);
        wp_set_current_user($previous);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($id);
    }
}, 90);
