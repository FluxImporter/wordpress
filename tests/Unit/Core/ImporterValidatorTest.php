<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use PHPUnit\Framework\TestCase;

final class ImporterValidatorTest extends TestCase
{
    private ImporterValidator $validator;

    protected function setUp(): void
    {
        SourceRegistry::reset();
        $this->validator = new ImporterValidator(new SourceFactory(), SourceRegistry::getInstance());
    }

    protected function tearDown(): void
    {
        SourceRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_validate_passes_on_fully_configured_api_importer(): void
    {
        $errors = $this->validator->validateForPublish([
            'name'          => 'Products',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/items', 'auth_type' => 'none'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);
        self::assertSame([], $errors);
    }

    public function test_validate_reports_missing_source_type(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'field_mapping' => ['title' => 'name'], 'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('required', $errors['source_type']);
    }

    public function test_validate_reports_unknown_source_type(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'notreal', 'source_config' => [], 'field_mapping' => ['a' => 'b'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('unknown', $errors['source_type']);
    }

    public function test_validate_reports_invalid_source_config(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api', 'source_config' => [], 'field_mapping' => ['a' => 'b'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['source_config']);
    }

    public function test_validate_reports_empty_field_mapping(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('required', $errors['field_mapping']);
    }

    public function test_validate_reports_missing_post_type_and_unique_field(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['a' => 'b'],
        ]);
        self::assertSame('required', $errors['post_type']);
        self::assertSame('required', $errors['unique_field']);
    }

    public function test_mapping_unique_fields_satisfy_the_identity_requirement(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'unique_field'  => '',
            'field_mapping' => ['title' => 'name', 'unique_fields' => ['sku']],
        ]));

        self::assertSame([], $errors);
    }

    public function test_identity_requirement_reported_when_neither_form_is_present(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'unique_field'  => '',
            'field_mapping' => ['title' => 'name', 'unique_fields' => []],
        ]));

        self::assertSame('required', $errors['unique_field']);
    }

    public function test_validate_rejects_malformed_filters(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name', 'filters' => 'not-a-list'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['filters']);
    }

    public function test_validate_rejects_filter_rule_without_field(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['filters']);
    }

    public function test_validate_passes_unknown_operator_leniently(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['field' => 'status', 'operator' => 'contians', 'value' => 'x']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertArrayNotHasKey('filters', $errors);
    }

    public function test_validate_passes_well_formed_filters(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertArrayNotHasKey('filters', $errors);
    }

    public function test_accepts_entity_type_post(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow(['entity_type' => 'post']));
        self::assertSame([], $errors);
    }

    public function test_accepts_entity_type_user(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow(['entity_type' => 'user']));
        self::assertSame([], $errors);
    }

    public function test_accepts_entity_type_term(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'term',
            'settings'    => ['taxonomy' => 'category'],
        ]));
        self::assertSame([], $errors);
    }

    public function test_rejects_unknown_entity_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow(['entity_type' => 'widget']));
        self::assertSame('unknown', $errors['entity_type']);
    }

    public function test_missing_entity_type_defaults_to_post(): void
    {
        $row = $this->validRow();
        // No entity_type key set; defaults to 'post' implicitly.
        $errors = $this->validator->validateForPublish($row);
        self::assertSame([], $errors);
    }

    public function test_user_importer_does_not_need_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'user',
            'post_type'   => '',
        ]));

        self::assertSame([], $errors);
    }

    public function test_term_importer_does_not_need_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'term',
            'post_type'   => '',
            'settings'    => ['taxonomy' => 'category'],
        ]));

        self::assertSame([], $errors);
    }

    public function test_term_importer_needs_a_taxonomy(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'term',
            'post_type'   => '',
            'settings'    => [],
        ]));

        self::assertSame('required', $errors['taxonomy']);
        self::assertArrayNotHasKey('post_type', $errors);
    }

    public function test_post_importer_still_needs_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'post',
            'post_type'   => '',
        ]));

        self::assertSame('required', $errors['post_type']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validRow(array $overrides = []): array
    {
        return array_merge([
            'name'          => 'Products',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/items', 'auth_type' => 'none'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ], $overrides);
    }
}
