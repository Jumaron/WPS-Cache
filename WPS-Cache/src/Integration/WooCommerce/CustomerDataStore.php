<?php

declare(strict_types=1);

namespace WPSCache\Integration\WooCommerce;

/** Reuse the core user_meta values while retaining WooCommerce's ordered row IDs. */
final class CustomerDataStore extends \WC_Customer_Data_Store
{
    private const int TTL = 900;

    private ?array $pending = null;

    public function read_meta(&$object)
    {
        $id = $object->get_id();
        if (!$id || $id !== get_current_user_id() || $object->get_object_read() || !doing_action('init')
            || wp_suspend_cache_addition() || !empty($GLOBALS['_wp_suspend_cache_invalidation'])) {
            return parent::read_meta($object);
        }

        $stamp = constant('WP_Object_Cache::WPSC_USER_META_GENERATION') . $id;
        $index = 'wpsc:wc-row-ids:' . $id;
        // Fetch all three together. A local copy of user_meta may predate a concurrent edit.
        $batch = wp_cache_get_multiple([$id, $stamp, $index], 'user_meta', true);
        $values = $batch[$id] ?? false;
        if (!is_array($values) || !$values) {
            return parent::read_meta($object);
        }
        $generation = $batch[$stamp] ?? false;
        $layout = $batch[$index] ?? false;
        if (is_string($generation) && is_array($layout) && ($layout[0] ?? null) === $generation && is_array($layout[1] ?? null)) {
            $rows = self::restore($layout[1], $values);
            if ($rows !== null) {
                return parent::filter_raw_meta_data($object, $rows);
            }
        }

        // Claim a generation before SQL. A concurrent delete invalidates the stamp,
        // so a late fill cannot reintroduce a deleted row ID, even for identical values.
        if (!is_string($generation)) {
            $generation = bin2hex(random_bytes(12));
            if (!wp_cache_add($stamp, $generation, 'user_meta', self::TTL)) {
                return parent::read_meta($object);
            }
        }
        $this->pending = [$object, $values, $index, $generation];
        try {
            return parent::read_meta($object);
        } finally {
            $this->pending = null;
        }
    }

    public function filter_raw_meta_data(&$object, $raw_meta_data)
    {
        if ($this->pending !== null && $this->pending[0] === $object && $raw_meta_data) {
            [, $values, $index, $generation] = $this->pending;
            $this->pending = null;
            $grouped = $ids = [];
            foreach ($raw_meta_data as $row) {
                $grouped[$row->meta_key][] = $row->meta_value;
                $ids[$row->meta_id] = $row->meta_key;
            }
            if ($grouped === $values && count($ids) === count($raw_meta_data)) {
                wp_cache_set($index, [$generation, $ids], 'user_meta', self::TTL);
            }
        }
        return parent::filter_raw_meta_data($object, $raw_meta_data);
    }

    private static function restore(array $ids, array $values): ?array
    {
        $rows = $positions = $counts = [];
        foreach ($values as $key => $list) {
            if (!is_array($list)) {
                return null;
            }
            $counts[$key] = count($list);
        }
        foreach ($ids as $id => $key) {
            if (!is_int($id) || $id <= 0 || !is_string($key)) {
                return null;
            }
            $offset = $positions[$key] ?? 0;
            if (!is_string($values[$key][$offset] ?? null)) {
                return null;
            }
            $rows[] = (object) ['meta_id' => (string) $id, 'meta_key' => $key, 'meta_value' => $values[$key][$offset]];
            $positions[$key] = $offset + 1;
        }
        return $positions === $counts ? $rows : null;
    }
}
