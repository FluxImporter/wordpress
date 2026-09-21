<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;

final class MappingPreviewerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    private function previewer(): MappingPreviewer
    {
        return new MappingPreviewer(new MappingTransforms());
    }

    public function test_walks_core_meta_and_tax_for_post_entity(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 'Hello', 'sku' => 'A-1', 'category' => 'News'],
            [
                'title_source' => 'title',
                'title'    => 'post_title',
                'sku'      => 'meta_sku',
                'category' => 'tax_category',
            ],
            'post',
        );

        self::assertSame(['post_title' => 'Hello'], $result['core']);
        self::assertSame(['sku' => 'A-1'], $result['meta']);
        self::assertSame(['category' => ['News']], $result['tax']);
        self::assertSame('Hello', $result['title']);
        self::assertSame('', $result['content']);
        self::assertSame([], $result['warnings']);
    }

    public function test_walks_user_entity_with_only_core_and_meta(): void
    {
        $result = $this->previewer()->preview(
            ['login' => 'jdoe', 'email' => 'j@example.com', 'bio' => 'hi'],
            [
                'title_source' => 'login',
                'login' => 'user_login',
                'email' => 'user_email',
                'bio'   => 'meta_bio',
            ],
            'user',
        );

        self::assertSame(['user_login' => 'jdoe', 'user_email' => 'j@example.com'], $result['core']);
        self::assertSame(['bio' => 'hi'], $result['meta']);
        self::assertSame([], $result['tax']);
        self::assertSame('jdoe', $result['title']);
    }

    public function test_walks_term_entity_and_skips_tax(): void
    {
        $result = $this->previewer()->preview(
            ['name' => 'Sci-Fi'],
            [
                'title_source' => 'name',
                'name' => 'term_name',
            ],
            'term',
        );

        self::assertSame(['term_name' => 'Sci-Fi'], $result['core']);
        self::assertSame([], $result['tax']);
    }

    public function test_applies_named_transform_to_value(): void
    {
        $result = $this->previewer()->preview(
            ['sku' => '  A-1  '],
            [
                'title_source' => 'sku',
                'sku' => ['field' => 'meta_sku', 'transform' => 'trim'],
            ],
            'post',
        );

        self::assertSame(['sku' => 'A-1'], $result['meta']);
    }

    public function test_emits_warning_for_unknown_transform(): void
    {
        $result = $this->previewer()->preview(
            ['sku' => 'x'],
            [
                'title_source' => 'sku',
                'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist'],
            ],
            'post',
        );

        self::assertContains('unknown_transform:does_not_exist', $result['warnings']);
    }

    public function test_emits_warning_for_unknown_destination(): void
    {
        $result = $this->previewer()->preview(
            ['x' => 'y'],
            [
                'title_source' => 'x',
                'x' => 'wat_x',
            ],
            'post',
        );

        self::assertContains('unknown_destination:wat_x', $result['warnings']);
    }

    public function test_skips_reserved_keys(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 't'],
            [
                'title_source'     => 'title',
                'content_template' => '',
                'unique_fields'    => ['title'],
                'filters'          => [],
                'filter_logic'     => 'AND',
                'title' => 'post_title',
            ],
            'post',
        );

        self::assertSame(['post_title' => 't'], $result['core']);
        self::assertSame([], $result['meta']);
        self::assertSame([], $result['warnings']);
    }

    public function test_title_from_explicit_post_title_rule_beats_title_source(): void
    {
        $result = $this->previewer()->preview(
            ['name' => 'from-name', 'headline' => 'from-headline'],
            [
                'title_source' => 'name',
                'headline' => 'post_title',
            ],
            'post',
        );

        self::assertSame('from-headline', $result['title']);
    }

    public function test_content_template_renders_double_brace_tokens(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 'x', 'author' => ['name' => 'Ada']],
            [
                'title_source'     => 'title',
                'content_template' => 'By {{author.name}}',
            ],
            'post',
        );

        self::assertSame('By Ada', $result['content']);
    }

    public function test_content_falls_back_to_post_content_rule_when_no_template(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 't', 'body' => 'hello'],
            [
                'title_source' => 'title',
                'body' => 'post_content',
            ],
            'post',
        );

        self::assertSame('hello', $result['content']);
    }

    public function test_missing_title_returns_null(): void
    {
        $result = $this->previewer()->preview(
            ['other' => 'x'],
            ['other' => 'meta_other'],
            'post',
        );

        self::assertNull($result['title']);
    }

    public function test_value_at_resolves_a_top_level_key(): void
    {
        self::assertSame('SKU-1', $this->previewer()->valueAt(['sku' => 'SKU-1'], 'sku'));
    }

    public function test_value_at_resolves_a_dotted_path(): void
    {
        $record = ['ids' => ['sku' => 'SKU-2']];
        self::assertSame('SKU-2', $this->previewer()->valueAt($record, 'ids.sku'));
    }

    public function test_value_at_returns_null_when_missing(): void
    {
        self::assertNull($this->previewer()->valueAt(['sku' => 'SKU-1'], 'missing'));
        self::assertNull($this->previewer()->valueAt(['sku' => 'SKU-1'], ''));
    }

    public function test_walk_rules_with_no_listeners_matches_todays_shape_plus_empty_custom(): void
    {
        $result = $this->previewer()->walkRules(
            ['title' => 'Hello', 'sku' => 'A-1', 'category' => 'News', 'mystery' => 'X'],
            [
                'title_source' => 'title',
                'title'    => 'post_title',
                'sku'      => 'meta_sku',
                'category' => 'tax_category',
                'mystery'  => 'wat_mystery',
            ],
            'post',
        );

        self::assertSame(
            [
                'core'     => ['post_title' => 'Hello'],
                'meta'     => ['sku' => 'A-1'],
                'tax'      => ['category' => ['News']],
                'custom'   => [],
                'warnings' => ['unknown_destination:wat_mystery'],
            ],
            $result,
        );
    }

    public function test_map_field_value_filter_receives_arguments_in_order(): void
    {
        $captured = null;
        $record   = ['sku' => 'A-1'];
        $mapping  = ['title_source' => 'sku', 'sku' => 'meta_sku'];

        add_filter(
            'flux_importer/map_field_value',
            function (mixed $value, string $dest, string $sourceField, array $record, array $mapping) use (&$captured): mixed {
                $captured = [$value, $dest, $sourceField, $record, $mapping];

                return $value;
            },
            10,
            5,
        );

        $this->previewer()->walkRules($record, $mapping, 'post');

        self::assertSame(['A-1', 'meta_sku', 'sku', $record, $mapping], $captured);
    }

    public function test_map_field_value_return_replaces_value_for_core_meta_and_tax(): void
    {
        add_filter(
            'flux_importer/map_field_value',
            static fn (mixed $value): mixed => $value . '-changed',
            10,
            5,
        );

        $result = $this->previewer()->walkRules(
            ['title' => 'A', 'sku' => 'B', 'category' => 'C'],
            [
                'title_source' => 'title',
                'title'    => 'post_title',
                'sku'      => 'meta_sku',
                'category' => 'tax_category',
            ],
            'post',
        );

        self::assertSame(['post_title' => 'A-changed'], $result['core']);
        self::assertSame(['sku' => 'B-changed'], $result['meta']);
        self::assertSame(['category' => ['C-changed']], $result['tax']);
    }

    public function test_map_field_value_fires_after_the_named_transform(): void
    {
        $seen = null;
        add_filter(
            'flux_importer/map_field_value',
            function (mixed $value) use (&$seen): mixed {
                $seen = $value;

                return $value;
            },
            10,
            5,
        );

        $this->previewer()->walkRules(
            ['sku' => '  A-1  '],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'post',
        );

        self::assertSame('A-1', $seen);
    }

    public function test_is_custom_handler_field_receives_false_and_destination(): void
    {
        $captured = null;
        add_filter(
            'flux_importer/is_custom_handler_field',
            function (mixed $default, string $dest) use (&$captured): mixed {
                $captured = [$default, $dest];

                return false;
            },
            10,
            2,
        );

        $this->previewer()->walkRules(
            ['x' => 'y'],
            ['title_source' => 'x', 'x' => 'wat_x'],
            'post',
        );

        self::assertSame([false, 'wat_x'], $captured);
    }

    public function test_is_custom_handler_field_true_claims_the_value_and_suppresses_the_warning(): void
    {
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);

        $result = $this->previewer()->walkRules(
            ['x' => 'y'],
            ['title_source' => 'x', 'x' => 'wat_x'],
            'post',
        );

        self::assertSame(['wat_x' => 'y'], $result['custom']);
        self::assertSame([], $result['warnings']);
    }

    public function test_is_custom_handler_field_false_keeps_todays_unknown_destination_warning(): void
    {
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => false, 10, 2);

        $result = $this->previewer()->walkRules(
            ['x' => 'y'],
            ['title_source' => 'x', 'x' => 'wat_x'],
            'post',
        );

        self::assertSame([], $result['custom']);
        self::assertContains('unknown_destination:wat_x', $result['warnings']);
    }

    public function test_per_name_transform_filter_fires_via_walk_rules_for_an_unknown_name(): void
    {
        $captured = null;
        add_filter(
            'flux_importer/mapping/transform/does_not_exist',
            function (mixed $value, mixed $raw, array $record) use (&$captured): mixed {
                $captured = [$value, $raw, $record];

                return $value;
            },
            10,
            3,
        );

        $record = ['sku' => 'x'];
        $this->previewer()->walkRules(
            $record,
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist']],
            'post',
        );

        self::assertSame(['x', 'x', $record], $captured);
    }

    public function test_per_name_transform_filter_does_not_fire_when_the_rule_names_no_transform(): void
    {
        $fired = false;
        add_filter(
            'flux_importer/mapping/transform/trim',
            function (mixed $value) use (&$fired): mixed {
                $fired = true;

                return $value;
            },
            10,
            1,
        );

        $this->previewer()->walkRules(
            ['sku' => 'x'],
            ['title_source' => 'sku', 'sku' => 'meta_sku'],
            'post',
        );

        self::assertFalse($fired);
    }

    public function test_unknown_transform_warning_still_fires_when_nothing_handles_the_name(): void
    {
        $result = $this->previewer()->walkRules(
            ['sku' => 'x'],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist']],
            'post',
        );

        self::assertContains('unknown_transform:does_not_exist', $result['warnings']);
    }

    public function test_unknown_transform_warning_disappears_when_a_listener_handles_the_name(): void
    {
        add_filter(
            'flux_importer/mapping/transform/does_not_exist',
            static fn (mixed $value): mixed => strrev((string) $value),
            10,
            1,
        );

        $result = $this->previewer()->walkRules(
            ['sku' => 'abc'],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist']],
            'post',
        );

        self::assertSame(['sku' => 'cba'], $result['meta']);
        self::assertSame([], $result['warnings']);
    }

    public function test_unknown_transform_warning_disappears_when_a_listener_returns_the_value_unchanged(): void
    {
        add_filter(
            'flux_importer/mapping/transform/does_not_exist',
            static fn (mixed $value): mixed => $value,
            10,
            1,
        );

        $result = $this->previewer()->walkRules(
            ['sku' => 'abc'],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist']],
            'post',
        );

        self::assertSame(['sku' => 'abc'], $result['meta']);
        self::assertSame([], $result['warnings']);
    }

    public function test_known_transform_never_warns_with_or_without_a_listener(): void
    {
        $withoutListener = $this->previewer()->walkRules(
            ['sku' => '  A-1  '],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'post',
        );
        self::assertSame([], $withoutListener['warnings']);

        add_filter('flux_importer/mapping/transform/trim', static fn (mixed $value): mixed => $value, 10, 1);

        $withListener = $this->previewer()->walkRules(
            ['sku' => '  A-1  '],
            ['title_source' => 'sku', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'post',
        );
        self::assertSame([], $withListener['warnings']);
    }
}
