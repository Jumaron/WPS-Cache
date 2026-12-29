<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\Media\AltTextProvider;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class AltTextProviderTest extends TestCase
{
    private const string RESPONSES = 'https://api.openai.com/v1/responses';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/alt-functions.php';
    }

    public function testExtractsTextFromRawResponsesApiPayload(): void
    {
        $text = AltTextProvider::extractResponseText([
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => 'A red bicycle beside a brick wall.',
                ]],
            ]],
        ]);

        $this->assertSame('A red bicycle beside a brick wall.', $text);
    }

    public function testIgnoresNonMessageOutputItems(): void
    {
        $this->assertSame('', AltTextProvider::extractResponseText([
            'output' => [['type' => 'reasoning', 'content' => []]],
        ]));
        $this->assertSame('', AltTextProvider::extractResponseText(['status' => 'incomplete', 'output_text' => 'partial']));
        $this->assertSame('', AltTextProvider::extractResponseText(['error' => 'unavailable', 'output_text' => 'ignore']));
    }

    public function testCustomProviderWritesOnlyMissingNormalizedAltText(): void
    {
        add_filter('wpsc_generate_image_alt_text', static fn(): string => '  "' . str_repeat('A', 140) . '"  ');
        $provider = new AltTextProvider(new Settings(['image_ai_alt_provider' => true]));
        $provider->generate('/not-required-for-custom-provider.jpg', 0, [], 73);

        $alt = (string) get_post_meta(73, '_wp_attachment_image_alt', true);
        $this->assertSame(125, strlen($alt));
        \WPTestState::$postMeta[73]['_wp_attachment_image_alt'] = 'Existing text';
        $provider->generate('/ignored.jpg', 0, [], 73);
        $this->assertSame('Existing text', get_post_meta(73, '_wp_attachment_image_alt', true));
    }

    public function testNormalizesUtf8WithoutSplittingCharacters(): void
    {
        add_filter('wpsc_generate_image_alt_text', static fn(): string => str_repeat('ä', 130));
        (new AltTextProvider(new Settings(['image_ai_alt_provider' => true])))->generate('image.jpg', 0, [], 74);
        $this->assertSame(str_repeat('ä', 125), get_post_meta(74, '_wp_attachment_image_alt', true));
        $this->assertSame([], \WPTestState::$remoteRequests);
    }

    public function testEmptyDescriptionDoesNotRepeatProviderCallsForEveryThumbnail(): void
    {
        \WPTestState::$attachmentFiles[75] = '/uploads/decorative.jpg';
        $files = [];
        add_filter('wpsc_generate_image_alt_text', static function ($text, $file) use (&$files): string {
            $files[] = $file;
            return '';
        }, 10, 2);
        $provider = new AltTextProvider(new Settings(['image_ai_alt_provider' => true]));
        $provider->boot();
        foreach (['decorative.jpg', 'decorative-150x150.jpg', 'decorative-300x200.jpg'] as $name) {
            do_action('wpsc_image_optimized', '/uploads/' . $name, 0, [], 75);
        }
        $this->assertSame(['/uploads/decorative.jpg'], $files);
        $this->assertSame('', get_post_meta(75, '_wp_attachment_image_alt', true));
    }

    public function testDecorativeAndConcurrentEditorValuesArePreserved(): void
    {
        WPTestState::$postMeta[76]['_wp_attachment_image_alt'] = '';
        $calls = 0;
        add_filter('wpsc_generate_image_alt_text', static function ($value, $file, $id) use (&$calls): string {
            ++$calls;
            WPTestState::$postMeta[$id]['_wp_attachment_image_alt'] = 'Edited manually';
            return 'Automated description';
        }, 10, 3);
        $provider = new AltTextProvider(new Settings(['image_ai_alt_provider' => true]));
        $provider->generate('/decorative.jpg', 0, [], 76);
        $provider->generate('/bicycle.jpg', 0, [], 77);
        $this->assertSame(1, $calls);
        $this->assertSame('', get_post_meta(76, '_wp_attachment_image_alt', true));
        $this->assertSame('Edited manually', get_post_meta(77, '_wp_attachment_image_alt', true));
    }

    public function testMetadataHookGeneratesWithoutCompressionAndDoesNotStoreAResponse(): void
    {
        $file = wp_get_upload_dir()['basedir'] . '/upload.png';
        file_put_contents($file, $this->png());
        WPTestState::$attachmentFiles[78] = $file;
        WPTestState::$responses[self::RESPONSES] = [
            'response' => ['code' => 200],
            'body' => json_encode(['status' => 'completed', 'output_text' => 'A blue square.']),
        ];
        $provider = $this->provider();
        $provider->boot();
        $this->assertSame(['width' => 1], apply_filters('wp_generate_attachment_metadata', ['width' => 1], 78));
        do_action('wpsc_image_optimized', $file, 0, [], 78);
        $this->assertSame(1, count(WPTestState::$remoteRequests));
        $this->assertSame('A blue square.', get_post_meta(78, '_wp_attachment_image_alt', true));
        $args = WPTestState::$remoteRequests[0]['args'];
        $this->assertSame(0, $args['redirection']);
        $body = json_decode($args['body'], true);
        $this->assertFalse($body['store']);
        $this->assertSame('low', $body['input'][0]['content'][1]['detail']);
        $this->assertSame('data:image/png;base64,' . base64_encode($this->png()), $body['input'][0]['content'][1]['image_url']);
    }

    public function testOutsideFilesAndMismatchedTypesNeverLeaveTheSite(): void
    {
        $outside = $this->temporaryDirectory('other') . '/outside.png';
        $base = wp_get_upload_dir()['basedir'];
        $provider = $this->provider();
        foreach ([$outside, $base . '/wrong.jpg', $base . '/invalid.png'] as $index => $file) {
            file_put_contents($file, $index === 2 ? 'not-an-image' : $this->png());
            WPTestState::$attachmentFiles[80 + $index] = $file;
            $provider->generate($file, 0, [], 80 + $index);
        }
        $this->assertSame([], WPTestState::$remoteRequests);
    }

    public function testAnimatedGifWithNoControlExtensionIsSkippedAndErrorsAreBounded(): void
    {
        $base = wp_get_upload_dir()['basedir'];
        $header = "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xff\xff\xff";
        $frame = "\x2c\0\0\0\0\x01\0\x01\0\0\x02\x02\x44\x01\0";
        $provider = $this->provider();
        WPTestState::$responses[self::RESPONSES] = ['response' => ['code' => 500], 'body' => 'private failure details'];
        $errors = [];
        add_action('wpsc_alt_text_error', static function ($id, $message) use (&$errors): void {
            $errors[] = [$id, $message];
        }, 10, 2);
        foreach ([83 => $frame . $frame, 84 => $frame] as $id => $frames) {
            $file = $base . '/' . $id . '.gif';
            file_put_contents($file, $header . $frames . "\x3b");
            WPTestState::$attachmentFiles[$id] = $file;
            $provider->generate($file, 0, [], $id);
            $provider->onMetadata([], $id);
        }
        $this->assertSame(1, count(WPTestState::$remoteRequests));
        $this->assertSame([[84, 'OpenAI returned HTTP 500.']], $errors);
    }

    private function provider(): AltTextProvider
    {
        return new AltTextProvider(new Settings([
            'image_ai_alt_provider' => true, 'image_ai_alt_openai' => true, 'openai_api_key' => 'test-only',
        ]));
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=');
    }
}
