<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class SettingsStoreTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function store(?array $constants = null): SettingsStore
    {
        return new SettingsStore(new SettingsSchema(), $constants);
    }

    public function test_all_returns_defaults_when_nothing_is_stored(): void
    {
        self::assertSame((new SettingsSchema())->defaults(), $this->store()->all());
    }

    public function test_a_missing_key_reads_as_its_default(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $all = $this->store()->all();

        self::assertSame(10, $all['general']['chunk_size']);
        self::assertSame(6379, $all['queue']['redis_port']);
    }

    public function test_update_merges_and_preserves_unknown_sections(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'legacy'  => ['provider' => 'openai'],
        ];

        $this->store()->update(['queue' => ['redis_host' => 'redis.local']]);

        self::assertSame([
            'general' => ['chunk_size' => 10],
            'legacy'  => ['provider' => 'openai'],
            'queue'   => ['redis_host' => 'redis.local'],
        ], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_update_overwrites_a_stored_key(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $this->store()->update(['general' => ['chunk_size' => 20]]);

        self::assertSame(['general' => ['chunk_size' => 20]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_update_replaces_a_list_whole(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10, 'last_import_columns' => ['post', 'page']],
        ];

        $this->store()->update(['general' => ['last_import_columns' => ['book']]]);

        self::assertSame(
            ['general' => ['chunk_size' => 10, 'last_import_columns' => ['book']]],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
        self::assertSame(['book'], $this->store()->lastImportColumns());
        $this->store()->update(['general' => ['last_import_columns' => []]]);
        self::assertSame([], $this->store()->lastImportColumns());
    }

    public function test_last_import_columns_reads_only_post_type_names(): void
    {
        self::assertSame([], $this->store()->lastImportColumns(), 'none by default');
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['last_import_columns' => ['post', 7, ['page'], 'Bad Type', 'post', 'page']],
        ];
        self::assertSame(['post', 'page'], $this->store()->lastImportColumns());
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['last_import_columns' => 'post']];
        self::assertSame([], $this->store()->lastImportColumns());
    }

    public function test_update_keeps_a_non_array_sibling(): void
    {
        // The predecessor plugin keeps a scalar version marker beside its sections.
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'version' => 3,
        ];

        $this->store()->update(['queue' => ['redis_host' => 'redis.local']]);

        self::assertSame([
            'general' => ['chunk_size' => 10],
            'version' => 3,
            'queue'   => ['redis_host' => 'redis.local'],
        ], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_reset_deletes_the_option(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $this->store()->reset();

        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
        self::assertSame(50, $this->store()->chunkSize());
    }

    public function test_a_section_that_is_not_an_array_is_ignored(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => 'oops'];

        self::assertSame(50, $this->store()->chunkSize());
    }

    public function test_an_option_that_is_not_an_array_is_ignored(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = 'oops';

        self::assertSame((new SettingsSchema())->defaults(), $this->store()->all());
    }

    public function test_a_defined_constant_wins_and_is_reported_locked(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_host' => 'stored.local']];
        $store = $this->store(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']);

        self::assertSame('wpconfig.local', $store->all()['queue']['redis_host']);
        self::assertSame(['queue.redis_host'], $store->locked());
        self::assertSame('wpconfig.local', $store->redis()['host']);
    }

    public function test_nothing_is_locked_without_constants(): void
    {
        self::assertSame([], $this->store()->locked());
    }

    public function test_secrets_set_reflects_stored_and_constant_values(): void
    {
        self::assertSame(['queue.redis_password' => false], $this->store()->secretsSet());

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_password' => 'hunter2']];
        self::assertSame(['queue.redis_password' => true], $this->store()->secretsSet());

        $GLOBALS['wp_test_options'] = [];
        self::assertSame(
            ['queue.redis_password' => true],
            $this->store(['FLUXIMPORTER_REDIS_PASSWORD' => 'from-config'])->secretsSet(),
        );
    }

    public function test_typed_getters(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general'        => ['chunk_size' => 2],
            'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ];
        $store = $this->store();

        self::assertSame(2, $store->chunkSize());
        self::assertSame(['host' => 'redis.local', 'port' => 6380, 'password' => 'pw'], $store->redis());
    }

    public function test_chunk_size_never_drops_below_one(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 0]];

        self::assertSame(1, $this->store()->chunkSize());
    }

    public function test_redis_port_constant_is_cast_to_int(): void
    {
        self::assertSame(6380, $this->store(['FLUXIMPORTER_REDIS_PORT' => '6380'])->redis()['port']);
    }

    public function test_a_constant_is_cast_to_the_field_type(): void
    {
        // A wp-config constant is whatever the site wrote there; all() is the typed read.
        $all = $this->store(['FLUXIMPORTER_REDIS_PORT' => '6380'])->all();

        self::assertSame(6380, $all['queue']['redis_port']);
    }

    public function test_all_never_returns_sections_the_schema_does_not_declare(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'legacy'  => ['flag' => 1],
        ];

        $all = $this->store()->all();

        self::assertArrayNotHasKey('legacy', $all);
        self::assertSame(['general', 'queue', 'ai', 'agent'], array_keys($all));
        self::assertSame(10, $all['general']['chunk_size']);
    }

    public function test_all_ignores_undeclared_keys_inside_a_declared_section(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10, 'legacy' => 'x'],
        ];

        self::assertSame(['chunk_size' => 10, 'last_import_columns' => []], $this->store()->all()['general']);
    }

    public function test_reset_keeps_sections_the_schema_does_not_declare(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'queue'   => ['redis_password' => 'pw'],
            'legacy'  => ['provider' => 'openai'],
        ];

        $this->store()->reset();

        self::assertSame(['legacy' => ['provider' => 'openai']], $GLOBALS['wp_test_options']['flux_importer_settings']);
        self::assertSame(50, $this->store()->chunkSize());
        self::assertSame(['queue.redis_password' => false], $this->store()->secretsSet());
    }

    public function test_reset_keeps_undeclared_keys_inside_a_declared_section(): void
    {
        // The predecessor writes its own UI defaults into general; reset is key-level,
        // so only the keys this schema declares go.
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10, 'ui_density' => 'compact'],
            'legacy'  => ['provider' => 'openai'],
            'version' => 3,
        ];

        $this->store()->reset();

        self::assertSame([
            'general' => ['ui_density' => 'compact'],
            'legacy'  => ['provider' => 'openai'],
            'version' => 3,
        ], $GLOBALS['wp_test_options']['flux_importer_settings']);
        self::assertSame(50, $this->store()->chunkSize());
    }

    public function test_reset_removes_a_corrupt_declared_section(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => 'oops',
            'legacy'  => ['provider' => 'openai'],
        ];

        $this->store()->reset();

        self::assertSame(['legacy' => ['provider' => 'openai']], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_ai_getter_reads_only_the_instructions(): void
    {
        self::assertSame(['instructions' => ''], $this->store()->ai());

        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'anthropic', 'api_key' => 'sk-ant', 'instructions' => 'Prefer SKU.'],
        ];
        self::assertSame(['instructions' => 'Prefer SKU.'], $this->store()->ai());
        self::assertStringNotContainsString('sk-ant', (string) json_encode($this->store()->all()));
    }

    public function test_the_retired_ai_provider_key_and_model_are_forgotten(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai'     => ['provider' => 'openai', 'api_key' => 'sk-old', 'model' => 'gpt-x', 'instructions' => 'Keep'],
            'legacy' => ['provider' => 'openai'],
        ];

        $this->store()->forgetRetired();

        self::assertSame(
            ['ai' => ['instructions' => 'Keep'], 'legacy' => ['provider' => 'openai']],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
    }

    public function test_reset_removes_the_retired_ai_keys_too(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-old', 'model' => 'gpt-x'],
        ];

        $this->store()->reset();

        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
    }
}
