<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

/** Stable pagination across deletions. Query only the IDs needed for this batch. */
final class AttachmentBatch
{
    private const string TYPES = "post_type = 'attachment' AND post_status = 'inherit'
        AND post_mime_type IN ('image/jpeg','image/png','image/gif','image/webp','image/avif','application/pdf')";

    /** @return list<int> */
    public static function after(int $cursor, int $size, int $legacyOffset = 0, bool $includePdf = true): array
    {
        global $wpdb;
        $cursor = max(0, $cursor);
        $size = max(1, min(101, $size));
        $offset = $cursor === 0 && $legacyOffset > 0 ? ' OFFSET ' . $legacyOffset : '';
        $where = self::TYPES . ($includePdf ? '' : " AND post_mime_type <> 'application/pdf'");
        $ids = $wpdb->get_col("SELECT ID FROM $wpdb->posts WHERE ID > $cursor AND $where ORDER BY ID LIMIT $size$offset");
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not read the media library.');
        }
        return array_values(array_map('intval', $ids));
    }

    public static function total(): int
    {
        global $wpdb;
        $where = self::TYPES;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE $where");
    }
}
