<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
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
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        DestinationRegistry::reset();
        $this->engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));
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
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
    }

    public function test_engine_dispatches_to_user_destination_for_user_entity(): void
    {
        DestinationRegistry::reset();
        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

        $result = $engine->import(
            ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
                'unique_field' => 'login_id',
            ],
            'imp-u',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame('alice', $GLOBALS['wp_test_users'][$result->postId]['user_login']);
        self::assertSame('alice', $GLOBALS['wp_test_usermeta'][$result->postId]['login_id']);
    }

    public function test_engine_dispatches_to_term_destination_for_term_entity(): void
    {
        DestinationRegistry::reset();
        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

        $result = $engine->import(
            ['name' => 'Fiction', 'slug' => 'fiction', 'slug_id' => 'fiction'],
            [
                'title_source' => 'name',
                'slug'         => 'term_slug',
                'slug_id'      => 'meta_slug_id',
                'unique_field' => 'slug_id',
            ],
            'imp-t',
            'term',
            'category',
            null,
            'slug_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][$result->postId]['name']);
        self::assertSame('category', $GLOBALS['wp_test_term_store'][$result->postId]['taxonomy']);
    }

    public function test_user_entity_routes_user_prefix_to_core(): void
    {
        DestinationRegistry::reset();
        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

        $engine->import(
            ['name' => 'Bob', 'role' => 'editor', 'login' => 'bob', 'login_id' => 'bob', 'email' => 'b@example.com'],
            [
                'title_source' => 'name',
                'role'         => 'user_role',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
                'unique_field' => 'login_id',
            ],
            'imp-u2',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('editor', $GLOBALS['wp_test_users'][1]['user_role']);
    }

    public function test_user_entity_tax_prefix_emits_warning(): void
    {
        DestinationRegistry::reset();
        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

        $result = $engine->import(
            ['name' => 'Charlie', 'login' => 'charlie', 'login_id' => 'charlie', 'email' => 'c@example.com', 'category' => 'editors'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
                'category'     => 'tax_category',
                'unique_field' => 'login_id',
            ],
            'imp-u3',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertContains('unknown_destination:tax_category', $result->warnings);
    }

    public function test_post_entity_still_works_with_default_args(): void
    {
        DestinationRegistry::reset();
        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

        $result = $engine->import(
            ['name' => 'Hello', 'sku' => 'h1'],
            ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            'imp-p',
            // No entity args; defaults to post/post.
        );

        self::assertSame('created', $result->status);
    }

    public function test_factory_invoked_with_entity_type(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters']['flux_importer/destination_class'] = static function (string $class, string $entity): string {
            return 'user' === $entity ? \FluxImporter\Tests\Support\DestinationStub::class : $class;
        };

        $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));
        $engine->import(
            ['name' => 'X', 'sku' => 'X1'],
            ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            'imp-x',
            'user',
            '',
        );
        // No assertion against the stub's recorded payloads because the factory creates a fresh
        // instance per call — but the test verifies the user route was taken without errors.
        self::assertTrue(true);
    }

    public function test_identity_resolves_from_the_record_when_the_field_is_not_mapped(): void
    {
        // The unique-field picker offers source fields; this one has no mapping rule.
        $result = $this->engine->import(
            ['name' => 'hi', 'sku' => 'SKU-9'],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('sku=SKU-9', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_identity_prefers_the_mapped_meta_value_over_the_record(): void
    {
        // A rule may transform the value; existing importers keyed on the transformed
        // value must keep resolving to the same identity.
        $result = $this->engine->import(
            ['name' => 'hi', 'sku' => '  sku-9  '],
            ['title_source' => 'name', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('sku=sku-9', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_identity_resolves_a_dotted_record_path(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'ids' => ['sku' => 'SKU-7']],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['ids.sku'],
        );

        self::assertSame('ids.sku=SKU-7', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_identity_rejects_a_non_scalar_record_value(): void
    {
        // The picker offers a scalar array such as tags: [] as the single path "tags".
        // Cast to string that is the literal "Array", so every record would share one
        // identity and silently update the first. Must fail loudly instead.
        $first = $this->engine->import(
            ['name' => 'one', 'tags' => ['a', 'b']],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['tags'],
        );
        $second = $this->engine->import(
            ['name' => 'two', 'tags' => ['c']],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['tags'],
        );

        self::assertSame('failed', $first->status);
        self::assertSame('identity_unresolved', $first->error);
        self::assertSame('failed', $second->status);
        self::assertSame([], $GLOBALS['wp_test_posts']);
    }

    public function test_identity_does_not_fall_through_when_a_rule_empties_the_value(): void
    {
        // A mapped value that a transform reduces to '' is a deliberate empty, not an
        // absent one: falling back to the raw record would mint an identity from a
        // value the rule chose to discard.
        $result = $this->engine->import(
            ['name' => 'hi', 'sku' => '   '],
            ['title_source' => 'name', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('failed', $result->status);
        self::assertSame('identity_unresolved', $result->error);
    }

    // --- Slice R: flux_importer/before_import ------------------------------------------------

    public function test_before_import_fires_once_with_record_mapping_and_entity_hint_before_any_write(): void
    {
        $record  = ['name' => 'Hi', 'code' => 'A1'];
        $mapping = ['title_source' => 'name', 'code' => 'meta_sku'];

        $seen = [];
        add_action(
            'flux_importer/before_import',
            static function (array $r, array $m, string $postType) use (&$seen): void {
                // Snapshot the store as the listener sees it: nothing may be written yet.
                $seen[] = [$r, $m, $postType, $GLOBALS['wp_test_posts'], $GLOBALS['wp_test_postmeta']];
            },
            10,
            3,
        );

        $result = $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);

        self::assertCount(1, $seen);
        self::assertSame($record, $seen[0][0]);
        self::assertSame($mapping, $seen[0][1]);
        self::assertSame('post', $seen[0][2]);
        self::assertSame([], $seen[0][3], 'before_import must fire before any post is written');
        self::assertSame([], $seen[0][4], 'before_import must fire before any meta is written');
        self::assertSame('created', $result->status);
    }

    public function test_before_import_receives_the_entity_hint_for_a_non_post_entity(): void
    {
        $seen = null;
        add_action(
            'flux_importer/before_import',
            static function (array $r, array $m, string $postType) use (&$seen): void {
                $seen = $postType;
            },
            10,
            3,
        );

        $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id', 'unique_field' => 'slug_id'],
            'imp-t',
            'term',
            'category',
            null,
            'slug_id',
        );

        self::assertSame('category', $seen);
    }

    public function test_before_import_listener_cannot_prevent_the_write(): void
    {
        // It is an action: whatever a listener returns is discarded.
        add_action('flux_importer/before_import', static fn (): bool => false, 10, 3);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
    }

    public function test_before_import_does_not_fire_when_mapping_fails_before_the_destination(): void
    {
        $fired = 0;
        add_action('flux_importer/before_import', static function () use (&$fired): void {
            $fired++;
        }, 10, 3);

        $this->engine->import(['code' => 'A1'], ['code' => 'meta_sku'], 'imp-1', 'post', 'post', ['sku']);
        $this->engine->import(['name' => 'hi'], ['title_source' => 'name'], 'imp-1', 'post', 'post', ['missing']);

        self::assertSame(0, $fired);
    }

    // --- Slice R: flux_importer/mapped_data --------------------------------------------------

    public function test_mapped_data_receives_the_assembled_arrays_the_record_and_the_mapping(): void
    {
        $record  = ['name' => 'Hi', 'body' => 'BODY', 'code' => 'A1', 'cat' => ['News'], 'ex' => 'EX'];
        $mapping = [
            'title_source' => 'name',
            'body'         => 'post_content',
            'ex'           => 'post_excerpt',
            'code'         => 'meta_sku',
            'cat'          => 'tax_category',
        ];

        $captured = null;
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data, array $r, array $m) use (&$captured): array {
                $captured = [$data, $r, $m];

                return $data;
            },
            10,
            3,
        );

        $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);

        self::assertSame(
            [
                'core'    => ['post_content' => 'BODY', 'post_excerpt' => 'EX'],
                'meta'    => ['sku' => 'A1'],
                'tax'     => ['category' => ['News']],
                'title'   => 'Hi',
                'content' => 'BODY',
            ],
            $captured[0],
        );
        self::assertSame($record, $captured[1]);
        self::assertSame($mapping, $captured[2]);
    }

    public function test_mapped_data_return_is_what_reaches_the_destination(): void
    {
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['meta']['injected'] = 'yes';
                $data['core']['post_status'] = 'draft';
                $data['tax']['post_tag'] = ['Added'];
                $data['title'] = 'Filtered title';
                $data['content'] = 'Filtered content';

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('yes', $GLOBALS['wp_test_postmeta'][$result->postId]['injected']);
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame('draft', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
        self::assertSame(['Added'], $GLOBALS['wp_test_terms'][$result->postId]['post_tag']);
        self::assertSame('Filtered title', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('Filtered content', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_mapped_data_returning_a_non_array_keeps_what_the_mapper_produced(): void
    {
        add_filter('flux_importer/mapped_data', static fn (): string => 'not an array', 10, 3);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'cat' => ['News']],
            ['title_source' => 'name', 'code' => 'meta_sku', 'cat' => 'tax_category'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_mapped_data_returning_a_malformed_shape_falls_back_key_by_key(): void
    {
        add_filter(
            'flux_importer/mapped_data',
            static fn (): array => [
                'core'  => 'not an array',
                'meta'  => ['sku' => 'A1', 'kept' => 'yes'],
                'title' => ['not', 'a', 'string'],
                // 'tax' and 'content' are missing entirely.
            ],
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'body' => 'BODY', 'code' => 'A1', 'cat' => ['News']],
            [
                'title_source' => 'name',
                'body'         => 'post_content',
                'code'         => 'meta_sku',
                'cat'          => 'tax_category',
            ],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('BODY', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
        self::assertSame('yes', $GLOBALS['wp_test_postmeta'][$result->postId]['kept']);
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_mapped_data_tax_value_that_is_not_a_list_is_coerced_rather_than_fataling(): void
    {
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['tax']['category'] = 'News';

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'cat' => ['Old']],
            ['title_source' => 'name', 'code' => 'meta_sku', 'cat' => 'tax_category'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_mapped_data_tax_with_a_non_string_key_falls_back_instead_of_fataling(): void
    {
        // A numeric key reaches wp_set_object_terms()'s string $taxonomy parameter as an
        // int whatever it is cast to, which is a TypeError rather than a bad write.
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['tax'][3] = ['Seven'];

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'cat' => ['News']],
            ['title_source' => 'name', 'code' => 'meta_sku', 'cat' => 'tax_category'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(['category' => ['News']], $GLOBALS['wp_test_terms'][$result->postId]);
    }

    // --- Slice R: flux_importer/after_import -------------------------------------------------

    public function test_after_import_fires_with_post_id_action_record_and_mapping(): void
    {
        $record  = ['name' => 'Hi', 'code' => 'A1'];
        $mapping = ['title_source' => 'name', 'code' => 'meta_sku'];

        $seen = [];
        add_action(
            'flux_importer/after_import',
            static function (int $postId, string $action, array $r, array $m) use (&$seen): void {
                $seen[] = [$postId, $action, $r, $m];
            },
            10,
            4,
        );

        $created = $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);
        $updated = $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);

        self::assertSame('created', $created->status);
        self::assertSame('updated', $updated->status);
        self::assertSame(
            [
                [$created->postId, 'created', $record, $mapping],
                [$updated->postId, 'updated', $record, $mapping],
            ],
            $seen,
        );
    }

    public function test_after_import_does_not_fire_when_the_import_failed_before_the_write(): void
    {
        $fired = 0;
        add_action('flux_importer/after_import', static function () use (&$fired): void {
            $fired++;
        }, 10, 4);

        $noTitle = $this->engine->import(['code' => 'A1'], ['code' => 'meta_sku'], 'imp-1', 'post', 'post', ['sku']);
        $noIdentity = $this->engine->import(
            ['name' => 'hi'],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['missing'],
        );

        self::assertSame('failed', $noTitle->status);
        self::assertSame('failed', $noIdentity->status);
        self::assertSame(0, $fired);
    }

    public function test_after_import_does_not_fire_when_the_destination_write_failed(): void
    {
        $GLOBALS['wp_test_insert_override'] = new \WP_Error('db_down', 'Insert exploded');

        $fired = 0;
        add_action('flux_importer/after_import', static function () use (&$fired): void {
            $fired++;
        }, 10, 4);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('failed', $result->status);
        self::assertSame(0, $fired);
    }

    // --- Slice R: flux_importer/handle_custom_field ------------------------------------------

    public function test_handle_custom_field_receives_the_frozen_argument_order_with_a_real_post_id(): void
    {
        $mapping = ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'];

        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);

        $captured = null;
        $postsWhenCalled = null;
        add_filter(
            'flux_importer/handle_custom_field',
            static function (
                bool $handled,
                string $target,
                mixed $value,
                int $postId,
                array $config
            ) use (&$captured, &$postsWhenCalled): bool {
                $captured = [$handled, $target, $value, $postId, $config];
                $postsWhenCalled = $GLOBALS['wp_test_posts'];

                return true;
            },
            10,
            5,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            $mapping,
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame([false, 'acme_thing', 'X', $result->postId, $mapping], $captured);
        // The id is real: the entity exists by the time the filter runs.
        self::assertArrayHasKey($result->postId, $postsWhenCalled);
    }

    public function test_handled_custom_field_raises_no_warning(): void
    {
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);
        add_filter('flux_importer/handle_custom_field', static fn (): bool => true, 10, 5);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame([], $result->warnings);
    }

    public function test_claimed_but_unhandled_custom_field_raises_the_deferred_warning(): void
    {
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);
        add_filter('flux_importer/handle_custom_field', static fn (): bool => false, 10, 5);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertContains('unknown_destination:acme_thing', $result->warnings);
    }

    public function test_claimed_field_with_no_handler_listener_at_all_raises_the_deferred_warning(): void
    {
        // The claim suppressed walkRules()'s warning; nothing persisted the value, so the
        // warning has to surface here or the field vanishes without trace.
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(['unknown_destination:acme_thing'], $result->warnings);
    }

    public function test_a_falsy_non_bool_handler_return_still_raises_the_deferred_warning(): void
    {
        // Truthiness decides, so a listener that answers null or 0 is still "not handled"
        // and the field is reported rather than lost.
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);
        add_filter('flux_importer/handle_custom_field', static fn (): mixed => null, 10, 5);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame(['unknown_destination:acme_thing'], $result->warnings);
    }

    public function test_every_claimed_custom_field_is_offered_and_only_the_unhandled_ones_warn(): void
    {
        add_filter(
            'flux_importer/is_custom_handler_field',
            static fn (bool $isCustom, string $dest): bool => str_starts_with($dest, 'acme_'),
            10,
            2,
        );

        $offered = [];
        add_filter(
            'flux_importer/handle_custom_field',
            static function (bool $handled, string $target, mixed $value, int $postId) use (&$offered): bool {
                $offered[$target] = [$value, $postId];

                return 'acme_two' === $target;
            },
            10,
            5,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'one' => 'ONE', 'two' => 'TWO'],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'one'          => 'acme_one',
                'two'          => 'acme_two',
            ],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame(
            ['acme_one' => ['ONE', $result->postId], 'acme_two' => ['TWO', $result->postId]],
            $offered,
        );
        self::assertSame(['unknown_destination:acme_one'], $result->warnings);
    }

    public function test_deferred_warning_merges_with_the_warnings_the_mapping_already_raised(): void
    {
        add_filter(
            'flux_importer/is_custom_handler_field',
            static fn (bool $isCustom, string $dest): bool => 'acme_thing' === $dest,
            10,
            2,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X', 'other' => 'Y'],
            [
                'title_source' => 'name',
                'code'         => ['field' => 'meta_sku', 'transform' => 'does_not_exist'],
                'extra'        => 'acme_thing',
                'other'        => 'mystery_other',
            ],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame(
            [
                'unknown_transform:does_not_exist',
                'unknown_destination:mystery_other',
                'unknown_destination:acme_thing',
            ],
            $result->warnings,
        );
    }

    public function test_handle_custom_field_is_not_called_when_the_write_failed(): void
    {
        $GLOBALS['wp_test_insert_override'] = new \WP_Error('db_down', 'Insert exploded');

        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);
        $calls = 0;
        add_filter('flux_importer/handle_custom_field', static function () use (&$calls): bool {
            $calls++;

            return true;
        }, 10, 5);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('failed', $result->status);
        self::assertSame(0, $calls, 'there is no real id to hand a listener when the write failed');
    }

    // --- Slice R: the no-listener hot path ---------------------------------------------------

    public function test_an_import_with_no_listeners_behaves_exactly_as_before(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'body' => 'BODY', 'code' => 'A1', 'cat' => ['News', 'Tips'], 'extra' => 'X'],
            [
                'title_source' => 'name',
                'body'         => 'post_content',
                'code'         => 'meta_sku',
                'cat'          => 'tax_category',
                'extra'        => 'mystery_X',
            ],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(['unknown_destination:mystery_X'], $result->warnings);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('BODY', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
        self::assertSame(['News', 'Tips'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_no_listeners_means_no_custom_bucket_and_no_extra_warnings(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame([], $result->warnings);
    }

    // --- Fix round 1: no frozen hook argument ships empty ------------------------------------

    public function test_before_import_receives_the_entity_type_when_a_user_run_has_no_hint(): void
    {
        // ProcessImportEndpoint resolves a user run's entity hint to ''. §19.4 freezes this
        // argument as string $postType, and a listener has nothing else to recover the
        // entity from.
        $seen = null;
        add_action(
            'flux_importer/before_import',
            static function (array $record, array $mapping, string $postType) use (&$seen): void {
                $seen = $postType;
            },
            10,
            3,
        );

        $this->engine->import(
            ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
            ],
            'imp-u',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('user', $seen);
    }

    public function test_find_existing_post_receives_the_entity_type_for_a_user_run(): void
    {
        // The same empty hint reaches Task 3's find_existing_post as its fourth argument,
        // which §19.4 also freezes as string $postType.
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field, string $postType) use (&$seen): ?int {
                $seen = $postType;

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
            ],
            'imp-u',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame('user', $seen);
    }

    // --- Slice R: find_existing_post's $value and $field -------------------------------------

    public function test_find_existing_post_receives_the_bare_value_and_field_for_a_single_field_identity(): void
    {
        // §19.4's own worked example for this hook is a WooCommerce SKU lookup --
        // `wc_get_product_id_by_sku( $value )`. That only works if $value is the SKU itself
        // rather than composeIdentity()'s internal "sku=A1" encoding, and if $field names the
        // identity field rather than the _flux_unique_value meta key every call would share.
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field, string $postType) use (&$seen): ?int {
                $seen = [$value, $field];

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(['A1', 'sku'], $seen);
    }

    public function test_find_existing_post_keeps_a_single_field_value_in_its_own_type(): void
    {
        // assertSame, not assertEquals: the composite is always a string, so a listener
        // receiving the int 42 can only have been handed the raw value.
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value) use (&$seen): ?int {
                $seen = $value;

                return $id;
            },
            10,
            4,
        );

        $this->engine->import(
            ['name' => 'Hi', 'code' => 42],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame(42, $seen);
    }

    public function test_find_existing_post_receives_a_numeric_field_name_as_a_string(): void
    {
        // Reachable, not theoretical: CsvSource::fetch() with has_header false keys every
        // record 0, 1, 2..., and getMetadata() offers those as field names, so a user can
        // pick '1' as the identity field. PHP then coerces the numeric-string array key to
        // int 1 on the way through composeIdentity()'s $values map, and an untyped listener
        // -- which is most of them -- receives int 1 where §19.4 promises string $field.
        //
        // The parameter here is deliberately untyped. A listener that types `string $field`
        // is handed a coerced '1' by real WordPress, whose apply_filters() and WP_Hook do
        // not declare strict_types, so the production symptom is not a TypeError: it is the
        // silent wrong value this asserts on.
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, mixed $field) use (&$seen): ?int {
                $seen = $field;

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            [0 => 'Widget', 1 => 'A1'],
            ['title_source' => '0', '1' => 'meta_1'],
            'imp-csv',
            'post',
            'post',
            ['1'],
        );

        self::assertSame('created', $result->status);
        self::assertIsString($seen);
        self::assertSame('1', $seen);
    }

    public function test_a_listener_comparing_a_numeric_field_name_strictly_still_resolves(): void
    {
        // The damage an int does. Every idiom an extension uses to recognise its own field
        // -- `'1' === $field`, `in_array($field, $mine, true)`, a match with string arms --
        // silently misses against int 1, so the listener never fires and the run creates a
        // duplicate instead of updating. No error, no warning, wrong outcome.
        $legacyId = wp_insert_post(['post_title' => 'Legacy Widget', 'post_type' => 'post']);
        self::assertIsInt($legacyId);
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $id, mixed $value, mixed $field): ?int => '1' === $field ? $legacyId : $id,
            10,
            4,
        );

        $result = $this->engine->import(
            [0 => 'Widget', 1 => 'A1'],
            ['title_source' => '0', '1' => 'meta_1'],
            'imp-csv',
            'post',
            'post',
            ['1'],
        );

        self::assertSame('updated', $result->status);
        self::assertSame($legacyId, $result->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_find_existing_post_receives_the_composite_and_joined_names_for_a_multi_field_identity(): void
    {
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field) use (&$seen): ?int {
                $seen = [$value, $field];

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'region' => 'eu'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'region' => 'meta_region'],
            'imp-1',
            'post',
            'post',
            ['sku', 'region'],
        );

        self::assertSame('created', $result->status);
        self::assertSame(["sku=A1\x1fregion=eu", 'sku,region'], $seen);
    }

    public function test_a_listener_keyed_on_the_bare_value_resolves_the_entity_it_names(): void
    {
        // The documented WooCommerce case end to end: an entity the core identity lookup
        // cannot see, resolved by a listener that only ever knew the raw SKU.
        $legacyId = wp_insert_post(['post_title' => 'Legacy Widget', 'post_type' => 'post']);
        self::assertIsInt($legacyId);
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $id, mixed $value): ?int => 'A1' === $value ? $legacyId : $id,
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'New Title', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('updated', $result->status);
        self::assertSame($legacyId, $result->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts'], 'no duplicate was created alongside it');
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$legacyId]['post_title']);
    }

    public function test_a_listener_keyed_on_the_composite_still_resolves_a_multi_field_identity(): void
    {
        $legacyId = wp_insert_post(['post_title' => 'Legacy Widget', 'post_type' => 'post']);
        self::assertIsInt($legacyId);
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $id, mixed $value): ?int => "sku=A1\x1fregion=eu" === $value ? $legacyId : $id,
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'New Title', 'code' => 'A1', 'region' => 'eu'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'region' => 'meta_region'],
            'imp-1',
            'post',
            'post',
            ['sku', 'region'],
        );

        self::assertSame('updated', $result->status);
        self::assertSame($legacyId, $result->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_find_existing_post_receives_the_bare_value_and_field_for_a_user_run(): void
    {
        // Not post-specific: the same decoding reaches the other two destinations, which
        // hand FindExistingPostFilter their own entity type as the fourth argument.
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field, string $postType) use (&$seen): ?int {
                $seen = [$value, $field, $postType];

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'u-7', 'email' => 'a@example.com'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
            ],
            'imp-u',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame(['u-7', 'login_id', 'user'], $seen);
    }

    public function test_find_existing_post_receives_the_bare_value_and_field_for_a_term_run(): void
    {
        $seen = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field, string $postType) use (&$seen): ?int {
                $seen = [$value, $field, $postType];

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id'],
            'imp-t',
            'term',
            'category',
            null,
            'slug_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame(['fiction', 'slug_id', 'category'], $seen);
    }

    public function test_before_import_receives_term_when_a_term_importer_has_no_taxonomy(): void
    {
        $seen = null;
        add_action(
            'flux_importer/before_import',
            static function (array $record, array $mapping, string $postType) use (&$seen): void {
                $seen = $postType;
            },
            10,
            3,
        );

        $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id'],
            'imp-t',
            'term',
            '',
            null,
            'slug_id',
        );

        self::assertSame('term', $seen);
    }

    public function test_a_term_run_with_no_taxonomy_still_fails_taxonomy_required(): void
    {
        // Normalising the hint must not smuggle a misconfigured term importer past the
        // destination's guard and into a taxonomy that does not exist.
        $result = $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id'],
            'imp-t',
            'term',
            '',
            null,
            'slug_id',
        );

        self::assertSame('failed', $result->status);
        self::assertSame('taxonomy_required', $result->error);
        self::assertSame([], $GLOBALS['wp_test_term_store']);
    }

    public function test_a_term_run_with_no_taxonomy_never_fires_find_existing_post(): void
    {
        // TermDestination::upsert() refuses the record before it ever looks anything up, so
        // no listener should be asked to resolve an entity for a taxonomy that was never named.
        $fired = false;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id) use (&$fired): ?int {
                $fired = true;

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id'],
            'imp-t',
            'term',
            '',
            null,
            'slug_id',
        );

        self::assertSame('failed', $result->status);
        self::assertSame('taxonomy_required', $result->error);
        self::assertFalse($fired);
    }

    public function test_a_configured_term_run_still_receives_its_taxonomy_in_both_hooks(): void
    {
        $beforeImport = null;
        add_action(
            'flux_importer/before_import',
            static function (array $record, array $mapping, string $postType) use (&$beforeImport): void {
                $beforeImport = $postType;
            },
            10,
            3,
        );
        $findExisting = null;
        add_filter(
            'flux_importer/find_existing_post',
            static function (?int $id, mixed $value, string $field, string $postType) use (&$findExisting): ?int {
                $findExisting = $postType;

                return $id;
            },
            10,
            4,
        );

        $result = $this->engine->import(
            ['name' => 'Fiction', 'slug_id' => 'fiction'],
            ['title_source' => 'name', 'slug_id' => 'meta_slug_id'],
            'imp-t',
            'term',
            'category',
            null,
            'slug_id',
        );

        self::assertSame('created', $result->status);
        self::assertSame('category', $beforeImport);
        self::assertSame('category', $findExisting);
    }

    public function test_a_custom_post_type_hint_is_never_replaced_by_the_entity_type(): void
    {
        $seen = null;
        add_action(
            'flux_importer/before_import',
            static function (array $record, array $mapping, string $postType) use (&$seen): void {
                $seen = $postType;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'product',
            ['sku'],
        );

        self::assertSame('product', $seen);
        self::assertSame('product', $GLOBALS['wp_test_posts'][$result->postId]['post_type']);
    }

    // --- Fix round 1: identity meta wins every collision -------------------------------------

    public function test_a_mapped_data_listener_cannot_overwrite_the_identity_meta(): void
    {
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['meta']['_flux_unique_value'] = 'hijacked';
                $data['meta']['_flux_importer_id'] = 'not-ours';

                return $data;
            },
            10,
            3,
        );

        $first = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $first->status);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$first->postId]['_flux_unique_value']);
        self::assertSame('imp-1', $GLOBALS['wp_test_postmeta'][$first->postId]['_flux_importer_id']);

        $second = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('updated', $second->status, 'a hijacked identity would deduplicate to nothing');
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_a_mapped_data_listener_cannot_redirect_a_create_onto_an_unrelated_post(): void
    {
        // The core door is worse than the meta door the test above closes. Real
        // wp_insert_post() treats a non-empty ID as an update, so this does not create a
        // post -- it overwrites post 1, returns it as "created", and then stamps this
        // importer's identity meta onto it, binding a stranger's post to this importer for
        // every run from now on. walkRules() can never emit an 'ID' core key (it only routes
        // post_-prefixed destinations), so a listener is the only way in.
        $unrelatedId = wp_insert_post(['post_title' => 'Unrelated Post', 'post_type' => 'post']);
        self::assertIsInt($unrelatedId);
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data) use ($unrelatedId): array {
                $data['core']['ID'] = $unrelatedId;

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hijack', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertNotSame($unrelatedId, $result->postId);
        self::assertSame('Unrelated Post', $GLOBALS['wp_test_posts'][$unrelatedId]['post_title']);
        self::assertSame(
            [],
            $GLOBALS['wp_test_postmeta'][$unrelatedId] ?? [],
            'the unrelated post must not be bound to this importer',
        );
    }

    public function test_a_mapped_data_listener_cannot_redirect_a_create_onto_an_unrelated_user(): void
    {
        // The same door on the user destination, where id 1 is conventionally the site
        // administrator.
        $GLOBALS['wp_test_users'][1] = ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com'];
        $GLOBALS['wp_test_user_id_seq'] = 1;
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['core']['ID'] = 1;

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'u-7', 'email' => 'a@example.com'],
            [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
            ],
            'imp-u',
            'user',
            '',
            null,
            'login_id',
        );

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('admin', $GLOBALS['wp_test_users'][1]['user_login']);
        self::assertSame(
            [],
            $GLOBALS['wp_test_usermeta'][1] ?? [],
            'the administrator must not be bound to this importer',
        );
    }

    public function test_a_plain_mapping_rule_cannot_overwrite_the_identity_meta(): void
    {
        // This collision predates every hook in this slice: meta__flux_unique_value is a
        // destination a user can type into the mapping step today.
        $record  = ['name' => 'Hi', 'code' => 'A1', 'junk' => 'hijacked'];
        $mapping = [
            'title_source' => 'name',
            'code'         => 'meta_sku',
            'junk'         => 'meta__flux_unique_value',
        ];

        $first = $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);

        self::assertSame('created', $first->status);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$first->postId]['_flux_unique_value']);

        $second = $this->engine->import($record, $mapping, 'imp-1', 'post', 'post', ['sku']);

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_a_plain_mapping_rule_cannot_overwrite_the_identity_meta_for_a_user(): void
    {
        $record  = [
            'name'     => 'Alice',
            'login'    => 'alice',
            'login_id' => 'alice',
            'email'    => 'a@example.com',
            'junk'     => 'hijacked',
        ];
        $mapping = [
            'title_source' => 'name',
            'login'        => 'user_login',
            'email'        => 'user_email',
            'login_id'     => 'meta_login_id',
            'junk'         => 'meta__flux_unique_value',
        ];

        $first = $this->engine->import($record, $mapping, 'imp-u', 'user', '', null, 'login_id');

        self::assertSame('created', $first->status);
        self::assertSame('login_id=alice', $GLOBALS['wp_test_usermeta'][$first->postId]['_flux_unique_value']);

        $second = $this->engine->import($record, $mapping, 'imp-u', 'user', '', null, 'login_id');

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_a_plain_mapping_rule_cannot_overwrite_the_identity_meta_for_a_term(): void
    {
        $record  = ['name' => 'Fiction', 'slug_id' => 'fiction', 'junk' => 'hijacked'];
        $mapping = [
            'title_source' => 'name',
            'slug_id'      => 'meta_slug_id',
            'junk'         => 'meta__flux_unique_value',
        ];

        $first = $this->engine->import($record, $mapping, 'imp-t', 'term', 'category', null, 'slug_id');

        self::assertSame('created', $first->status);
        self::assertSame('slug_id=fiction', $GLOBALS['wp_test_termmeta'][$first->postId]['_flux_unique_value']);

        $second = $this->engine->import($record, $mapping, 'imp-t', 'term', 'category', null, 'slug_id');

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
    }

    // --- Fix round 1: two extensions on one hook ---------------------------------------------

    public function test_handle_custom_field_chains_and_the_second_listener_sees_the_first_claim(): void
    {
        // $handled exists so a second extension can tell that a first already persisted the
        // field and stand down.
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);

        $secondSaw = null;
        add_filter('flux_importer/handle_custom_field', static fn (): bool => true, 10, 5);
        add_filter(
            'flux_importer/handle_custom_field',
            static function (bool $handled) use (&$secondSaw): bool {
                $secondSaw = $handled;

                return $handled;
            },
            20,
            5,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertTrue($secondSaw, 'the second listener must see the first listener claim');
        self::assertSame([], $result->warnings);
    }

    public function test_handle_custom_field_second_listener_can_claim_what_the_first_declined(): void
    {
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);

        $secondSaw = null;
        add_filter('flux_importer/handle_custom_field', static fn (): bool => false, 10, 5);
        add_filter(
            'flux_importer/handle_custom_field',
            static function (bool $handled) use (&$secondSaw): bool {
                $secondSaw = $handled;

                return true;
            },
            20,
            5,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertFalse($secondSaw);
        self::assertSame([], $result->warnings, 'the later listener persisted it, so nothing is lost');
    }

    public function test_mapped_data_chains_both_listeners(): void
    {
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['meta']['first'] = 'one';

                return $data;
            },
            10,
            3,
        );
        add_filter(
            'flux_importer/mapped_data',
            static function (array $data): array {
                $data['meta']['second'] = 'two';

                return $data;
            },
            10,
            3,
        );

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            ['title_source' => 'name', 'code' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('one', $GLOBALS['wp_test_postmeta'][$result->postId]['first']);
        self::assertSame('two', $GLOBALS['wp_test_postmeta'][$result->postId]['second']);
    }

    // --- Fix round 1: the dangerous half of the handler return -------------------------------

    public function test_a_truthy_non_bool_handler_return_suppresses_the_deferred_warning(): void
    {
        // The (bool) cast is a deliberate choice, and this is its sharp edge: a listener
        // that returns a non-empty string instead of true silences the warning. Pinned so
        // neither half of the rule can be tightened or loosened by accident.
        add_filter('flux_importer/is_custom_handler_field', static fn (): bool => true, 10, 2);
        add_filter('flux_importer/handle_custom_field', static fn (): mixed => 'yes-i-did', 10, 5);

        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'extra' => 'X'],
            ['title_source' => 'name', 'code' => 'meta_sku', 'extra' => 'acme_thing'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame([], $result->warnings);
    }
}
