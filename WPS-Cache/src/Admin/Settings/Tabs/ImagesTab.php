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
        $renderer->renderCard('Local encoder status', 'Features activate automatically when the server supplies the needed encoder.', static function () use ($capabilities, $stats): void {
            echo '<div class="wpsc-capability-grid">';
            foreach (['imagick' => 'Imagick', 'gd' => 'GD', 'webp' => 'WebP', 'avif' => 'AVIF', 'animated_gif' => 'Animated GIF', 'exif' => 'EXIF', 'lossless_jpeg' => 'jpegtran', 'pdf' => 'Ghostscript PDF'] as $key => $label) {
                $available = !empty($capabilities[$key]);
                echo '<div class="wpsc-capability"><strong>' . esc_html($label) . '</strong><span class="wpsc-status-pill ' . ($available ? 'success' : 'warning') . '">' . ($available ? 'Available' : 'Unavailable') . '</span></div>';
            }
            echo '</div><p>Processed: <strong>' . esc_html((string) ($stats['processed'] ?? 0)) . '</strong> · Saved: <strong>' . esc_html(size_format((int) ($stats['bytes_saved'] ?? 0))) . '</strong> · Variants: <strong>' . esc_html((string) ($stats['variants'] ?? 0)) . '</strong></p>';
        }, 'dashicons-admin-tools');
        $renderer->formStart();
        $renderer->renderCard('Automation and safety', 'Originals are preserved before destructive operations.', static function () use ($renderer): void {
            $renderer->renderToggle('image_optimize_upload', 'Optimize new uploads', 'Processes originals and selected thumbnails after WordPress creates metadata.');
            $renderer->renderToggle('image_backup_originals', 'Back up originals', 'Creates a PHP-guarded sidecar for exact restore without exposing original bytes.');
            $renderer->renderToggle('image_preserve_original_file', 'Variant-only mode', 'Leaves source files byte-for-byte unchanged and generates only WebP/AVIF/LQIP delivery variants.');
            $renderer->renderToggle('image_lossless', 'Lossless/high-fidelity mode', 'PNG remains lossless; exact progressive JPEG optimization requires the diagnosed jpegtran binary.');
            $renderer->renderInput('image_quality', 'Lossy quality', 'Smart mode lowers quality slightly for very large images.', 'number', ['min' => 1, 'max' => 100]);
            $renderer->renderInput('image_max_width', 'Maximum width', 'Zero disables resizing.', 'number', ['min' => 0, 'max' => 12000]);
            $renderer->renderInput('image_max_height', 'Maximum height', 'Zero disables resizing.', 'number', ['min' => 0, 'max' => 12000]);
            $renderer->renderToggle('image_preserve_exif', 'Preserve EXIF metadata', 'Disable to strip metadata and reduce file size.');
            $renderer->renderToggle('image_smart_crop', 'Focal smart crop', 'Crops to maximum dimensions; the wpsc_image_crop_focus filter can supply subject coordinates.');
        }, 'dashicons-shield-alt');
        $renderer->renderCard('Formats and scope', 'Create browser-native next-generation variants alongside originals.', static function () use ($renderer): void {
            $renderer->renderToggle('image_generate_webp', 'Generate and deliver WebP', 'Requires Imagick or GD WebP support.');
            $renderer->renderToggle('image_generate_avif', 'Generate and deliver AVIF', 'Requires Imagick or GD AVIF support.');
            $renderer->renderTextarea('image_optimize_sizes', 'Thumbnail size allowlist', 'WordPress image-size names. Empty processes every generated size.');
            $renderer->renderTextarea('image_exclusions', 'Image exclusions', 'Path fragments that must never be processed.');
            $renderer->renderTextarea('image_custom_folders', 'Custom folders', 'Absolute folders below wp-content; used by the public API/provider integrations.');
            $renderer->renderInput('image_watermark_id', 'Watermark attachment ID', 'Imagick only. Zero disables watermarking.', 'number', ['min' => 0]);
        }, 'dashicons-format-image');
        $renderer->renderCard('Accessible image text', 'Generate alt text only when the WordPress attachment field is empty.', static function () use ($renderer): void {
            $renderer->renderToggle('image_ai_alt_provider', 'Generate missing alt text', 'Runs only for attachments whose alt text is empty. Custom providers can use the wpsc_generate_image_alt_text filter.');
            $renderer->renderConditionalGroup(['image_ai_alt_provider' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('image_ai_alt_openai', 'Use the built-in OpenAI vision provider', 'Supported image bytes are sent to the OpenAI API and usage may incur cost.');
                $renderer->renderConditionalGroup(['image_ai_alt_openai' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput('openai_api_key', 'OpenAI API key', 'Leave blank to keep the saved key. WPSC_OPENAI_API_KEY can also supply it from wp-config.php.', 'password');
                    $renderer->renderInput('openai_vision_model', 'Vision model', 'Choose a model that accepts image input.');
                }, 'all', 'OpenAI alt-text settings');
            }, 'all', 'Automatic alt-text settings');
        }, 'dashicons-universal-access-alt');
        $renderer->renderCard('Media offload', 'Upload attachment objects through a custom provider or the built-in S3-compatible adapter.', static function () use ($renderer): void {
            $renderer->renderToggle('media_offload_provider', 'Enable media-offload provider', 'Calls the documented wpsc_offload_media_file lifecycle and rewrites attachment/srcset URLs after verified HTTPS responses.');
            $renderer->renderConditionalGroup(['media_offload_provider' => ['1']], static function () use ($renderer): void {
                $renderer->renderToggle('media_offload_delete_local', 'Delete verified offloaded thumbnails', 'Never deletes originals. Keep disabled until restore behavior is tested.');
                $renderer->renderToggle('media_offload_s3', 'Use built-in S3-compatible adapter', 'Signs direct HTTPS requests with AWS Signature Version 4.');
                $renderer->renderConditionalGroup(['media_offload_s3' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput('media_offload_endpoint', 'S3 endpoint', 'HTTPS base URL for AWS S3 or a compatible path-style service.', 'url', ['placeholder' => 'https://s3.amazonaws.com']);
                    $renderer->renderInput('media_offload_region', 'Region', 'For example, us-east-1.');
                    $renderer->renderInput('media_offload_bucket', 'Bucket', 'The destination bucket name.');
                    $renderer->renderInput('media_offload_access_key', 'Access key', 'Leave blank to keep the saved credential.', 'password');
                    $renderer->renderInput('media_offload_secret_key', 'Secret key', 'Leave blank to keep the saved credential.', 'password');
                    $renderer->renderInput('media_offload_public_url', 'Public media origin', 'Optional HTTPS CDN or custom-domain base URL.', 'url');
                }, 'all', 'S3-compatible storage settings');
            }, 'all', 'Media offload settings');
        }, 'dashicons-cloud-upload');
        $renderer->renderCard('Adaptive delivery', 'Generate signed, cached, browser-selected responsive derivatives without exposing arbitrary filesystem paths.', static function () use ($renderer): void {
            $renderer->renderToggle('image_adaptive_delivery', 'Enable adaptive image service', 'Same-origin uploads receive width-descriptor srcsets; AVIF/WebP is negotiated when the encoder and browser support it.');
            $renderer->renderConditionalGroup(['image_adaptive_delivery' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('image_adaptive_quality', 'Adaptive quality', 'Applied to cached on-demand derivatives.', 'number', ['min' => 1, 'max' => 100]);
                $renderer->renderInput('image_adaptive_max_width', 'Largest adaptive width', 'Never upscales beyond the source dimensions.', 'number', ['min' => 1, 'max' => 12000]);
            }, 'all', 'Adaptive image settings');
            $renderer->renderToggle('image_background_optimization', 'Background-optimize existing media', 'WordPress cron processes the existing library in bounded resumable batches.');
            $renderer->renderConditionalGroup(['image_background_optimization' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('image_background_batch_size', 'Background batch size', 'Attachments processed per cron worker.', 'number', ['min' => 1, 'max' => 100]);
            }, 'all', 'Background optimization settings');
        }, 'dashicons-images-alt');
        $renderer->formEnd();
        $renderer->renderCard('Bulk media library', 'Processes media in resumable browser batches. Closing the tab safely pauses the run.', static function (): void {
            ?>
            <div id="wpsc-image-progress" class="wpsc-progress-container" hidden><progress id="wpsc-image-bar" aria-labelledby="wpsc-image-status" value="0" max="100"></progress><span id="wpsc-image-status" role="status">Ready</span></div>
            <button type="button" id="wpsc-start-image-bulk" class="wpsc-btn-primary"><span class="dashicons dashicons-images-alt2"></span> Optimize media library</button>
            <div class="wpsc-inline-tool wpsc-restore-tool"><label for="wpsc-restore-image-id">Restore attachment ID</label><input class="wpsc-input" id="wpsc-restore-image-id" type="number" min="1"><button type="button" id="wpsc-restore-image" class="wpsc-btn-secondary">Restore original</button></div>
            <?php
        }, 'dashicons-images-alt2');
    }
}
