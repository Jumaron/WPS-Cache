<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\Media\MediaOffloadProvider;
use WPSCache\Tests\Framework\TestCase;

final class MediaOffloadProviderTest extends TestCase
{
    public function testBuiltInS3AdapterSignsUploadsAndRewritesUrls(): void
    {
        $uploads = wp_get_upload_dir();
        $file = $uploads['basedir'] . '/2026/hero.jpg';
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, 'test-image');
        \WPTestState::$attachmentFiles[42] = $file;
        $provider = new MediaOffloadProvider(new Settings([
            'media_offload_provider' => true,
            'media_offload_s3' => true,
            'media_offload_endpoint' => 'https://objects.example.test',
            'media_offload_region' => 'eu-central-1',
            'media_offload_bucket' => 'wps-media',
            'media_offload_access_key' => 'access-key',
            'media_offload_secret_key' => 'secret-key',
            'media_offload_public_url' => 'https://media.example.test',
        ]));

        $provider->offloadAttachment([], 42);

        $this->assertSame(1, count(\WPTestState::$remoteRequests));
        $request = \WPTestState::$remoteRequests[0];
        $this->assertContains('/wps-media/2026/hero.jpg', $request['url']);
        $this->assertContains('AWS4-HMAC-SHA256 Credential=access-key/', (string) $request['args']['headers']['Authorization']);
        $rewritten = $provider->attachmentUrl('https://example.test/wp-content/uploads/2026/hero.jpg', 42);
        $this->assertSame('https://media.example.test/2026/hero.jpg', $rewritten);

        @unlink($file);
        @rmdir(dirname($file));
    }

    public function testVerifiedVariantKeepsItsUrlAcrossPartialRetriesAndOriginalStaysLocal(): void
    {
        $dir = $this->temporaryDirectory('media-retry');
        $original = $dir . '/photo.jpg';
        $small = $dir . '/photo-small.jpg';
        file_put_contents($original, 'original');
        file_put_contents($small, 'small');
        \WPTestState::$attachmentFiles[9] = $original;
        add_filter('wpsc_offload_media_file', static fn($result, $file) => [
            'url' => 'https://media.example.test/' . basename($file), 'verified' => true,
        ], 10, 2);
        $provider = new MediaOffloadProvider(new Settings(['media_offload_delete_local' => true]));
        $metadata = ['sizes' => [['file' => 'photo-small.jpg'], ['file' => 'photo.jpg']]];
        $provider->offloadAttachment($metadata, 9);
        $provider->offloadAttachment($metadata, 9);
        $this->assertFileExists($original);
        $this->assertFalse(is_file($small));
        $this->assertSame('https://media.example.test/photo-small.jpg', $provider->attachmentUrl(home_url('/photo-small.jpg'), 9));
    }

    public function testPartialOffloadUsesEachSubsizeLocationInsteadOfInheritingTheOriginalHost(): void
    {
        $uploads = wp_get_upload_dir();
        \WPTestState::$attachmentFiles[9] = $uploads['basedir'] . '/2026/photo.jpg';
        \WPTestState::$postMeta[9]['_wpsc_offload_manifest'] = [
            'photo.jpg' => ['url' => 'https://media.example.test/source/photo.jpg'],
            'photo-small.jpg' => ['url' => 'https://thumbs.example.test/small.jpg'],
        ];
        $provider = new MediaOffloadProvider(new Settings(['media_offload_provider' => true]));
        $provider->boot();
        $medium = ['https://media.example.test/source/photo-medium.jpg', 300, 200, true];
        $local = $uploads['baseurl'] . '/2026/photo-medium.jpg';
        $this->assertSame([$local, 300, 200, true], apply_filters('wp_get_attachment_image_src', $medium, 9));
        $other = ['https://elsewhere.example.test/source/photo-medium.jpg', 300, 200, true];
        $this->assertSame($other, $provider->imageSource($other, 9));
        $this->assertSame(false, $provider->imageSource(false, 9));

        unset(\WPTestState::$postMeta[9]['_wpsc_offload_manifest']['photo.jpg']);
        $small = [$uploads['baseurl'] . '/2026/photo-small.jpg', 150, 100, true];
        $this->assertSame(['https://thumbs.example.test/small.jpg', 150, 100, true], $provider->imageSource($small, 9));
    }
}
