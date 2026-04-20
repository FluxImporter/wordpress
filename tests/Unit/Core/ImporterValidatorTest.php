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
}
