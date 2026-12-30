<?php

/** Run with WP-CLI against a local, disposable test site with GD, cURL, WebP and AVIF. */
$avif = function_exists('imageavif') || (class_exists('Imagick') && Imagick::queryFormats('AVIF'));
if (!defined('WP_CLI') || !WP_CLI || !defined('WPSC_VERSION') || wp_get_environment_type() !== 'local'
    || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) || !$avif
    || !function_exists('imagewebp') || !function_exists('curl_init')) {
    throw new RuntimeException('Use a disposable local site with GD, cURL, WebP and AVIF.');
}
$settings = get_option('wpsc_settings');
if (!is_array($settings) || !empty($settings['media_offload_provider']) || !empty($settings['image_ai_alt_provider'])
    || !empty($settings['cf_enable']) || !empty($settings['image_optimize_upload'])) {
    throw new RuntimeException('Disable upload processors and external providers first.');
}
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$fetch = static function (string $url, string $accept): array {
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 15, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Accept: $accept"], CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw = curl_exec($request);
    $code = curl_getinfo($request, CURLINFO_HTTP_CODE);
    $location = curl_getinfo($request, CURLINFO_REDIRECT_URL);
    if ($raw === false) {
        throw new RuntimeException(curl_error($request));
    }
    return [$code, $location, $raw, substr($raw, curl_getinfo($request, CURLINFO_HEADER_SIZE))];
};
$test = array_replace($settings, [
    'image_adaptive_delivery' => true, 'image_generate_webp' => true, 'image_generate_avif' => true,
    'image_backup_originals' => true, 'image_preserve_original_file' => false, 'image_lossless' => false,
    'image_max_width' => 320, 'image_max_height' => 320, 'image_quality' => 74, 'cdn_enable' => false,
]);
$uploads = wp_upload_dir();
$dir = $uploads['path'] . '/wpsc-media-' . bin2hex(random_bytes(6));
$file = $dir . '/check.jpg';
$id = 0;
$stats = get_option('wpsc_image_stats');
$count = WPSCache\Optimization\Media\AttachmentBatch::total();
try {
    update_option('wpsc_settings', $test);
    wp_mkdir_p($dir);
    $image = imagecreatetruecolor(640, 360);
    for ($y = 0; $y < 360; ++$y) {
        imageline($image, 0, $y, 639, $y, ($y * 1234567) & 0xffffff);
    }
    imagejpeg($image, $file, 99);
    unset($image);
    $original = hash_file('sha256', $file);
    $id = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => 'Local media check', 'post_status' => 'inherit'], $file);
    $check($id > 0, 'Attachment insert failed.');
    wp_update_attachment_metadata($id, ['width' => 640, 'height' => 360, 'filesize' => filesize($file)]);
    $check(WPSCache\Optimization\Media\AttachmentBatch::total() === $count + 1, 'Attachment count is incorrect.');
    $check(WPSCache\Optimization\Media\AttachmentBatch::after($id - 1, 1) === [$id], 'Cursor skipped the attachment.');
    $optimizer = new WPSCache\Optimization\Media\ImageOptimizer(new WPSCache\Config\Settings($test));
    $result = $optimizer->optimizeFile($file, $id);
    $check(!empty($result['success']), 'JPEG optimization failed.');
    $optimizer->refreshAttachment($id, $file);
    $metadata = wp_get_attachment_metadata($id);
    $check($metadata['width'] === 320 && $metadata['height'] === 180 && $metadata['filesize'] === filesize($file), 'Stale dimensions or byte count.');
    $files = WPSCache\Optimization\Media\ImageVariants::generatedFiles($file);
    $check(isset($files['avif'], $files['webp']), 'Generated formats are missing.');
    $hash = hash_file('sha256', $file);
    $optimizer->optimizeFile($file, $id);
    $check(hash_file('sha256', $file) === $hash, 'Repeated work changed this image twice.');
    $url = wp_get_attachment_url($id);
    $picture = (new WPSCache\Optimization\Html\NextGenImageDelivery($test))->process('<img src="' . $url . '">');
    $check(str_contains($picture, 'check.jpg.webp') && str_contains($picture, 'check.jpg.avif'), 'Missing picture markup.');
    $adaptive = new WPSCache\Optimization\Media\AdaptiveImageService($test);
    $signed = $adaptive->transformUrl($url, 160);
    foreach (['image/avif,image/webp,*/*' => 'avif', 'image/avif;q=0,image/webp' => 'webp',
        'image/webp;q=0.1,image/jpeg;q=1' => 'jpg'] as $accept => $expected) {
        [$code, $target, $headers] = $fetch($signed, $accept);
        $check($code === 302 && str_starts_with($target, home_url('/')) && str_ends_with($target, '.' . $expected), 'Incorrect adaptive delivery for ' . $expected . ' HTTP ' . $code);
        $check(preg_match('/^Vary:.*\bAccept\b/im', $headers) === 1, 'Missing Accept variation.');
        [$assetStatus, , , $body] = $fetch($target, '*/*');
        $dimensions = getimagesizefromstring($body);
        $check($assetStatus === 200 && $dimensions && $dimensions[0] === 160 && $dimensions[1] === 90, 'Invalid adaptive image.');
        $check($fetch($signed, $accept)[1] === $target, 'Adaptive target changed on repeat.');
    }
    $check($fetch($signed, 'image/webp;q=0,*/*;q=0')[0] === 406, 'Rejected format was served.');
    $check($fetch(str_replace('width=160', 'width=165', $signed), '*/*')[0] === 403, 'Changed size was accepted.');
    $check($optimizer->restore($file) && hash_file('sha256', $file) === $original, 'Original bytes failed to restore.');
    $optimizer->refreshAttachment($id, $file);
    $check(wp_get_attachment_metadata($id)['width'] === 640, 'Restored dimensions were stale.');
    $check(WPSCache\Optimization\Media\ImageVariants::generatedFiles($file) === [], 'Old variants survived restore.');
    $optimizer->optimizeFile($file, $id);
    wp_delete_attachment($id, true);
    $id = 0;
    $check(!file_exists($file . '.wps-image.json') && !file_exists($file . '.webp') && !file_exists($file . '.wps-original.php'), 'Attachment delete left generated files.');
} finally {
    if ($id > 0) {
        wp_delete_attachment($id, true);
    }
    WPSCache\Infrastructure\Filesystem\CacheDirectory::removeTree($dir);
    update_option('wpsc_settings', $settings);
    $stats === false ? delete_option('wpsc_image_stats') : update_option('wpsc_image_stats', $stats, false);
}
WP_CLI::success("$checks local media checks passed.");
