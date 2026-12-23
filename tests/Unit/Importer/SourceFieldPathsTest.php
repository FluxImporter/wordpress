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

    public function test_once_a_key_holds_a_dot_every_key_that_is_not_a_plain_name_is_quoted(): void
    {
        // template-format.md §7.1: a plain name matches ^[A-Za-z_][A-Za-z0-9_]*$ and isn't and, or, in, true, false
        // or null; every other key of a path that quotes one is written in backticks too (design §4.3).
        self::assertSame('`product-info`.`No. of units`', SourceFieldPaths::pathOf(['product-info', 'No. of units']));
        self::assertSame('`Sale price`.`a.b`', SourceFieldPaths::pathOf(['Sale price', 'a.b']));
        self::assertSame('`2024`.`a.b`', SourceFieldPaths::pathOf(['2024', 'a.b']));
        self::assertSame('`$meta`.`a.b`', SourceFieldPaths::pathOf(['$meta', 'a.b']));
        self::assertSame('`a.b`.`my-key`', SourceFieldPaths::pathOf(['a.b', 'my-key']));
        self::assertSame('`a.b`.plain', SourceFieldPaths::pathOf(['a.b', 'plain']));
        self::assertSame('meta.deep.`e.f`.g', SourceFieldPaths::pathOf(['meta', 'deep', 'e.f', 'g']));
        self::assertSame('_x.A1.`a.b`', SourceFieldPaths::pathOf(['_x', 'A1', 'a.b']));
        foreach (['and', 'or', 'in', 'true', 'false', 'null'] as $word) {
            self::assertSame("`{$word}`.`x.y`", SourceFieldPaths::pathOf([$word, 'x.y']), $word);
        }
        // JSONata's words are lower case: another case is a plain name.
        self::assertSame('And.`x.y`', SourceFieldPaths::pathOf(['And', 'x.y']));
        // No dot in any key: a `from` path, as before, whatever its keys hold.
        self::assertSame('product-info.name', SourceFieldPaths::pathOf(['product-info', 'name']));
        self::assertSame('and.2024.Sale price', SourceFieldPaths::pathOf(['and', '2024', 'Sale price']));
        self::assertFalse(SourceFieldPaths::isExpression('product-info.name'));
        // A key holding a backtick has no path, quoted or not.
        self::assertNull(SourceFieldPaths::pathOf(['v1.2`x']));
        self::assertNull(SourceFieldPaths::pathOf(['meta', 'c`d']));
        self::assertNull(SourceFieldPaths::pathOf(['it`s', 'inner']));
    }

    /**
     * Every quoted path `pathOf()` writes reads, through the plugin's JSONata, the value its keys name, and
     * `resolve()` reads the same value (EmDash review I1).
     */
    public function test_every_quoted_path_reads_the_same_value_through_jsonata(): void
    {
        $record = [
            'product-info' => ['No. of units' => 3, 'name' => 'Lamp'],
            'Sale price'   => ['a.b' => 8],
            '2024'         => ['a.b' => 5],
            '$meta'        => ['a.b' => 7],
            'a.b'          => ['my-key' => 1, 'plain' => 2],
            'true'         => ['x.y' => 6],
            'and'          => ['x.y' => 4],
            'null'         => ['x.y' => 'n'],
            'meta'         => ['a.b' => 9, 'deep' => ['e.f' => ['g' => true]]],
            'No. of units' => 2,
        ];
        $cases = [
            [['product-info', 'No. of units'], 3],
            [['Sale price', 'a.b'], 8],
            [['2024', 'a.b'], 5],
            [['$meta', 'a.b'], 7],
            [['a.b', 'my-key'], 1],
            [['a.b', 'plain'], 2],
            [['true', 'x.y'], 6],
            [['and', 'x.y'], 4],
            [['null', 'x.y'], 'n'],
            [['meta', 'a.b'], 9],
            [['meta', 'deep', 'e.f', 'g'], true],
            [['No. of units'], 2],
        ];
        $missing = new stdClass();
        foreach ($cases as [$keys, $value]) {
            $path = SourceFieldPaths::pathOf($keys);
            self::assertIsString($path);
            self::assertTrue(SourceFieldPaths::isExpression($path), $path);
            self::assertSame($value, SourceFieldPaths::resolve($record, $path, 'jsonl', $missing), $path);
            $compiled = (new ExpressionCompiler())->compile($path);
            self::assertInstanceOf(CompiledExpression::class, $compiled, $path);
            self::assertSame($value, $compiled->evaluate($record)->value, $path);
        }
    }

    public function test_a_malformed_quoted_path_reads_nothing(): void
    {
        $record = ['a' => ['b' => 1], 'a.b' => 1, 'No. of units' => 1];
        $missing = new stdClass();

        foreach (['`No. of units', '``', 'a.`b`c', '`a.b`.', 'a`b', '.`a.b`', 'a..`b`'] as $path) {
            self::assertSame($missing, SourceFieldPaths::resolve($record, $path, 'json', $missing), $path);
        }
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
