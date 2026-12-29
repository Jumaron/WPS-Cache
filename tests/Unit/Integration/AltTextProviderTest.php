<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\Media\AltTextProvider;
use WPSCache\Tests\Framework\TestCase;

final class AltTextProviderTest extends TestCase
{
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
}
