<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use PHPUnit\Framework\TestCase;

/**
 * EmDash's `filterRecord` and `applyTemplate` on WordPress (spec S3).
 */
final class TemplateEngineTest extends TestCase
{
    private TemplateEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new TemplateEngine(new PortableTextHtml(
            static fn (string $html): string => (string) preg_replace('/<(script|blink)\b.*?<\/\1>/s', '', $html),
        ));
    }

    public function test_maps_key_slug_fields_and_taxonomies(): void
    {
        $t = self::template([
            'source' => ['format' => 'json'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'slug' => ['from' => 'title'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'meta:price' => ['type' => 'number', 'from' => 'price', 'decimal' => ','],
                'meta:on_sale' => ['type' => 'boolean', 'from' => 'sale'],
                'meta:tags' => ['type' => 'multiSelect', 'from' => 'tags'],
                'meta:upper' => ['type' => 'text', 'expr' => '$uppercase(title)'],
            ],
            'taxonomies' => ['category' => ['from' => 'cats']],
        ]);

        $out = $this->engine->map($t, self::record([
            'id' => 7,
            'title' => 'Crème Brûlée',
            'price' => '12,50',
            'sale' => 'yes',
            'tags' => 'a, b',
            'cats' => 'Desserts/French, Sweet',
        ]), new MapContext(hierarchical: ['category' => true]));

        self::assertSame([], $out->errors);
        self::assertFalse($out->filtered);
        self::assertSame('7', $out->key);
        self::assertSame('creme-brulee', $out->slug);
        self::assertSame([
            'post_title' => 'Crème Brûlée',
            'meta:price' => 12.5,
            'meta:on_sale' => true,
            'meta:tags' => ['a', 'b'],
            'meta:upper' => 'CRÈME BRÛLÉE',
        ], $out->fields);
        self::assertSame(['category' => [['Desserts', 'French'], ['Sweet']]], $out->taxonomies);
    }

    public function test_maps_a_numeric_taxonomy_name(): void
    {
        $t = Template::fromValidated((array) JsonValue::decodeTemplate(
            '{"version": 1, "target": {"entity": "post", "postType": "post"}, "key": {"from": "id"}, '
            . '"fields": {"post_title": {"type": "text", "from": "t"}}, "taxonomies": {"2024": {"from": "y"}}}',
        ));

        $out = $this->engine->map($t, self::record(['id' => 1, 't' => 'x', 'y' => 'a/b']), new MapContext(hierarchical: ['2024' => true]));

        self::assertSame([], $out->errors);
        self::assertSame(['2024' => [['a', 'b']]], $out->taxonomies);
    }

    public function test_filter_keeps_skips_and_fails(): void
    {
        $t = static fn (string $filter): Template => self::template([
            'source' => ['format' => 'json', 'filter' => $filter],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'id']],
        ]);
        $record = self::record(['id' => '1', 'n' => 5]);

        self::assertFalse($this->engine->map($t('n > 1'), $record, new MapContext())->filtered);
        self::assertTrue($this->engine->map($t('n > 9'), $record, new MapContext())->filtered);
        self::assertTrue($this->engine->map($t('missing'), $record, new MapContext())->filtered);

        $notBoolean = $this->engine->map($t('n'), $record, new MapContext());
        self::assertSame('filter_not_boolean', $notBoolean->errors[0]['code']);
        self::assertSame('The filter must give true or false; it gave a number', $notBoolean->errors[0]['message']);

        $error = $this->engine->map($t('$number("x")'), $record, new MapContext());
        self::assertSame(['filter', 'filter_error'], [$error->errors[0]['field'], $error->errors[0]['code']]);
    }

    public function test_key_errors_name_the_key_column(): void
    {
        $t = self::template([
            'key' => ['from' => 'sku'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);

        $blank = $this->engine->map($t, self::record(['sku' => '  ', 'name' => 'x']), new MapContext());
        self::assertSame([['field' => 'sku', 'code' => 'missing_key', 'message' => 'The key column is empty']], $blank->errors);
        self::assertNull($blank->key);

        $long = $this->engine->map($t, self::record(['sku' => str_repeat('k', 257), 'name' => 'x']), new MapContext());
        self::assertSame('key_too_long', $long->errors[0]['code']);

        $padded = $this->engine->map($t, self::record(['sku' => ' A1 ', 'name' => 'x']), new MapContext());
        self::assertSame('A1', $padded->key);
    }

    public function test_key_of_reads_the_key_as_map_does_without_the_filter(): void
    {
        $from = self::template([
            'source' => ['format' => 'json', 'filter' => 'n > 9'],
            'key' => ['from' => 'sku'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'sku']],
        ]);
        self::assertSame('A1', $this->engine->keyOf($from, self::record(['sku' => ' A1 ', 'n' => 1])));
        self::assertSame('7', $this->engine->keyOf($from, self::record(['sku' => 7])));
        self::assertNull($this->engine->keyOf($from, self::record(['sku' => '  '])));
        self::assertNull($this->engine->keyOf($from, self::record(['name' => 'no key'])));
        self::assertNull($this->engine->keyOf($from, self::record(['sku' => ['A1']])));

        $expr = self::template([
            'source' => ['format' => 'json'],
            'key' => ['expr' => '"K-" & id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'id']],
        ]);
        self::assertSame('K-5', $this->engine->keyOf($expr, self::record(['id' => '5'])));
        $failing = self::template([
            'source' => ['format' => 'json'],
            'key' => ['expr' => '$number("x")'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'id']],
        ]);
        self::assertNull($this->engine->keyOf($failing, self::record(['id' => '5'])));
    }

    public function test_collects_every_error_in_template_order(): void
    {
        $t = self::template([
            'source' => ['format' => 'json'],
            'key' => ['from' => 'id'],
            'slug' => ['from' => 'title'],
            'fields' => [
                'meta:n' => ['type' => 'number', 'from' => 'n'],
                'meta:obj' => ['type' => 'text', 'from' => 'obj'],
                'meta:e' => ['type' => 'text', 'expr' => '$error("boom")'],
            ],
        ]);

        $out = $this->engine->map($t, self::record(['id' => '1', 'title' => '!!!', 'n' => 'abc', 'obj' => ['a' => 1]]), new MapContext());

        self::assertSame(
            [['slug', 'empty_slug'], ['meta:n', 'invalid_number'], ['meta:obj', 'not_scalar'], ['meta:e', 'expr_error']],
            array_map(static fn (array $e): array => [$e['field'], $e['code']], $out->errors),
        );
        self::assertTrue($out->failed());
    }

    public function test_dates_write_utc_iso_or_text_with_output(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'post_date' => ['type' => 'date', 'from' => 'when', 'format' => 'dd/MM/yyyy HH:mm', 'tz' => 'site'],
                'meta:day' => ['type' => 'date', 'from' => 'when', 'format' => 'dd/MM/yyyy HH:mm', 'output' => 'yyyy-MM-dd'],
            ],
        ]);

        $out = $this->engine->map($t, self::record(['id' => '1', 'when' => '31/12/2026 23:30']), new MapContext('Europe/Bucharest'));

        self::assertSame([], $out->errors);
        self::assertSame('2026-12-31T21:30:00.000Z', $out->fields['post_date']);
        self::assertSame('2026-12-31', $out->fields['meta:day']);
    }

    public function test_publish_at_is_utc_iso_and_empty_is_null(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'id']],
            'publishAt' => ['from' => 'at', 'tz' => 'UTC+2'],
        ]);

        $out = $this->engine->map($t, self::record(['id' => '1', 'at' => '2027-01-02T10:00']), new MapContext());
        self::assertTrue($out->hasPublishAt);
        self::assertSame('2027-01-02T08:00:00.000Z', $out->publishAt);

        $empty = $this->engine->map($t, self::record(['id' => '1', 'at' => '']), new MapContext());
        self::assertTrue($empty->hasPublishAt);
        self::assertNull($empty->publishAt);

        $bad = $this->engine->map($t, self::record(['id' => '1', 'at' => 'soon']), new MapContext());
        self::assertSame(['publishAt', 'invalid_date'], [$bad->errors[0]['field'], $bad->errors[0]['code']]);
    }

    public function test_portable_text_is_sanitised_html(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'post_content' => ['type' => 'portableText', 'from' => 'body', 'format' => 'html'],
                'post_excerpt' => ['type' => 'portableText', 'from' => 'summary', 'format' => 'markdown'],
                'meta:notes' => ['type' => 'portableText', 'from' => 'notes', 'format' => 'text'],
            ],
        ]);

        $out = $this->engine->map($t, self::record([
            'id' => '1',
            'body' => '<p>Hi</p><blink></blink>',
            'summary' => '**Bold** move',
            'notes' => "a < b\nnext\n\nsecond",
        ]), new MapContext());

        self::assertSame([], $out->errors);
        self::assertSame('<p>Hi</p>', $out->fields['post_content']);
        self::assertSame("<p><strong>Bold</strong> move</p>\n", $out->fields['post_excerpt']);
        self::assertSame("<p>a &lt; b<br>next</p>\n<p>second</p>", $out->fields['meta:notes']);
        self::assertSame('removed_markup', $out->warnings[0]['code']);
        self::assertSame('post_content', $out->warnings[0]['field']);
    }

    public function test_portable_text_record_limit_fails_the_field_that_goes_over(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'meta:a' => ['type' => 'portableText', 'from' => 'a', 'format' => 'html'],
                'meta:n' => ['type' => 'number', 'from' => 'n'],
                'meta:b' => ['type' => 'portableText', 'from' => 'b', 'format' => 'html'],
            ],
        ]);
        $half = str_repeat('x', 300 * 1024);

        $out = $this->engine->map($t, self::record(['id' => '1', 'a' => $half, 'n' => 'bad', 'b' => $half]), new MapContext());

        self::assertSame(
            [['meta:n', 'invalid_number'], ['meta:b', 'portable_text_too_large']],
            array_map(static fn (array $e): array => [$e['field'], $e['code']], $out->errors),
        );
        self::assertSame(PortableTextHtml::RECORD_SOURCE_TOO_LARGE_MESSAGE, $out->errors[1]['message']);
    }

    public function test_reads_xml_and_csv_paths(): void
    {
        $xml = self::template([
            'source' => ['format' => 'xml', 'records' => 'feed/item'],
            'key' => ['from' => '@id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ]);
        $out = $this->engine->map($xml, JsonValue::decode('{"@id": "a1", "title": {"@lang": "en", "#text": "Hello"}}'), new MapContext());
        self::assertSame('a1', $out->key);
        self::assertSame(['post_title' => 'Hello'], $out->fields);

        $csv = self::template([
            'key' => ['from' => 'a.b'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'a.b']],
        ]);
        $out = $this->engine->map($csv, self::record(['a.b' => 'dotted']), new MapContext());
        self::assertSame('dotted', $out->key);
    }

    public function test_mappings_of_later_slices_are_not_read(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'id'],
                'post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'x']],
            ],
        ]);

        $out = $this->engine->map($t, self::record(['id' => '1']), new MapContext());

        self::assertSame(['post_title' => '1'], $out->fields);
    }

    public function test_references_become_items_one_for_post_parent(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'id'],
            'fields' => [
                'post_parent' => ['type' => 'reference', 'from' => 'parent', 'match' => 'key'],
                'meta:related' => ['type' => 'reference', 'from' => 'related', 'separator' => '|'],
                'meta:none' => ['type' => 'reference', 'from' => 'missing'],
            ],
        ]);

        $out = $this->engine->map($t, self::record(['id' => '1', 'parent' => ' P1 ', 'related' => '3| 4 |3||5']), new MapContext());
        $two = $this->engine->map($t, self::record(['id' => '2', 'parent' => 'P1,P2', 'related' => [1, 2]]), new MapContext());

        self::assertSame([], $out->errors);
        self::assertSame(['post_parent' => ['P1'], 'meta:related' => ['3', '4', '5'], 'meta:none' => null], $out->fields);
        self::assertSame(
            [['field' => 'post_parent', 'code' => 'too_many_items', 'message' => '2 items; at most 1 is allowed']],
            $two->errors,
        );
        self::assertSame(['1', '2'], $two->fields['meta:related']);
    }

    public function test_image_and_file_mappings_become_normalized_urls_with_alt(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'post_thumbnail' => ['type' => 'image', 'from' => 'photo', 'alt' => ['from' => 'alt']],
                'meta:manual' => ['type' => 'file', 'from' => 'manual'],
                'meta:empty' => ['type' => 'image', 'from' => 'none'],
            ],
        ]);

        $out = $this->engine->map($t, self::record([
            'id' => '1',
            'photo' => '  HTTPS://Shop.Example/p%7e/a.png#top ',
            'alt' => '  A lamp ',
            'manual' => 'https://shop.example/m.pdf',
        ]), new MapContext());

        self::assertSame([], $out->errors);
        self::assertSame([
            'post_thumbnail' => ['url' => 'https://shop.example/p~/a.png', 'alt' => 'A lamp'],
            'meta:manual' => ['url' => 'https://shop.example/m.pdf', 'alt' => null],
            'meta:empty' => null,
        ], $out->fields);
    }

    public function test_media_values_that_cannot_be_used_fail_the_record(): void
    {
        $t = self::template([
            'key' => ['from' => 'id'],
            'fields' => [
                'meta:a' => ['type' => 'image', 'from' => 'number'],
                'meta:b' => ['type' => 'image', 'from' => 'ftp'],
                'meta:c' => ['type' => 'image', 'from' => 'ok', 'alt' => ['from' => 'long']],
                'meta:d' => ['type' => 'image', 'from' => 'ok', 'alt' => ['from' => 'list']],
            ],
        ]);

        $out = $this->engine->map($t, self::record([
            'id' => '1',
            'number' => 5,
            'ftp' => 'ftp://x.test/a.png',
            'ok' => 'https://x.test/a.png',
            'long' => str_repeat('a', 1001),
            'list' => ['a'],
        ]), new MapContext());

        self::assertSame(
            [
                ['meta:a', 'not_scalar', 'Expected a URL as text, found a number'],
                ['meta:b', 'invalid_media_url', 'The URL scheme "ftp:" is not allowed; use http or https'],
                ['meta:c', 'alt_too_long', 'The alt text has 1001 characters; at most 1000 are allowed'],
                ['meta:d', 'not_scalar', 'Expected alt text, found an array'],
            ],
            array_map(static fn (array $e): array => [$e['field'], $e['code'], $e['message']], $out->errors),
        );
    }

    /**
     * @param array<string, mixed> $t
     */
    private static function template(array $t): Template
    {
        return Template::fromValidated(['version' => 1] + $t);
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function record(array $record): mixed
    {
        return JsonValue::decode(JsonValue::encode($record));
    }
}
