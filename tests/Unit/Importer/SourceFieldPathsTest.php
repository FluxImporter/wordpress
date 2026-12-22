<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\SourceFieldPaths;
use PHPUnit\Framework\TestCase;
use stdClass;

final class SourceFieldPathsTest extends TestCase
{
    private SourceFieldPaths $paths;

    protected function setUp(): void
    {
        $this->paths = new SourceFieldPaths();
    }

    public function test_a_key_holding_a_dot_is_written_in_backticks_and_one_holding_a_backtick_has_no_path(): void
    {
        self::assertSame('sku', SourceFieldPaths::pathOf(['sku']));
        self::assertSame('meta.brand', SourceFieldPaths::pathOf(['meta', 'brand']));
        self::assertSame('`No. of units`', SourceFieldPaths::pathOf(['No. of units']));
        // Only the key that needs it is quoted.
        self::assertSame('meta.`a.b`', SourceFieldPaths::pathOf(['meta', 'a.b']));
        self::assertSame('`price.eur`.net', SourceFieldPaths::pathOf(['price.eur', 'net']));
        self::assertNull(SourceFieldPaths::pathOf(['it`s']));
        self::assertNull(SourceFieldPaths::pathOf(['meta', 'a.`b`']));

        self::assertTrue(SourceFieldPaths::isExpression('`No. of units`'));
        self::assertTrue(SourceFieldPaths::isExpression('meta.`a.b`'));
        self::assertFalse(SourceFieldPaths::isExpression('meta.brand'));
    }

    public function test_a_quoted_path_reads_the_value_the_expression_engine_reads(): void
    {
        $record = ['No. of units' => 3, 'meta' => ['a.b' => 'x', 'tags' => ['t']], 'price.eur' => ['net' => 9.5]];
        $missing = new stdClass();

        foreach (['`No. of units`' => 3, 'meta.`a.b`' => 'x', '`price.eur`.net' => 9.5] as $path => $value) {
            self::assertSame($value, SourceFieldPaths::resolve($record, $path, 'jsonl', $missing), $path);
            $compiled = (new ExpressionCompiler())->compile($path);
            self::assertInstanceOf(CompiledExpression::class, $compiled, $path);
            self::assertSame($value, $compiled->evaluate($record)->value, $path);
        }
        self::assertSame($missing, SourceFieldPaths::resolve($record, '`No. of boxes`', 'json', $missing));
        self::assertSame($missing, SourceFieldPaths::resolve($record, 'meta.`a.c`', 'json', $missing));
        // A path without backticks reads as every path does, so a dotted key is not found by its dotted name.
        self::assertSame(['t'], SourceFieldPaths::resolve($record, 'meta.tags', 'json', $missing));
        self::assertSame($missing, SourceFieldPaths::resolve($record, 'No. of units', 'json', $missing));
    }

    public function test_top_level_scalars_become_paths(): void
    {
        $out = $this->paths->collect([['sku' => 'A1', 'price' => 9.5]]);

        self::assertSame(['price', 'sku'], $out);
    }

    public function test_nested_objects_flatten_to_dot_paths(): void
    {
        $out = $this->paths->collect([['meta' => ['brand' => 'Acme', 'size' => 'L']]]);

        self::assertSame(['meta.brand', 'meta.size'], $out);
    }

    public function test_a_list_is_a_leaf_not_a_bracket_path(): void
    {
        $out = $this->paths->collect([['tags' => ['a', 'b'], 'items' => [['name' => 'x']]]]);

        self::assertSame(['items', 'tags'], $out);
        self::assertNotContains('items[].name', $out);
    }

    public function test_paths_are_unique_and_sorted_across_records(): void
    {
        $out = $this->paths->collect([
            ['sku' => 'A1'],
            ['sku' => 'A2', 'name' => 'Lamp'],
        ]);

        self::assertSame(['name', 'sku'], $out);
    }

    public function test_every_emitted_path_resolves_through_value_at(): void
    {
        $record   = ['sku' => 'A1', 'meta' => ['brand' => 'Acme'], 'tags' => ['x']];
        $previewer = new MappingPreviewer(new MappingTransforms());

        foreach ($this->paths->collect([$record]) as $path) {
            self::assertNotNull($previewer->valueAt($record, $path), "valueAt could not resolve {$path}");
        }
    }

    public function test_empty_input_yields_no_paths(): void
    {
        self::assertSame([], $this->paths->collect([]));
    }

    public function test_a_null_value_still_produces_its_path(): void
    {
        self::assertSame(['note'], $this->paths->collect([['note' => null]]));
    }

    public function test_a_flat_dotted_key_is_not_emitted_while_plain_siblings_are(): void
    {
        $out = $this->paths->collect([['sku' => 'A1', 'seo.title' => 'SEO', 'name' => 'Product']]);

        self::assertSame(['name', 'sku'], $out);
        self::assertNotContains('seo.title', $out);
    }

    public function test_a_nested_structure_under_a_dotted_key_is_not_emitted(): void
    {
        $out = $this->paths->collect([['x' => ['a.b' => ['c' => 1]]]]);

        self::assertSame([], $out);
    }

    public function test_dotted_key_collision_resolves_to_nested_path(): void
    {
        $out = $this->paths->collect([['a.b' => 'flat', 'a' => ['b' => 'nested']]]);

        self::assertSame(['a.b'], $out);
        $previewer = new MappingPreviewer(new MappingTransforms());
        self::assertSame('nested', $previewer->valueAt(['a.b' => 'flat', 'a' => ['b' => 'nested']], 'a.b'));
    }

    public function test_every_emitted_path_resolves_with_dotted_keys_present(): void
    {
        $record   = [
            'sku'       => 'A1',
            'seo.title' => 'Ignored dotted key',
            'meta'      => ['brand' => 'Acme'],
            'tags'      => ['x'],
        ];
        $previewer = new MappingPreviewer(new MappingTransforms());

        foreach ($this->paths->collect([$record]) as $path) {
            self::assertNotNull(
                $previewer->valueAt($record, $path),
                "valueAt could not resolve {$path}"
            );
        }
    }

    public function test_a_record_that_is_itself_a_list_yields_no_paths(): void
    {
        self::assertSame([], $this->paths->collect([['a', 'b', 'c']]));
    }

    public function test_scalar_paths_drop_the_list_paths_collect_keeps(): void
    {
        $records = [['id' => 1, 'tags' => ['a', 'b'], 'meta' => ['x' => 1]]];

        self::assertSame(['id', 'meta.x', 'tags'], $this->paths->collect($records));
        self::assertSame(['id', 'meta.x'], $this->paths->scalarPaths($records));
    }

    public function test_a_path_that_is_a_list_in_any_record_is_not_scalar_valued(): void
    {
        $records = [['ref' => 'A1'], ['ref' => ['A1', 'A2']]];

        self::assertSame(['ref'], $this->paths->collect($records));
        self::assertSame([], $this->paths->scalarPaths($records), 'one list reading is enough to disqualify it');
    }

    public function test_a_path_that_is_an_object_in_another_record_is_not_scalar_valued(): void
    {
        $records = [['ref' => ['id' => 'A1']], ['ref' => 'A1']];

        self::assertSame(['ref', 'ref.id'], $this->paths->collect($records));
        self::assertSame(['ref.id'], $this->paths->scalarPaths($records), 'valueAt reads an array for record 1');
    }

    public function test_a_null_value_is_still_a_scalar_valued_path(): void
    {
        // A null is a property of this sample, not of the shape: the same field is
        // very likely populated in the rest of the feed, and composeIdentity() refuses
        // it per record rather than for every record the way a list path does.
        self::assertSame(['note'], $this->paths->scalarPaths([['note' => null]]));
    }

    public function test_no_scalar_path_resolves_to_something_compose_identity_would_refuse(): void
    {
        $record    = ['sku' => 'A1', 'meta' => ['brand' => 'Acme'], 'tags' => ['x'], 'items' => [['n' => 1]]];
        $previewer = new MappingPreviewer(new MappingTransforms());

        $scalar = $this->paths->scalarPaths([$record]);

        self::assertNotSame([], $scalar);
        foreach ($scalar as $path) {
            self::assertIsNotArray(
                $previewer->valueAt($record, $path),
                "{$path} resolves to an array, so every record would fail identity_unresolved",
            );
        }
    }

    public function test_scalar_paths_of_an_empty_sample_are_empty(): void
    {
        self::assertSame([], $this->paths->scalarPaths([]));
    }
}
