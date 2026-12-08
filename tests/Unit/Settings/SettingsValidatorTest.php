<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use PHPUnit\Framework\TestCase;

final class SettingsValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function validator(?array $constants = null): SettingsValidator
    {
        $schema = new SettingsSchema();
        return new SettingsValidator($schema, new SettingsStore($schema, $constants));
    }

    public function test_a_valid_patch_has_no_errors(): void
    {
        self::assertSame([], $this->validator()->validate([
            'general'        => ['chunk_size' => 25],
            'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ]));
    }

    public function test_a_list_of_post_types(): void
    {
        $validator = $this->validator();
        self::assertSame([], $validator->validate(['general' => ['last_import_columns' => []]]));
        self::assertSame([], $validator->validate(['general' => ['last_import_columns' => ['post', 'my-type_2']]]));
        foreach ([
            'post',
            [7],
            ['Post'],
            ['has space'],
            [str_repeat('a', 21)],
            [''],
            ['post' => 'post'],
        ] as $invalid) {
            self::assertSame(
                ['general.last_import_columns' => 'invalid'],
                $validator->validate(['general' => ['last_import_columns' => $invalid]]),
                var_export($invalid, true),
            );
        }
        self::assertSame(
            ['general.last_import_columns' => 'range'],
            $validator->validate(['general' => ['last_import_columns' => array_fill(0, 101, 'post')]]),
        );
        self::assertSame(
            ['general' => ['last_import_columns' => ['post', 'page']]],
            $validator->coerce(['general' => ['last_import_columns' => ['post', 'page', 'post']]]),
        );
    }

    public function test_an_empty_patch_is_valid(): void
    {
        self::assertSame([], $this->validator()->validate([]));
    }

    public function test_unknown_key_and_unknown_section(): void
    {
        self::assertSame(
            ['general.nope' => 'unknown', 'legacy.provider' => 'unknown'],
            $this->validator()->validate(['general' => ['nope' => 1], 'legacy' => ['provider' => 'x']]),
        );
    }

    public function test_a_section_that_is_not_an_array_is_invalid(): void
    {
        self::assertSame(['general' => 'invalid'], $this->validator()->validate(['general' => 5]));
    }

    public function test_a_locked_key_is_refused(): void
    {
        $validator = $this->validator(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']);

        self::assertSame(
            ['queue.redis_host' => 'locked'],
            $validator->validate(['queue' => ['redis_host' => 'other', 'redis_port' => 6379]]),
        );
    }

    public function test_int_accepts_digit_strings_and_rejects_the_rest(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['general' => ['chunk_size' => '25']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '2.5']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '-5']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => 2.5]]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => null]]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => true]]));
    }

    public function test_int_range(): void
    {
        $validator = $this->validator();

        self::assertSame(['general.chunk_size' => 'range'], $validator->validate(['general' => ['chunk_size' => 0]]));
        self::assertSame(['general.chunk_size' => 'range'], $validator->validate(['general' => ['chunk_size' => 1001]]));
        self::assertSame(['queue.redis_port' => 'range'], $validator->validate(['queue' => ['redis_port' => 70000]]));
        self::assertSame([], $validator->validate(['general' => ['chunk_size' => 1000]]));
        self::assertSame([], $validator->validate(['general' => ['chunk_size' => '1']]));
    }

    public function test_the_retired_reconciliation_switch_is_unknown(): void
    {
        // Reconciliation went with the importer runs (spec S14).
        self::assertSame(
            ['reconciliation.enabled' => 'unknown'],
            $this->validator()->validate(['reconciliation' => ['enabled' => true]]),
        );
    }

    public function test_string_type_and_length(): void
    {
        $validator = $this->validator();

        self::assertSame(['queue.redis_host' => 'invalid'], $validator->validate(['queue' => ['redis_host' => 123]]));
        self::assertSame(['queue.redis_host' => 'range'], $validator->validate(['queue' => ['redis_host' => str_repeat('h', 256)]]));
        self::assertSame([], $validator->validate(['queue' => ['redis_host' => str_repeat('h', 255)]]));
        self::assertSame([], $validator->validate(['queue' => ['redis_host' => '']]));

        // The option is autoloaded, so a secret is capped like every other string.
        self::assertSame(
            ['queue.redis_password' => 'range'],
            $validator->validate(['queue' => ['redis_password' => str_repeat('p', 256)]]),
        );
        self::assertSame([], $validator->validate(['queue' => ['redis_password' => str_repeat('p', 255)]]));
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        self::assertSame(
            ['general.chunk_size' => 'range', 'queue.redis_port' => 'invalid', 'queue.nope' => 'unknown'],
            $this->validator()->validate([
                'general' => ['chunk_size' => 0],
                'queue'   => ['redis_port' => 'abc', 'nope' => 1],
            ]),
        );
    }

    public function test_coerce_casts_and_sanitises_but_leaves_secrets_alone(): void
    {
        self::assertSame(
            [
                'general'        => ['chunk_size' => 25],
                'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => ' <b>raw</b> '],
            ],
            $this->validator()->coerce([
                'general'        => ['chunk_size' => '25'],
                'queue'          => [
                    'redis_host'     => ' <b>redis.local</b> ',
                    'redis_port'     => '6380',
                    'redis_password' => ' <b>raw</b> ',
                ],
            ]),
        );
    }

    public function test_coerce_drops_unknown_keys_and_non_array_sections(): void
    {
        self::assertSame(
            ['general' => ['chunk_size' => 2]],
            $this->validator()->coerce(['general' => ['chunk_size' => 2, 'nope' => 1], 'ai' => 'x']),
        );
    }

    public function test_enum_accepts_only_its_values(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['ai' => ['provider' => 'openai']]));
        self::assertSame([], $validator->validate(['ai' => ['provider' => '']]));
        self::assertSame(['ai.provider' => 'invalid'], $validator->validate(['ai' => ['provider' => 'gemini']]));
        self::assertSame(['ai.provider' => 'invalid'], $validator->validate(['ai' => ['provider' => 1]]));
    }

    public function test_text_keeps_newlines_and_strips_tags(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['ai' => ['instructions' => "Prefer SKU.\nNever map prices."]]));
        self::assertSame(
            ['ai' => ['instructions' => "Prefer SKU.\nNever map prices."]],
            $validator->coerce(['ai' => ['instructions' => " <b>Prefer SKU.</b>\nNever map prices. "]]),
        );
        self::assertSame(
            ['ai.instructions' => 'range'],
            $validator->validate(['ai' => ['instructions' => str_repeat('x', 4001)]]),
        );
    }

    public function test_the_ai_key_is_stored_verbatim(): void
    {
        self::assertSame(
            ['ai' => ['api_key' => ' sk-<x> ']],
            $this->validator()->coerce(['ai' => ['api_key' => ' sk-<x> ']]),
        );
    }
}
