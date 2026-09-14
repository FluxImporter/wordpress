<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class FieldMappingSuggesterTest extends TestCase
{
    private const FIELDS = ['sku', 'name', 'body', 'price', 'category', 'tags[]'];

    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags', 'public' => true, 'object_type' => ['post']],
        ];
    }

    private function suggester(): FieldMappingSuggester
    {
        return new FieldMappingSuggester(new MappingTransforms(), new DestinationFields());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(int $count = 2): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['sku' => 'SKU-' . $i, 'name' => 'Product ' . $i, 'body' => '<p>Body</p>', 'price' => '9.99', 'category' => 'Garden', 'tags' => ['a', 'b']];
        }
        return $rows;
    }

    private function goodAnswer(): string
    {
        return json_encode([
            'title_source'     => 'name',
            'content_template' => '{{body}}',
            'mappings'         => [
                ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => 'trim'],
                ['source' => 'price', 'destination' => 'meta_price', 'transform' => null],
                ['source' => 'category', 'destination' => 'tax_category', 'transform' => null],
            ],
            'unique_fields'    => ['sku'],
            'confidence'       => 0.9,
            'reasoning'        => 'SKU identifies products.',
        ]);
    }

    public function test_prompt_carries_vocabulary_transforms_fields_sample_and_instructions(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];

        $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', "Never map prices.\nPrefer SKU.");

        $system = $client->calls[0]['system'];
        $user   = $client->calls[0]['user'];
        foreach (['post_title', 'post_content', 'post_name'] as $core) {
            self::assertStringContainsString($core, $system);
        }
        self::assertStringContainsString('post_date', $system);
        self::assertStringContainsString('meta_', $system);
        self::assertStringContainsString('tax_category', $system);
        self::assertStringContainsString('tax_post_tag', $system);
        self::assertStringContainsString('to_bool', $system);
        self::assertStringContainsString('strip_tags', $system);
        self::assertStringContainsString(
            '"transform" is one of: trim, lowercase, uppercase, strip_tags, absint, intval, to_bool, or null',
            $system
        );
        self::assertStringNotContainsString(
            'number, boolean',
            $system,
            'the product spec\'s guessed transform list is not offered'
        );
        self::assertStringContainsString("Never map prices.\nPrefer SKU.", $system);
        self::assertStringContainsString('"title_source"', $system);
        self::assertStringContainsString('tags[]', $user);
        self::assertStringContainsString('SKU-1', $user);
        self::assertStringContainsString('Product 2', $user);
    }

    public function test_a_good_answer_passes_through(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertSame('name', $result['title_source']);
        self::assertSame('{{body}}', $result['content_template']);
        self::assertSame([
            ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => 'trim'],
            ['source' => 'price', 'destination' => 'meta_price', 'transform' => ''],
            ['source' => 'category', 'destination' => 'tax_category', 'transform' => ''],
        ], $result['mappings']);
        self::assertSame(['sku'], $result['unique_fields']);
        self::assertSame(0.9, $result['confidence']);
        self::assertSame('SKU identifies products.', $result['reasoning']);
        self::assertSame([], $result['dropped']);
    }

    public function test_invented_keys_unknown_sources_and_transforms_are_dropped_with_reasons(): void
    {
        $client = new FakeAiClient();
        $client->answers = [json_encode([
            'title_source'     => 'headline',
            'content_template' => '',
            'mappings'         => [
                ['source' => 'name', 'destination' => 'post_titles', 'transform' => null],
                ['source' => 'vendor', 'destination' => 'meta_vendor', 'transform' => null],
                ['source' => 'price', 'destination' => 'meta_price', 'transform' => 'number'],
                ['source' => 'category', 'destination' => 'tax_brand', 'transform' => null],
                ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => null],
                ['source' => 'sku', 'destination' => 'meta_code', 'transform' => null],
                'not an object',
            ],
            'unique_fields'    => ['sku', 'uuid'],
            'confidence'       => 7,
            'reasoning'        => ['not', 'a', 'string'],
        ])];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertSame('', $result['title_source'], 'an unknown title source is dropped');
        self::assertSame([['source' => 'sku', 'destination' => 'meta_sku', 'transform' => '']], $result['mappings']);
        self::assertSame(['sku'], $result['unique_fields']);
        self::assertSame(1.0, $result['confidence'], 'confidence is clamped');
        self::assertSame('', $result['reasoning']);
        self::assertSame([
            ['source' => 'name', 'destination' => 'post_titles', 'transform' => '', 'reason' => 'unknown_destination'],
            ['source' => 'vendor', 'destination' => 'meta_vendor', 'transform' => '', 'reason' => 'unknown_source'],
            ['source' => 'price', 'destination' => 'meta_price', 'transform' => 'number', 'reason' => 'unknown_transform'],
            ['source' => 'category', 'destination' => 'tax_brand', 'transform' => '', 'reason' => 'unknown_destination'],
            ['source' => 'sku', 'destination' => 'meta_code', 'transform' => '', 'reason' => 'duplicate_source'],
        ], $result['dropped']);
    }

    public function test_a_meta_destination_with_a_trailing_newline_is_dropped(): void
    {
        $client = new FakeAiClient();
        $client->answers = [json_encode([
            'title_source' => '', 'content_template' => '',
            'mappings' => [
                ['source' => 'sku', 'destination' => "meta_sku\n", 'transform' => null],
            ],
            'unique_fields' => [], 'confidence' => 0.5, 'reasoning' => '',
        ])];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertSame([], $result['mappings']);
        self::assertSame([
            ['source' => 'sku', 'destination' => "meta_sku\n", 'transform' => '', 'reason' => 'unknown_destination'],
        ], $result['dropped']);
    }

    public function test_term_and_user_entities_get_their_own_vocabulary(): void
    {
        $client = new FakeAiClient();
        $client->answers = [json_encode([
            'title_source' => 'name', 'content_template' => '',
            'mappings' => [
                ['source' => 'name', 'destination' => 'term_name', 'transform' => null],
                ['source' => 'category', 'destination' => 'tax_category', 'transform' => null],
            ],
            'unique_fields' => ['sku'], 'confidence' => 0.5, 'reasoning' => 'r',
        ])];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'term', '', 'category', '');

        self::assertStringContainsString('term_name', $client->calls[0]['system']);
        self::assertStringNotContainsString('tax_category', $client->calls[0]['system']);
        self::assertSame([['source' => 'name', 'destination' => 'term_name', 'transform' => '']], $result['mappings']);
        self::assertSame('unknown_destination', $result['dropped'][0]['reason']);
    }

    public function test_sample_is_truncated(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $records = $this->records(30);
        $records[0]['body'] = str_repeat('x', 1000);

        $this->suggester()->suggest($client, $records, self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringContainsString('SKU-10', $user);
        self::assertStringNotContainsString('SKU-11', $user, 'at most 10 records');
        self::assertStringNotContainsString(str_repeat('x', 201), $user, 'values are cut at 200 characters');
        self::assertLessThan(FieldMappingSuggester::MAX_SAMPLE_CHARS + 2000, strlen($user));
        self::assertStringNotContainsString('(sample truncated)', $user, 'dropping records was already enough');
    }

    public function test_a_single_oversized_record_is_capped_to_the_sample_limit(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $record = [];
        for ($i = 1; $i <= 500; $i++) {
            $record['field_' . $i] = str_repeat('x', 400);
        }

        $this->suggester()->suggest($client, [$record], self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertLessThanOrEqual(FieldMappingSuggester::MAX_SAMPLE_CHARS + 300, strlen($user));
        self::assertStringContainsString('(sample truncated)', $user);
    }

    public function test_a_single_oversized_multibyte_record_is_cut_on_a_character_boundary(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $record = [];
        for ($i = 1; $i <= 500; $i++) {
            $record['field_' . $i] = str_repeat('日', 8000);
        }

        $this->suggester()->suggest($client, [$record], self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertTrue(mb_check_encoding($user, 'UTF-8'), 'the cut must not split a multi-byte character');
        self::assertStringEndsWith("\n…(sample truncated)", $user);
    }

    /**
     * MAX_SAMPLE_CHARS used to cap the encoded JSON only, while the "Source fields:"
     * prefix ran unbounded — and AiEndpoint admits up to 500 fields of 200 characters,
     * so a wide Step 5 source sent a prompt many times the size the constant implied.
     */
    public function test_a_wide_field_list_cannot_push_the_whole_message_past_the_cap(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $fields = [];
        for ($i = 0; $i < 500; $i++) {
            $fields[] = str_repeat('f', 190) . $i;
        }

        $this->suggester()->suggest($client, $this->records(), $fields, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertLessThanOrEqual(FieldMappingSuggester::MAX_SAMPLE_CHARS, strlen($user));
        self::assertTrue(mb_check_encoding($user, 'UTF-8'));
    }

    public function test_a_wide_field_list_still_leaves_real_record_data_in_the_prompt(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $fields = [];
        for ($i = 0; $i < 500; $i++) {
            $fields[] = str_repeat('f', 190) . $i;
        }

        $this->suggester()->suggest($client, $this->records(), $fields, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringContainsString('Sample records (JSON):', $user, 'the field list must not eat the label');
        self::assertStringContainsString('SKU-1', $user, 'at least a slice of real data must survive');
    }

    public function test_a_truncated_field_list_says_how_many_were_left_out(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $huge = str_repeat('a', 20000);

        $this->suggester()->suggest($client, $this->records(1), [$huge], 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringContainsString('…(+1 more fields)', $user);
        self::assertStringNotContainsString(substr($huge, 0, 50), $user, 'not even a partial slice of the name');
        self::assertStringContainsString('SKU-1', $user, 'the sample still has room');
        self::assertLessThanOrEqual(FieldMappingSuggester::MAX_SAMPLE_CHARS, strlen($user));
    }

    public function test_an_untruncated_field_list_carries_no_more_fields_marker(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];

        $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringNotContainsString('more fields', $user);
        foreach (self::FIELDS as $field) {
            self::assertStringContainsString($field, $user);
        }
    }

    /**
     * The case a naive port gets wrong: with the marker appended only after a cut
     * decided against the full budget, the assembled message overshoots by exactly the
     * marker's length and the final backstop trims the marker itself off the end,
     * leaving a truncated sample with no sign that anything was cut.
     */
    public function test_a_single_record_too_large_to_reduce_still_carries_the_truncation_marker(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $record = [];
        for ($i = 0; $i < 80; $i++) {
            $record['field_' . $i] = str_repeat('x', 190);
        }

        $this->suggester()->suggest($client, [$record], self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringEndsWith("\n…(sample truncated)", $user);
        self::assertLessThanOrEqual(FieldMappingSuggester::MAX_SAMPLE_CHARS, strlen($user));
    }

    public function test_a_prose_first_answer_is_re_asked_once(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['Happy to help! Here is my thinking...', $this->goodAnswer()];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertCount(2, $client->calls);
        self::assertSame('name', $result['title_source']);
    }
}
