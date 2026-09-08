<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Settings\SettingsSchema;
use PHPUnit\Framework\TestCase;

final class SettingsSchemaTest extends TestCase
{
    public function test_defaults_match_the_design(): void
    {
        self::assertSame([
            'general'        => ['chunk_size' => 50],
            'reconciliation' => ['enabled' => true],
            'queue'          => ['redis_host' => '', 'redis_port' => 6379, 'redis_password' => ''],
            'ai'             => ['provider' => '', 'api_key' => '', 'model' => '', 'instructions' => ''],
        ], (new SettingsSchema())->defaults());
    }

    public function test_chunk_size_default_is_the_processor_default(): void
    {
        $field = (new SettingsSchema())->field('general.chunk_size');

        self::assertSame(ChunkedProcessor::DEFAULT_CHUNK_SIZE, $field['default']);
    }

    public function test_has_and_field(): void
    {
        $schema = new SettingsSchema();

        self::assertTrue($schema->has('queue.redis_port'));
        self::assertFalse($schema->has('queue.nope'));
        self::assertFalse($schema->has('general'));
        self::assertSame([], $schema->field('queue.nope'));
    }

    public function test_ranges_and_lengths(): void
    {
        $schema = new SettingsSchema();

        self::assertSame(1, $schema->field('general.chunk_size')['min']);
        self::assertSame(1000, $schema->field('general.chunk_size')['max']);
        self::assertSame(1, $schema->field('queue.redis_port')['min']);
        self::assertSame(65535, $schema->field('queue.redis_port')['max']);
        self::assertSame(255, $schema->field('queue.redis_host')['max_length']);
        self::assertSame(255, $schema->field('queue.redis_password')['max_length']);
    }

    public function test_the_redis_password_and_the_ai_key_are_secret(): void
    {
        self::assertSame(['queue.redis_password', 'ai.api_key'], (new SettingsSchema())->secretKeys());
    }

    public function test_ai_fields(): void
    {
        $schema = new SettingsSchema();

        self::assertSame('enum', $schema->field('ai.provider')['type']);
        self::assertSame(['', 'openai', 'anthropic'], $schema->field('ai.provider')['values']);
        self::assertTrue($schema->field('ai.api_key')['secret']);
        self::assertSame(512, $schema->field('ai.api_key')['max_length']);
        self::assertSame('FLUXIMPORTER_AI_API_KEY', $schema->field('ai.api_key')['constant']);
        self::assertSame(128, $schema->field('ai.model')['max_length']);
        self::assertSame('text', $schema->field('ai.instructions')['type']);
        self::assertSame(4000, $schema->field('ai.instructions')['max_length']);
    }

    public function test_redis_fields_name_their_constants(): void
    {
        $schema = new SettingsSchema();

        self::assertSame('FLUXIMPORTER_REDIS_HOST', $schema->field('queue.redis_host')['constant']);
        self::assertSame('FLUXIMPORTER_REDIS_PORT', $schema->field('queue.redis_port')['constant']);
        self::assertSame('FLUXIMPORTER_REDIS_PASSWORD', $schema->field('queue.redis_password')['constant']);
        self::assertArrayNotHasKey('constant', $schema->field('general.chunk_size'));
    }

    public function test_parts_splits_on_the_first_dot(): void
    {
        self::assertSame(['queue', 'redis_host'], SettingsSchema::parts('queue.redis_host'));
        self::assertSame(['general', ''], SettingsSchema::parts('general'));
    }
}
