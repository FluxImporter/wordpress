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
}
