<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class ImagesTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $capabilities = apply_filters('wpsc_image_optimizer_capabilities', []);
        $stats = get_option('wpsc_image_stats', []);
        $stats = is_array($stats) ? $stats : [];
        $renderer->renderCard('Server capabilities', 'Check which formats and image tools this server supports.', static function () use ($capabilities, $stats): void {
            echo '<div class="wpsc-capability-grid">';
            foreach (['imagick' => 'Imagick', 'gd' => 'GD', 'webp' => 'WebP', 'avif' => 'AVIF', 'animated_gif' => 'Animated GIF', 'exif' => 'EXIF', 'lossless_jpeg' => 'jpegtran', 'pdf' => 'Ghostscript PDF'] as $key => $label) {
                $available = !empty($capabilities[$key]);
                echo '<div class="wpsc-capability"><strong>' . esc_html($label) . '</strong><span class="wpsc-status-pill ' . ($available ? 'success' : 'warning') . '">' . ($available ? 'Available' : 'Unavailable') . '</span></div>';
            }
            echo '</div><p>Processed: <strong>' . esc_html((string) ($stats['processed'] ?? 0)) . '</strong> · Saved: <strong>' . esc_html(size_format((int) ($stats['bytes_saved'] ?? 0))) . '</strong> · Variants: <strong>' . esc_html((string) ($stats['variants'] ?? 0)) . '</strong></p>';
        }, 'tools');
        $renderer->formStart();

        $renderer->renderCard('Automation and backups', 'Choose when to process images and how to protect your original files.', static function () use ($renderer): void {
            $renderer->renderToggle('image_backup_originals', 'Back up originals', 'Save a PHP-protected copy before changing an original so you can restore it later.');
            $renderer->renderToggle('image_preserve_original_file', 'Keep original files unchanged', 'Only create WebP, AVIF or low-quality preview copies from JPEG and PNG files.');
            $renderer->renderToggle('image_optimize_upload', 'Optimize new uploads', 'Process originals and selected thumbnails after WordPress creates image metadata.');
            $renderer->renderToggle('image_background_optimization', 'Optimize existing media in the background', 'WordPress processes the library in scheduled batches, resuming where it left off.');
            $renderer->renderConditionalGroup(['image_background_optimization' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('image_background_batch_size', 'Background batch size', 'Set how many attachments to process per scheduled task.', 'number', ['min' => 1, 'max' => 100]);
            }, 'all', 'Background optimization settings');
        }, 'clock');

        $renderer->renderCard('Compression and formats', 'Choose image quality and create smaller copies for compatible browsers.', static function () use ($renderer): void {
            $renderer->renderToggle('image_lossless', 'Lossless and high-quality compression', 'PNG compression stays lossless. Lossless progressive JPEG compression requires jpegtran.');
            $renderer->renderInput('image_quality', 'Compression quality', 'Choose 1–100. Higher values preserve more detail. Very large images may use slightly lower quality.', 'number', ['min' => 1, 'max' => 100]);
            $renderer->renderToggle('image_preserve_exif', 'Preserve EXIF metadata', 'Turn off to strip metadata and reduce file size.');
            $renderer->renderToggle('image_generate_webp', 'Generate and deliver WebP', 'Requires Imagick or GD WebP support.');
            $renderer->renderToggle('image_generate_avif', 'Generate and deliver AVIF', 'Requires Imagick or GD AVIF support.');
        }, 'images');

        $renderer->renderCard('Resizing and watermarks', 'Set size limits for large uploads and optionally apply a watermark.', static function () use ($renderer): void {
            $renderer->renderInput('image_max_width', 'Maximum width (px)', 'Set either dimension to 0 to turn off resizing.', 'number', ['min' => 0, 'max' => 12000]);
            $renderer->renderInput('image_max_height', 'Maximum height (px)', 'Set either dimension to 0 to turn off resizing.', 'number', ['min' => 0, 'max' => 12000]);
            $renderer->renderToggle('image_smart_crop', 'Crop around the subject', 'Imagick crops to the maximum dimensions. The wpsc_image_crop_focus filter can set the focal point.');
            $renderer->renderInput('image_watermark_id', 'Watermark attachment ID', 'Requires Imagick. Set to 0 to turn off watermarking.', 'number', ['min' => 0]);
        }, 'tweaks');

        $renderer->renderCard('Files to process', 'Choose which thumbnail sizes, images and folders to include.', static function () use ($renderer): void {
            $renderer->renderTextarea('image_optimize_sizes', 'Thumbnail sizes to optimize', 'Enter one WordPress size name per line. Leave blank for all generated sizes.');
            $renderer->renderTextarea('image_exclusions', 'Image exclusions', 'Enter one path fragment per line to skip matching files.');
            $renderer->renderTextarea('image_custom_folders', 'Custom folders', 'Enter one absolute folder path under wp-content per line for API and provider integrations.');
        }, 'images');

        $renderer->renderCard('Adaptive delivery', 'Let browsers choose from cached image sizes served through signed URLs.', static function () use ($renderer): void {
            $renderer->renderToggle('image_adaptive_delivery', 'Serve adaptive images', 'Offer multiple widths for local uploads. Use AVIF or WebP when both the server and browser support it.');
            $renderer->renderConditionalGroup(['image_adaptive_delivery' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('image_adaptive_quality', 'Adaptive quality', 'Set the quality of images generated on demand from 1 to 100.', 'number', ['min' => 1, 'max' => 100]);
                $renderer->renderInput('image_adaptive_max_width', 'Maximum adaptive width (px)', 'Images stay at or below their original width.', 'number', ['min' => 1, 'max' => 12000]);
            }, 'all', 'Adaptive image settings');
        }, 'delivery');

        $renderer->renderCard('Alternative text', 'Generate descriptions for images without alt text. Existing descriptions stay unchanged.', static function () use ($renderer): void {
            $renderer->renderToggle('image_ai_alt_provider', 'Generate missing alt text', 'Use the built-in provider or connect a custom one through the wpsc_generate_image_alt_text filter.');
            $renderer->renderConditionalGroup(['image_ai_alt_provider' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('image_ai_alt_openai', 'Use OpenAI for alt text', 'This sends supported images to the OpenAI API and may incur charges.', ['data-requires-parent' => 1]);
                $renderer->renderConditionalGroup(['image_ai_alt_openai' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput('openai_api_key', 'OpenAI API key', 'Leave blank to keep the saved key. You can also set WPSC_OPENAI_API_KEY in wp-config.php.', 'password');
                    $renderer->renderInput('openai_vision_model', 'Vision model', 'Choose a model that accepts image input.');
                }, 'all', 'OpenAI alt-text settings');
            }, 'all', 'Automatic alt-text settings');
        }, 'images');

        $renderer->renderCard('Media offload', 'Store media with a custom provider or an S3-compatible service.', static function () use ($renderer): void {
            $renderer->renderToggle('media_offload_provider', 'Offload media files', 'Use the wpsc_offload_media_file hook and replace attachment and srcset URLs with HTTPS URLs from the provider.');
            $renderer->renderConditionalGroup(['media_offload_provider' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('media_offload_delete_local', 'Delete local thumbnails after verified uploads', 'Originals stay on this server. Leave this off until you have tested restoring thumbnails.', ['data-requires-parent' => 1]);
                $renderer->renderToggle('media_offload_s3', 'Use the built-in S3 adapter', 'Sign direct HTTPS requests with AWS Signature Version 4.', ['data-requires-parent' => 1]);
                $renderer->renderConditionalGroup(['media_offload_s3' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput('media_offload_endpoint', 'S3 endpoint', 'HTTPS base URL for AWS S3 or a compatible path-style service.', 'url', ['placeholder' => 'https://s3.amazonaws.com']);
                    $renderer->renderInput('media_offload_region', 'Region', 'For example, us-east-1.');
                    $renderer->renderInput('media_offload_bucket', 'Bucket', 'The destination bucket name.');
                    $renderer->renderInput('media_offload_access_key', 'Access key', 'Leave blank to keep the saved credential.', 'password');
                    $renderer->renderInput('media_offload_secret_key', 'Secret key', 'Leave blank to keep the saved credential.', 'password');
                    $renderer->renderInput('media_offload_public_url', 'Public media origin', 'Optional HTTPS base URL for a CDN or custom domain.', 'url');
                }, 'all', 'S3-compatible storage settings');
            }, 'all', 'Media offload settings');
        }, 'cdn');

        $renderer->formEnd();
        if (isset($renderer->locks['image_optimize_upload'])) {
            return;
        }
        $renderer->renderCard('Bulk optimization and restore', 'Save your settings before starting. Keep this tab open until all batches finish.', static function (): void {
            ?>
            <div id="wpsc-image-progress" class="wpsc-progress-container" hidden><progress id="wpsc-image-bar" aria-labelledby="wpsc-image-status" value="0" max="100"></progress><span id="wpsc-image-status" role="status">Ready</span></div>
            <button type="button" id="wpsc-start-image-bulk" class="wpsc-btn-primary"><span class="dashicons dashicons-images-alt2"></span> Optimize media library</button>
            <button type="button" id="wpsc-stop-image-bulk" class="wpsc-btn-secondary" hidden>Stop after this file</button>
            <div class="wpsc-inline-tool wpsc-restore-tool"><label for="wpsc-restore-image-id">Attachment ID</label><input class="wpsc-input" id="wpsc-restore-image-id" type="number" min="1"><button type="button" id="wpsc-restore-image" class="wpsc-btn-secondary">Restore original</button></div>
            <?php
        }, 'images');
    }
}
