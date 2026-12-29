<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Media\HtmlImages;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Images in a `portableText` field's HTML (parity slice 9, spec I14): listed once each, then pointed at their
 * attachments or left out, read with WordPress's HTML API (fix round 1, M1).
 */
final class HtmlImagesRewriteTest extends TestCase
{
    private const HTML = '<p><img src="https://x.test/a.png" alt="First" /> and <img class="big" src="https://x.test/a.png">'
        . ' and <img src="https://x.test/b.png" alt=""> and <img src="https://x.test/c.png"></p>';

    public function test_images_lists_each_image_once_with_its_first_alt(): void
    {
        self::assertSame([
            'https://x.test/a.png' => 'First',
            'https://x.test/b.png' => null,
            'https://x.test/c.png' => null,
        ], array_map(static fn (array $image): ?string => $image['alt'], HtmlImages::images(self::HTML)));
    }

    public function test_an_image_with_an_attachment_id_is_keyed_by_it_with_its_refresh_data(): void
    {
        $html = '<p><img src="https://prod-files.test/a.png?sig=1" alt="Desk" data-flux-attachment-id="notion:b:7f1c"'
            . ' data-flux-attachment-ref="block:7f1c" data-flux-attachment-expires="2026-12-01T13:00:00.000Z">'
            . '<img src="https://prod-files.test/a.png?sig=2" data-flux-attachment-id="notion:b:7f1c">'
            . '<img src="https://x.test/b.png" data-flux-attachment-ref="block:orphan"></p>';
        $key = 'a' . hash('sha256', 'notion:b:7f1c');

        self::assertSame([
            $key => [
                'url' => 'https://prod-files.test/a.png?sig=1',
                'alt' => 'Desk',
                'key' => $key,
                'refresh' => 'block:7f1c',
                'expiresAt' => '2026-12-01T13:00:00.000Z',
                'auth' => null,
            ],
            'https://x.test/b.png' => [
                'url' => 'https://x.test/b.png',
                'alt' => null,
                'key' => null,
                'refresh' => null,
                'expiresAt' => null,
                'auth' => null,
            ],
        ], HtmlImages::images($html), 'one image per attachment id, whatever its signed URL; a ref without an id counts for nothing');
    }

    public function test_an_image_with_an_attachment_id_and_auth_source_needs_the_sources_credentials(): void
    {
        $html = '<p><img src="https://pim.test/a.jpg" data-flux-attachment-id="pim:1" data-flux-attachment-auth="source">'
            . '<img src="https://pim.test/b.jpg" data-flux-attachment-id="pim:2" data-flux-attachment-auth="Source">'
            . '<img src="https://pim.test/c.jpg" data-flux-attachment-auth="source"></p>';

        self::assertSame(
            ['source', null, null],
            array_values(array_map(static fn (array $image): ?string => $image['auth'], HtmlImages::images($html))),
            'only "source", and only with an attachment id',
        );
        self::assertStringNotContainsString('data-flux-', HtmlImages::rewrite($html, [], []));
    }

    public function test_attachment_attributes_outside_their_limits_count_for_nothing(): void
    {
        $html = '<img src="https://x.test/a.png" data-flux-attachment-id="' . str_repeat('x', 201) . '" data-flux-attachment-ref="r">'
            . '<img src="https://x.test/b.png" data-flux-attachment-id="b" data-flux-attachment-ref="' . str_repeat('r', 501) . '"'
            . ' data-flux-attachment-expires="tomorrow">'
            . '<img src="https://x.test/c.png" data-flux-attachment-id="">';

        $images = HtmlImages::images($html);

        self::assertSame(['https://x.test/a.png', 'a' . hash('sha256', 'b'), 'https://x.test/c.png'], array_keys($images));
        self::assertSame([null, null], [$images['https://x.test/a.png']['key'], $images['https://x.test/a.png']['refresh']]);
        self::assertSame([null, null], [$images['a' . hash('sha256', 'b')]['refresh'], $images['a' . hash('sha256', 'b')]['expiresAt']]);
    }

    public function test_rewrite_keys_by_attachment_and_strips_every_attachment_attribute(): void
    {
        $key = 'a' . hash('sha256', 'notion:b:7f1c');
        $html = '<p><img src="https://prod-files.test/a.png?sig=1" data-flux-attachment-id="notion:b:7f1c"'
            . ' data-flux-attachment-ref="block:7f1c" data-flux-attachment-expires="2026-12-01T13:00:00.000Z" alt="Desk">'
            . '<img src="https://x.test/kept.png" DATA-FLUX-ATTACHMENT-REF="block:orphan" data-other="1"></p>';

        $out = HtmlImages::rewrite($html, [$key => ['id' => 9, 'src' => 'https://site.test/up/a.png']], []);

        self::assertSame(
            '<p><img class="wp-image-9" src="https://site.test/up/a.png" alt="Desk">'
            . '<img src="https://x.test/kept.png" data-other="1"></p>',
            self::tidy($out),
        );
        self::assertSame(
            '<p><img src="https://x.test/a.png"></p>',
            self::tidy(HtmlImages::rewrite('<p><img src="https://x.test/a.png" data-flux-attachment-id="z"></p>', [], [])),
            'stripped when the image is not stored as well',
        );
        self::assertStringNotContainsString(
            'data-flux',
            HtmlImages::rewrite($html, [], [$key => true]),
            'and when it is dropped',
        );
    }

    public function test_rewrite_points_stored_images_at_their_attachment_and_drops_failed_ones(): void
    {
        $out = HtmlImages::rewrite(
            self::HTML,
            ['https://x.test/a.png' => ['id' => 7, 'src' => 'https://site.test/up/a.png?v=1&w=2']],
            ['https://x.test/b.png' => true],
        );

        self::assertSame(
            // The HTML API writes a new attribute after the tag's name; WordPress 6.5 escapes `&` as `&amp;`, later ones `&#038;`.
            '<p><img class="wp-image-7" src="https://site.test/up/a.png?v=1&amp;w=2" alt="First" /> and '
            . '<img class="big wp-image-7" src="https://site.test/up/a.png?v=1&amp;w=2"> and  and '
            . '<img src="https://x.test/c.png"></p>',
            str_replace('&#038;', '&amp;', $out),
        );
    }

    /**
     * The HTML without the spaces the HTML API leaves where it removed an attribute.
     */
    private static function tidy(string $html): string
    {
        return (string) preg_replace(['/ {2,}/', '/ +>/'], [' ', '>'], $html);
    }
}
