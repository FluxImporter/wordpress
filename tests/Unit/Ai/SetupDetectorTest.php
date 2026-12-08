<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiSampleException;
use FluxImporter\Ai\SetupDetector;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class SetupDetectorTest extends TestCase
{
    private FakeAiClient $client;
    private SetupDetector $detector;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'label' => 'Posts', 'public' => true, 'hierarchical' => false],
            ['name' => 'product', 'label' => 'Products', 'public' => true, 'hierarchical' => false],
            ['name' => 'secret_type', 'label' => 'Secret Type', 'public' => false, 'hierarchical' => false],
        ];
        $GLOBALS['wp_test_taxonomies'] = [
            [
                'name'         => 'category',
                'label'        => 'Categories',
                'public'       => true,
                'hierarchical' => true,
                'object_type'  => ['post'],
            ],
        ];
        $this->client   = new FakeAiClient();
        $this->detector = new SetupDetector(new DestinationFields());
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function answer(array $answer): void
    {
        $this->client->answers = [(string) json_encode($answer)];
    }

    private function detect(bool $recordPathIsSet = false): array
    {
        return $this->detector->detect(
            $this->client,
            [['sku' => 'A1', 'name' => 'Lamp']],
            ['name', 'sku'],
            ['name', 'sku'],
            $recordPathIsSet,
            '',
        );
    }

    public function test_a_clean_answer_survives_whole(): void
    {
        $this->answer([
            'entity_type'   => 'post',
            'post_type'     => 'product',
            'taxonomy'      => '',
            'record_path'   => 'products',
            'unique_fields' => ['sku'],
            'confidence'    => 0.8,
            'reasoning'     => 'Each record has a sku.',
        ]);

        $out = $this->detect();

        self::assertSame('post', $out['entity_type']);
        self::assertSame('product', $out['post_type']);
        self::assertSame(['sku'], $out['unique_fields']);
        self::assertSame('products', $out['record_path']);
        self::assertSame([], $out['dropped']);
    }

    public function test_the_route_s_deadline_bounds_the_provider_wait(): void
    {
        $this->answer(['entity_type' => 'post', 'post_type' => 'product', 'unique_fields' => ['sku']]);

        $this->detector->detect(
            $this->client,
            [['sku' => 'A1', 'name' => 'Lamp']],
            ['name', 'sku'],
            ['name', 'sku'],
            false,
            '',
            microtime(true) + 50,
        );

        $timeout = $this->client->calls[0]['timeout'];
        self::assertIsInt($timeout);
        self::assertGreaterThanOrEqual(48, $timeout);
        self::assertLessThanOrEqual(50, $timeout);
    }

    public function test_the_prompt_names_every_public_post_type_and_taxonomy(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detect();

        $system = $this->client->calls[0]['system'];
        self::assertStringContainsString('product', $system);
        self::assertStringContainsString('Products', $system);
        self::assertStringContainsString('category', $system);
        self::assertStringNotContainsString('secret_type', $system, 'a non-public post type is never named');
        self::assertStringNotContainsString('Secret Type', $system, 'a non-public post type is never named');
    }

    public function test_the_prompt_carries_the_record_values(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect(
            $this->client,
            [['sku' => 'A1']],
            ['sku'],
            ['sku'],
            false,
            '',
        );

        // Pinned exactly: detect() only ever has records, two field lists derived from them and the
        // owner's instructions to build a message from, so a message that is exactly this derivable
        // string cannot carry anything else, including a source config no test could otherwise prove
        // was never in scope.
        self::assertSame(
            "Source fields:\n- sku\n\nSample records (JSON):\n[{\"sku\":\"A1\"}]",
            $this->client->calls[0]['user'],
        );
    }

    public function test_an_unknown_post_type_is_dropped_with_a_reason(): void
    {
        $this->answer(['entity_type' => 'post', 'post_type' => 'not_a_type']);

        $out = $this->detect();

        self::assertSame('', $out['post_type']);
        self::assertSame(
            [['field' => 'post_type', 'value' => 'not_a_type', 'reason' => 'unknown_post_type']],
            $out['dropped'],
        );
    }

    public function test_a_post_type_alongside_a_term_entity_is_dropped(): void
    {
        $this->answer(['entity_type' => 'term', 'post_type' => 'product', 'taxonomy' => 'category']);

        $out = $this->detect();

        self::assertSame('', $out['post_type']);
        self::assertSame('category', $out['taxonomy']);
        self::assertContains('post_type', array_column($out['dropped'], 'field'));
    }

    public function test_an_unknown_taxonomy_is_dropped(): void
    {
        $this->answer(['entity_type' => 'term', 'taxonomy' => 'nope']);

        $out = $this->detect();

        self::assertSame('', $out['taxonomy']);
        self::assertContains('unknown_taxonomy', array_column($out['dropped'], 'reason'));
    }

    public function test_a_unique_field_outside_the_sample_is_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'unique_fields' => ['sku', 'invented']]);

        $out = $this->detect();

        self::assertSame(['sku'], $out['unique_fields']);
        self::assertContains('unknown_source', array_column($out['dropped'], 'reason'));
    }

    public function test_a_duplicate_unique_field_is_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'unique_fields' => ['sku', 'sku']]);

        $out = $this->detect();

        self::assertSame(['sku'], $out['unique_fields']);
        self::assertContains('duplicate_source', array_column($out['dropped'], 'reason'));
    }

    public function test_an_unknown_entity_type_voids_the_answer(): void
    {
        $this->answer(['entity_type' => 'widget', 'post_type' => 'product']);

        $this->expectException(AiBadResponseException::class);
        $this->detect();
    }

    public function test_a_non_string_record_path_is_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'record_path' => ['nope']]);

        $out = $this->detect();

        self::assertSame('', $out['record_path']);
        self::assertContains('invalid_record_path', array_column($out['dropped'], 'reason'));
    }

    public function test_confidence_is_clamped(): void
    {
        $this->answer(['entity_type' => 'post', 'confidence' => 4.2]);

        self::assertSame(1.0, $this->detect()['confidence']);
    }

    public function test_the_sample_is_capped_and_stays_valid_utf8(): void
    {
        $wide = [];
        for ($i = 0; $i < 400; $i++) {
            $wide['field_' . $i] = str_repeat('é', 150);
        }
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [$wide], array_keys($wide), array_keys($wide), false, '');

        $user = $this->client->calls[0]['user'];
        self::assertLessThanOrEqual(SetupDetector::MAX_SAMPLE_CHARS, strlen($user));
        self::assertStringEndsWith("\n…(sample truncated)", $user, 'a cut sample must say so');
        self::assertTrue(mb_check_encoding($user, 'UTF-8'));
    }

    public function test_a_single_record_too_large_to_reduce_still_carries_the_truncation_marker(): void
    {
        // A single record the record-popping loop cannot shrink further, sized so wp_json_encode() lands
        // exactly at the cap before any cut — this is the case round 2's backstop silently ate the marker
        // from, because the assembled message overshot MAX_SAMPLE_CHARS by only the marker's own length.
        $record = [];
        for ($i = 0; $i < 40; $i++) {
            $record['field_' . $i] = str_repeat('x', 190);
        }
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [$record], array_keys($record), array_keys($record), false, '');

        $user = $this->client->calls[0]['user'];
        self::assertStringEndsWith("\n…(sample truncated)", $user);
        self::assertLessThanOrEqual(SetupDetector::MAX_SAMPLE_CHARS, strlen($user));
    }

    public function test_an_untruncated_sample_carries_no_truncation_marker(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], false, '');

        self::assertStringNotContainsString('sample truncated', $this->client->calls[0]['user']);
    }

    public function test_the_field_list_never_crowds_out_every_record(): void
    {
        $wide = [];
        for ($i = 0; $i < 400; $i++) {
            $wide['field_' . $i] = str_repeat('é', 150);
        }
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [$wide], array_keys($wide), array_keys($wide), false, '');

        $user = $this->client->calls[0]['user'];
        self::assertStringContainsString('Sample records (JSON):', $user, 'the field list must not eat the label');
        // wp_json_encode() escapes non-ASCII as \uXXXX, so this literal (five repeats of that escape,
        // written so PHP does not itself interpret it) is the JSON form of a real "é" run — it can only
        // come from record data, never from the field-name list above it.
        self::assertStringContainsString(
            str_repeat('\\u00e9', 5),
            $user,
            'at least a slice of real data must survive',
        );
    }

    public function test_an_oversized_single_field_path_still_leaves_room_for_the_sample(): void
    {
        $huge = str_repeat('a', 5000);
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [['sku' => 'A1']], [$huge], [$huge], false, '');

        $user = $this->client->calls[0]['user'];
        // The constant itself, not the constant plus a marker: the marker's room is reserved out
        // of the budget from the start, so the assembled message satisfies the tighter bound.
        self::assertLessThanOrEqual(SetupDetector::MAX_SAMPLE_CHARS, strlen($user));
        self::assertStringContainsString('Sample records (JSON):', $user);
        self::assertStringContainsString('A1', $user);
    }

    public function test_an_oversized_single_field_path_never_appears_partially(): void
    {
        $huge = str_repeat('a', 5000);
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [['sku' => 'A1']], [$huge], [$huge], false, '');

        $user = $this->client->calls[0]['user'];
        self::assertStringContainsString('…(+1 more fields)', $user);
        self::assertStringNotContainsString($huge, $user);
        self::assertStringNotContainsString(substr($huge, 0, 50), $user, 'not even a partial slice of the name');
    }

    public function test_a_list_valued_unique_field_is_dropped_as_non_scalar(): void
    {
        $this->answer(['entity_type' => 'post', 'unique_fields' => ['tags', 'sku']]);

        $out = $this->detector->detect(
            $this->client,
            [['sku' => 'A1', 'tags' => ['x', 'y']]],
            ['sku', 'tags'],
            ['sku'],
            false,
            '',
        );

        self::assertSame(['sku'], $out['unique_fields'], 'the scalar sibling still lands');
        self::assertSame(
            [['field' => 'unique_fields', 'value' => 'tags', 'reason' => 'non_scalar_source']],
            $out['dropped'],
        );
    }

    public function test_the_prompt_still_offers_a_non_scalar_path_as_a_source_field(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect(
            $this->client,
            [['sku' => 'A1', 'tags' => ['x', 'y']]],
            ['sku', 'tags'],
            ['sku'],
            false,
            '',
        );

        // Only the identity candidates narrow: "tags" is still a legitimate field to map from.
        self::assertStringContainsString('- tags', $this->client->calls[0]['user']);
    }

    public function test_a_configured_record_path_removes_the_record_path_instruction(): void
    {
        $instruction = 'is the dot path to where the records live inside the response payload';
        $this->client->answers = [
            (string) json_encode(['entity_type' => 'post']),
            (string) json_encode(['entity_type' => 'post']),
        ];

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], false, '');
        self::assertStringContainsString(
            $instruction,
            $this->client->calls[0]['system'],
            'control: with no path configured the model is still asked for one',
        );

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], true, '');
        self::assertStringNotContainsString($instruction, $this->client->calls[1]['system']);
    }

    public function test_a_proposed_record_path_is_dropped_when_the_source_already_has_one(): void
    {
        $this->answer(['entity_type' => 'post', 'record_path' => 'products']);

        $out = $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], true, '');

        self::assertSame('', $out['record_path']);
        self::assertSame(
            [['field' => 'record_path', 'value' => 'products', 'reason' => 'path_already_set']],
            $out['dropped'],
        );
    }

    public function test_an_unanswered_record_path_is_not_reported_as_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'record_path' => '']);

        $out = $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], true, '');

        self::assertSame([], $out['dropped']);
    }

    public function test_an_empty_field_list_takes_the_unique_field_instruction_with_it(): void
    {
        $instruction = 'must be chosen from the source fields listed in the message';
        $this->client->answers = [
            (string) json_encode(['entity_type' => 'post']),
            (string) json_encode(['entity_type' => 'post']),
        ];

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], false, '');
        self::assertStringContainsString(
            $instruction,
            $this->client->calls[0]['system'],
            'control: with a field list the model is still told to choose from it',
        );

        // A record whose every key holds a dot yields no paths at all, so there is no
        // list to choose from and everything the model invented would be dropped.
        $this->detector->detect($this->client, [['a.b' => 'only dotted keys']], [], [], false, '');
        self::assertStringNotContainsString($instruction, $this->client->calls[1]['system']);
        self::assertStringNotContainsString('Source fields:', $this->client->calls[1]['user']);
    }

    public function test_a_sample_that_cannot_be_encoded_is_refused_before_the_provider_is_asked(): void
    {
        $deep = 'x';
        for ($i = 0; $i < 600; $i++) {
            $deep = ['n' => $deep];
        }
        $this->answer(['entity_type' => 'post']);

        try {
            $this->detector->detect($this->client, [['deep' => $deep]], ['deep'], [], false, '');
            self::fail('an unencodable sample must not become an empty one');
        } catch (AiSampleException $e) {
            // wp_json_encode() returns false past the encoder's depth limit, and (string) false is "",
            // which used to leave the model a prompt with a sample label and no records at all.
            self::assertSame([], $this->client->calls, 'the provider is never asked');
        }
    }

    public function test_owner_instructions_are_appended_last(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], ['sku'], false, 'Prefer the product type.');

        self::assertStringContainsString('Prefer the product type.', $this->client->calls[0]['system']);
    }
}
