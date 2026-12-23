<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Problem;
use FluxImporter\Template\Template;
use PHPUnit\Framework\TestCase;

/**
 * The template value classes: `Template` keeps every key (spec S2), `Problem` prints as EmDash does, and
 * `MappedRecord` and `MapContext` carry a record's result and a job's context.
 */
final class TemplateTest extends TestCase
{
    public function test_keeps_every_key_and_reads_defaults(): void
    {
        $raw = [
            'version' => 1,
            'collection' => 'posts',
            'locale' => 'en',
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'bylines' => ['from' => 'author'],
        ];
        $t = Template::fromValidated($raw);

        self::assertSame($raw, $t->toArray());
        self::assertSame('csv', $t->format());
        self::assertSame([], $t->source());
        self::assertNull($t->records());
        self::assertNull($t->filter());
        self::assertNull($t->slug());
        self::assertNull($t->publishAt());
        self::assertNull($t->target());
        self::assertNull($t->entity());
        self::assertNull($t->owner());
        self::assertTrue($t->has('bylines'));
        self::assertFalse($t->has('translationOf'));
    }

    public function test_reads_decoded_json_objects(): void
    {
        $decoded = JsonValue::decode(JsonValue::encode([
            'version' => 1,
            'source' => ['format' => 'xml', 'records' => 'feed/item', 'filter' => 'true'],
            'target' => ['entity' => 'term', 'taxonomy' => 'category'],
            'key' => ['from' => 'id'],
            'fields' => ['name' => ['type' => 'text', 'from' => 'n']],
            'taxonomies' => ['post_tag' => ['from' => 'tags']],
            'rules' => ['owner' => 'feed-1'],
        ]));
        $t = Template::fromValidated((array) $decoded);

        self::assertSame('xml', $t->format());
        self::assertSame('feed/item', $t->records());
        self::assertSame('true', $t->filter());
        self::assertSame('term', $t->entity());
        self::assertSame(['from' => 'id'], $t->key());
        self::assertSame(['name' => ['type' => 'text', 'from' => 'n']], $t->fields());
        self::assertSame(['post_tag' => ['from' => 'tags']], $t->taxonomies());
        self::assertSame('feed-1', $t->owner());
    }

    public function test_problem_prints_as_emdash(): void
    {
        self::assertSame('template: Unrecognized key: "x"', (string) new Problem('', 'Unrecognized key: "x"'));
        self::assertSame('fields.a: Too small', (string) new Problem('fields.a', 'Too small'));
        self::assertSame(
            'source.records is not allowed for csv',
            (string) new Problem('source.records', 'source.records is not allowed for csv'),
        );
        self::assertSame('unsupported_date_format', (new Problem('p', 'm', 'unsupported_date_format'))->code);
    }

    public function test_mapped_record_collects_errors_and_warnings(): void
    {
        $record = new MappedRecord();
        self::assertFalse($record->failed());

        $record->addWarning('post_content', 'removed_markup', 'Removed <script>');
        self::assertFalse($record->failed());
        $record->addError('price', 'invalid_number', 'Not a number');

        self::assertTrue($record->failed());
        self::assertSame([['field' => 'price', 'code' => 'invalid_number', 'message' => 'Not a number']], $record->errors);
        self::assertSame('removed_markup', $record->warnings[0]['code']);
    }

    public function test_map_context_defaults(): void
    {
        $ctx = new MapContext();

        self::assertSame(['UTC', 0, true, []], [$ctx->timezone, $ctx->nowMs, $ctx->publish, $ctx->hierarchical]);
    }

    public function test_a_child_template_drops_the_filter_and_links_its_parent(): void
    {
        $t = Template::fromValidated([
            'version' => 1,
            'source' => ['format' => 'json', 'records' => 'courses', 'filter' => "status = 'open'"],
            'target' => ['entity' => 'post', 'postType' => 'course'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'rules' => ['owner' => 'courses', 'mode' => 'upsert', 'protectEdited' => true, 'missing' => ['action' => 'trash']],
            'children' => [
                'sessions' => [
                    'from' => 'sessions',
                    'target' => ['entity' => 'post', 'postType' => 'session'],
                    'key' => ['expr' => "\$parent.id & '-' & id"],
                    'fields' => ['meta:seats' => ['type' => 'number', 'from' => 'seats']],
                    'parent' => 'meta:_course_id',
                    'missing' => 'trash',
                ],
            ],
        ]);
        $child = $t->child('sessions');

        self::assertSame(['sessions'], array_keys($t->children()));
        self::assertNull($t->childMap());
        self::assertSame('sessions', $child->childMap());
        self::assertSame(['format' => 'json', 'records' => 'courses'], $child->source(), 'the filter selects parents only');
        self::assertNull($child->filter());
        self::assertSame(['mode' => 'upsert', 'protectEdited' => true], $child->rules());
        self::assertNull($child->owner());
        self::assertSame(['entity' => 'post', 'postType' => 'session'], $child->target());
        self::assertSame('meta:_course_id', $child->parentField());
        self::assertSame(['meta:seats', 'meta:_course_id'], array_keys($child->fields()));
        self::assertSame([], $child->children());
        self::assertSame($child, $t->child('sessions'), 'built once');
    }
}
