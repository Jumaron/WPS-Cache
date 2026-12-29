<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\Media\MediaOffloadProvider;
use WPSCache\Integration\Media\S3Storage;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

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
        $dir = wp_get_upload_dir()['basedir'] . '/media-retry';
        mkdir($dir, 0755, true);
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

    public function testThumbnailRemovalNeedsReadablePublicObjectAndManifest(): void
    {
        $base = wp_get_upload_dir()['basedir'];
        $full = $base . '/banner.jpg';
        $small = $base . '/banner-150x150.jpg';
        WPTestState::$attachmentFiles[51] = $full;
        file_put_contents($full, 'original');
        file_put_contents($small, 'small');
        $metadata = ['sizes' => [['file' => basename($small)], ['file' => basename($small)]]];
        $public = 'https://media.example.test/banner-150x150.jpg';
        $local = home_url('/wp-content/uploads/banner-150x150.jpg');
        $provider = new MediaOffloadProvider($this->settings(['media_offload_delete_local' => true]));
        foreach ([['code' => 403, 'size' => 5], ['code' => 200, 'size' => 7], ['code' => 200, 'size' => 5]] as $i => $response) {
            WPTestState::$remoteRequests = [];
            WPTestState::$responses[$public] = ['response' => ['code' => $response['code']], 'headers' => ['content-length' => $response['size']]];
            $provider->offloadAttachment($metadata, 51);
            $this->assertFileExists($full);
            $this->assertSame($i !== 2, is_file($small));
            $this->assertSame($i === 2 ? $public : $local, $provider->attachmentUrl($local, 51));
            $set = $provider->srcset([150 => ['url' => $local]], [], '', [], 51);
            $this->assertSame($i === 2 ? $public : $local, $set[150]['url']);
            $this->assertSame(3, count(WPTestState::$remoteRequests));
            $head = WPTestState::$remoteRequests[2];
            $this->assertSame('HEAD', $head['args']['method']);
            $this->assertSame($public, $head['url']);
            $this->assertFalse(isset($head['args']['headers']['Authorization']));
        }
    }

    public function testDeleteUsesTheOriginalBucketAndEncodedRelativeKey(): void
    {
        $dir = wp_get_upload_dir()['basedir'] . '/photos';
        mkdir($dir, 0755, true);
        $file = $dir . '/hero 1.jpg';
        file_put_contents($file, 'image');
        WPTestState::$attachmentFiles[50] = $file;
        $provider = new MediaOffloadProvider($this->settings());
        $provider->offloadAttachment([], 50);
        $this->assertSame('https://objects.example.test/bucket/photos/hero%201.jpg', WPTestState::$remoteRequests[0]['url']);
        $manifest = WPTestState::$postMeta[50]['_wpsc_offload_manifest'];
        $other = new MediaOffloadProvider($this->settings(['media_offload_bucket' => 'other']));
        $other->deleteRemote(50);
        $this->assertSame(1, count(WPTestState::$remoteRequests));
        WPTestState::$postMeta[50]['_wpsc_offload_manifest'] = $manifest;
        $provider->deleteRemote(50);
        $this->assertSame(2, count(WPTestState::$remoteRequests));
        $this->assertSame('DELETE', WPTestState::$remoteRequests[1]['args']['method']);
        $this->assertSame(WPTestState::$remoteRequests[0]['url'], WPTestState::$remoteRequests[1]['url']);
        $this->assertFileExists($file);
    }

    public function testStorageRejectsOutsideFilesUnsafeBasesAndInvalidKeys(): void
    {
        $outside = $this->temporaryDirectory('other') . '/outside.jpg';
        $local = wp_get_upload_dir()['basedir'] . '/valid.jpg';
        file_put_contents($outside, 'other');
        file_put_contents($local, 'data');
        $storage = new S3Storage($this->settings());
        $this->assertSame(null, $storage->upload($outside));
        foreach (['/absolute', '../file', 'a/../file', 'a\file', str_repeat('a', 1025)] as $key) {
            $storage->delete($key);
        }
        foreach (['http://objects.example.test', 'https://user@objects.example.test', 'https://objects.example.test/?a=1', 'https://objects.example.test/#x'] as $url) {
            foreach (['media_offload_public_url', 'media_offload_endpoint'] as $option) {
                $this->assertSame(null, (new S3Storage($this->settings([$option => $url])))->upload($local));
            }
        }
        $this->assertSame([], WPTestState::$remoteRequests);
        WPTestState::$responses['https://objects.example.test/bucket/valid.jpg'] = ['response' => ['code' => 202]];
        $this->assertSame(null, $storage->upload($local));
        $this->assertFileExists($local);
    }

    public function testUnverifiedAndUnrelatedFilesRemainLocal(): void
    {
        $base = wp_get_upload_dir()['basedir'];
        $names = ['photo-scaled.jpg', 'photo.jpg', 'photo-small.jpg', 'unrelated.jpg', 'photo-hidden.jpg'];
        foreach ($names as $name) {
            file_put_contents("$base/$name", 'image');
        }
        WPTestState::$attachmentFiles[52] = "$base/photo-scaled.jpg";
        $called = [];
        add_filter('wpsc_offload_media_file', static function ($value, $file) use (&$called): array {
            $called[] = basename($file);
            return ['url' => 'https://cdn.example.test/' . basename($file), 'verified' => basename($file) === 'photo-small.jpg' ? 'false' : true];
        }, 10, 2);
        $provider = new MediaOffloadProvider($this->settings(['media_offload_delete_local' => true]));
        $provider->offloadAttachment(['original_image' => 'photo.jpg', 'sizes' => [
            ['file' => 'photo.jpg'], ['file' => 'photo-small.jpg'], ['file' => 'unrelated.jpg'], ['file' => '../photo-hidden.jpg'],
        ]], 52);
        $this->assertSame(['photo-scaled.jpg', 'photo-small.jpg', 'unrelated.jpg'], $called);
        foreach ($names as $name) {
            $this->assertFileExists("$base/$name");
        }
        $this->assertSame([], WPTestState::$remoteRequests);
    }

    private function settings(array $overrides = []): Settings
    {
        return new Settings($overrides + [
            'media_offload_provider' => true,
            'media_offload_s3' => true,
            'media_offload_endpoint' => 'https://objects.example.test',
            'media_offload_region' => 'eu-central-1',
            'media_offload_bucket' => 'bucket',
            'media_offload_access_key' => 'test-only',
            'media_offload_secret_key' => 'test-only',
            'media_offload_public_url' => 'https://media.example.test',
        ]);
    }
}
