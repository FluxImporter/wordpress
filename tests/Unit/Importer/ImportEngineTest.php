<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Destination\PostDestination;
use PHPUnit\Framework\TestCase;

final class ImportEngineTest extends TestCase
{
    private ImportEngine $engine;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        $GLOBALS['wp_test_filters'] = [];
        $this->engine = new ImportEngine(new MappingTransforms(), new PostDestination());
    }

    public function test_creates_post_with_title_from_explicit_rule(): void
    {
        $this->engine->import(
            ['name' => 'Hello'],
            [
                'importer_id'   => 'imp-1',
                'post_type'     => 'post',
                'unique_fields' => ['sku'],
                'name'          => 'post_title',
                'name_meta'     => 'meta_sku',
            ],
            'imp-1',
        );
        $result = $this->engine->import(
            ['name' => 'Hello', 'code' => 'A1'],
            [
                'name' => 'post_title',
                'code' => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
        self::assertSame('Hello', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
    }

    public function test_resolves_title_from_title_source_shortcut(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
    }

    public function test_explicit_post_title_rule_beats_title_source(): void
    {
        $result = $this->engine->import(
            ['preferred' => 'Real', 'fallback' => 'Fallback', 'code' => 'A1'],
            [
                'title_source' => 'fallback',
                'preferred'    => 'post_title',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('Real', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
    }

    public function test_missing_title_returns_failed(): void
    {
        $result = $this->engine->import(
            ['code' => 'A1'],
            ['code' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('failed', $result->status);
        self::assertSame('title_required', $result->error);
    }

    public function test_content_template_renders_dot_path(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'author' => ['name' => 'Ada'], 'code' => 'A1'],
            [
                'title_source'     => 'name',
                'content_template' => 'By {{author.name}}',
                'code'             => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('By Ada', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_content_template_missing_token_renders_empty(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            [
                'title_source'     => 'name',
                'content_template' => 'By {{author.name}}',
                'code'             => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('By ', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_explicit_post_content_rule_used_when_no_template(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'body' => 'BODY', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'body'         => 'post_content',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('BODY', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_dict_form_mapping_rule_with_transform(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => '  A1  '],
            [
                'title_source' => 'name',
                'code'         => ['field' => 'meta_sku', 'transform' => 'trim'],
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
    }

    public function test_unknown_transform_passes_through_with_warning(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'code'         => ['field' => 'meta_sku', 'transform' => 'does_not_exist'],
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertContains('unknown_transform:does_not_exist', $result->warnings);
    }

    public function test_unknown_destination_prefix_records_warning_and_skips(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1', 'extra' => 'X'],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'extra'        => 'mystery_X',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertContains('unknown_destination:mystery_X', $result->warnings);
    }

    public function test_taxonomy_mapping_assigns_terms(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1', 'cat' => ['News', 'Tips']],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'cat'          => 'tax_category',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame(['News', 'Tips'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_identity_uses_unique_fields_list_in_order(): void
    {
        $first = $this->engine->import(
            ['name' => 'hi', 'a' => 'X', 'b' => 'Y'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
                'b'            => 'meta_b',
            ],
            'imp-1',
            'post',
            ['a', 'b'],
        );
        self::assertSame('a=X' . "\x1f" . 'b=Y', $GLOBALS['wp_test_postmeta'][$first->postId]['_flux_unique_value']);
    }

    public function test_identity_falls_back_to_legacy_unique_field(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'a' => 'X'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
            ],
            'imp-1',
            'post',
            null,
            'a',
        );
        self::assertSame('a=X', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_missing_identity_value_returns_failed(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
            ],
            'imp-1',
            'post',
            ['a'],
        );
        self::assertSame('failed', $result->status);
        self::assertSame('identity_unresolved', $result->error);
    }

    public function test_first_call_with_extra_garbage_does_not_explode(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'tag' => ['news']],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'tag'          => 'tax_post_tag',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
    }
}
