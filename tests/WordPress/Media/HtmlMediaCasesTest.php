<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Media\HtmlImages;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The `html` cases of `tests/Fixtures/shared/media-cases.json` (template-format.md §12.2), which `Unit\Media\
 * MediaCasesTest` leaves here: a `portableText` mapping's HTML, converted and sanitized as an import does it, gives the
 * case's distinct images in document order, and what is stored keeps no `data-flux-*` attribute.
 */
final class HtmlMediaCasesTest extends TestCase
{
    public function test_every_html_case(): void
    {
        $json = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/shared/media-cases.json');
        self::assertIsString($json);
        $cases = array_values(array_filter(
            (array) JsonValue::decode($json),
            static fn (array $case): bool => array_key_exists('html', $case),
        ));
        self::assertCount(1, $cases);

        $template = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'fields' => ['f' => ['type' => 'portableText', 'from' => 'v', 'format' => 'html']],
        ]);
        foreach ($cases as $case) {
            $record = JsonValue::decode(JsonValue::encode(['k' => '1', 'v' => $case['html']]));
            $out = (new TemplateEngine())->map($template, $record, new MapContext());
            self::assertSame([], $out->errors);
            $html = (string) $out->fields['f'];

            $images = [];
            foreach (HtmlImages::images($html) as $image) {
                // An image without an attachment id is known by its URL.
                $image['key'] ??= MediaUrl::key($image['url']);
                $images[] = array_filter(
                    $image,
                    static fn (mixed $v, string $k): bool => null !== $v || 'alt' === $k,
                    ARRAY_FILTER_USE_BOTH,
                );
            }
            $expected = $case['output']['images'];
            array_walk($images, static fn (array &$image) => ksort($image));
            array_walk($expected, static fn (array &$image) => ksort($image));

            self::assertSame($expected, $images);
            self::assertStringNotContainsString('data-flux-', HtmlImages::rewrite($html, [], []));
        }
    }
}
