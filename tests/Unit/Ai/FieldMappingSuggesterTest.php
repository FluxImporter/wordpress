<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\CoreAi;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\SuggestReply;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\FakeMappingProvider;
use FluxImporter\Tests\Support\FakePromptBuilder;
use FluxImporter\Tests\Support\MemoryCallLimit;
use PHPUnit\Framework\TestCase;

/**
 * Parity slice 13: the Map step's AI suggestions, with a fake provider. The same sample and reply give the mapping
 * EmDash gives (`SuggestParityTest` checks the payload and the reply rules on the shared cases).
 */
final class FieldMappingSuggesterTest extends TestCase
{
    private const KEYS = ['sku', 'name', 'body', 'published', 'stock', 'photo', 'handle', 'author', 'colour'];

    private const RECORDS = [
        [
            'sku' => 'A1', 'name' => 'Red shirt', 'body' => '<p>Soft</p>', 'published' => '03/04/2024', 'stock' => '3',
            'photo' => 'https://example.com/a.jpg', 'handle' => 'red-shirt', 'author' => 'Ann', 'colour' => 'red',
        ],
        [
            'sku' => 'A2', 'name' => 'Blue shirt', 'body' => '<p>Warm</p>', 'published' => '15/04/2024', 'stock' => '5',
            'photo' => 'https://example.com/b.jpg', 'handle' => 'blue-shirt', 'author' => 'Bo', 'colour' => 'blue',
        ],
    ];

    private MemoryCallLimit $limit;

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_ai_prompt']);
    }

    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        // WordPress's AI Client with a connected provider that can generate text.
        FakePromptBuilder::install(new FakePromptBuilder(true));
        $GLOBALS['wp_test_post_types'] = [['name' => 'post', 'label' => 'Posts', 'public' => true]];
        $this->limit = new MemoryCallLimit();
    }

    private function suggester(FakeMappingProvider $provider): FieldMappingSuggester
    {
        return new FieldMappingSuggester(
            new CoreAi(),
            $provider,
            $this->limit,
            new DestinationFields(),
        );
    }

    /**
     * @param  array<string, mixed> $draft
     * @param  list<string>         $custom
     * @return array<string, mixed>
     */
    private function suggest(
        FakeMappingProvider $provider,
        array $draft = [],
        array $custom = [],
        ?string $keyColumn = 'sku'
    ): array {
        return $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            $draft,
            $custom,
            $keyColumn,
            ['format' => 'csv', 'keys' => self::KEYS, 'records' => self::RECORDS],
        );
    }

    /**
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function item(string $field, ?string $from, array $extra = []): array
    {
        return $extra + [
            'field' => $field,
            'from' => $from,
            'confidence' => 'high',
            'rationale' => 'Fits.',
            'dateFormat' => null,
            'decimalComma' => null,
            'portableTextFormat' => null,
        ];
    }

    /**
     * The user message's payload, decoded.
     *
     * @return array<string, mixed>
     */
    private static function payload(FakeMappingProvider $provider): array
    {
        $user = (string) $provider->calls[0]['request']['user'];
        self::assertStringStartsWith("<import_data>\n", $user);
        self::assertStringEndsWith("\n</import_data>", $user);

        return (array) json_decode(substr($user, 14, -15), true);
    }

    public function test_answer_becomes_template_fields(): void
    {
        $provider = FakeMappingProvider::replying([
            'key' => 'sku',
            'slug' => 'handle',
            'fields' => [
                self::item('post_title', 'name'),
                self::item('post_content', 'body', ['confidence' => 'medium']),
                self::item('post_date', 'published', ['dateFormat' => 'dd/MM/yyyy']),
                self::item('menu_order', 'stock', ['confidence' => 'low']),
                self::item('post_thumbnail', 'photo'),
                self::item('post_excerpt', null),
            ],
        ]);

        $answer = $this->suggest($provider);

        self::assertSame('ai', $answer['method']);
        self::assertSame(['available' => true, 'provider' => 'wordpress', 'model' => 'claude-opus-5-5'], $answer['ai']);
        self::assertSame(
            [
                'fields' => [
                    'post_title' => ['type' => 'text', 'from' => 'name'],
                    'post_content' => ['type' => 'portableText', 'from' => 'body', 'format' => 'html'],
                    'post_date' => ['type' => 'date', 'from' => 'published', 'format' => 'dd/MM/yyyy'],
                    'menu_order' => ['type' => 'number', 'from' => 'stock'],
                    'post_thumbnail' => ['type' => 'image', 'from' => 'photo'],
                ],
                'key' => ['from' => 'sku'],
                'slug' => ['from' => 'handle'],
            ],
            $answer['template'],
        );
        self::assertSame(
            ['field' => 'post_content', 'from' => 'body', 'confidence' => 0.6, 'rationale' => 'Fits.',
                'origin' => 'ai', 'mapping' => 'portableText'],
            $answer['fields'][1],
        );
        self::assertSame(
            ['field' => 'post_excerpt', 'from' => null, 'confidence' => 0.9, 'rationale' => 'Fits.', 'origin' => 'ai'],
            $answer['fields'][5],
        );
        self::assertSame(['records' => 2, 'keys' => 9, 'fields' => 7, 'bytes' => $answer['sent']['bytes']], $answer['sent']);
        self::assertSame(1, $this->limit->taken);

        // The suggested mappings make a template the WordPress validator accepts as it stands.
        $template = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
        ] + $answer['template'];
        self::assertSame([], (new TemplateValidator(null, []))->validate($template));
    }

    public function test_unknown_targets_dropped(): void
    {
        $provider = FakeMappingProvider::replying([
            'key' => 'id',
            'slug' => null,
            'fields' => [
                self::item('post_title', 'name'),
                self::item('post_author', 'author'),
                self::item('post_parent', 'colour'),
                self::item('meta:invented', 'stock'),
                self::item('tax_category', 'colour'),
                self::item('role', 'author'),
                self::item('post_excerpt', 'nope'),
            ],
        ]);

        $answer = $this->suggest($provider);

        // The lookups are never sent, so the model can't be asked to fill them.
        $sent = array_column(self::payload($provider)['fields'], 'slug');
        self::assertSame(
            ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'menu_order', 'post_thumbnail'],
            $sent,
        );
        self::assertSame(['post_title' => ['type' => 'text', 'from' => 'name']], $answer['template']['fields']);
        self::assertSame(['post_title'], array_column($answer['fields'], 'field'));
        self::assertNull($answer['key']);
        self::assertContains(['code' => 'ai_unknown_field', 'count' => 5], $answer['warnings']);
        self::assertContains(['code' => 'ai_unknown_key', 'count' => 2], $answer['warnings']);
        self::assertContains(
            ['code' => 'reference_not_suggested', 'fields' => ['post_author', 'post_parent']],
            $answer['warnings'],
        );
    }

    public function test_prompt_matches_emdash_payload_shape(): void
    {
        $provider = FakeMappingProvider::replying(['key' => null, 'slug' => null, 'fields' => []]);

        $this->suggest($provider, [], ['meta:colour']);

        $request = $provider->calls[0]['request'];
        $shared = (array) json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/shared/ai-suggest-cases.json'),
            true,
        );
        self::assertSame($shared['system'], $request['system']);
        self::assertSame(SuggestReply::SYSTEM_PROMPT, $request['system']);
        self::assertSame(
            json_encode($shared['schema']),
            json_encode($request['schema']),
            'the reply schema is EmDash\'s, property for property and in its order',
        );
        self::assertSame(20000 + 600 * 8, $request['timeoutMs']);
        self::assertSame(['provider' => 'wordpress', 'model' => ''], $provider->calls[0]['ai'], 'no key, no model');

        $payload = self::payload($provider);
        self::assertSame(['collection', 'fields', 'source', 'records'], array_keys($payload));
        self::assertSame(['slug' => 'post', 'label' => 'Posts'], $payload['collection']);
        self::assertSame(
            ['slug' => 'post_title', 'label' => 'Title', 'type' => 'string', 'required' => true],
            $payload['fields'][0],
        );
        self::assertSame(
            ['slug' => 'meta:colour', 'label' => 'colour', 'type' => 'string', 'required' => false],
            $payload['fields'][7],
        );
        self::assertSame(['format' => 'csv', 'keys' => self::KEYS], $payload['source']);
        self::assertSame(self::RECORDS, $payload['records']);
        // `<` is sent as a JSON escape, never as markup that could close the data block.
        self::assertStringContainsString('\\u003cp\\u003eSoft\\u003c/p\\u003e', $request['user']);
    }

    public function test_offers_a_dotted_json_lines_key_as_a_backtick_expression(): void
    {
        // An API connector's record (Airtable `No. of units`): the sample names the key in backticks.
        $provider = FakeMappingProvider::replying([
            'key' => '`Record.id`',
            'slug' => null,
            'fields' => [self::item('menu_order', '`No. of units`'), self::item('post_title', 'meta.`a.b`')],
        ]);
        $records = [
            ['Record.id' => 'rec1', 'No. of units' => 3, 'meta' => ['a.b' => 'Lamp']],
            ['Record.id' => 'rec2', 'No. of units' => 5, 'meta' => ['a.b' => 'Clock']],
        ];

        $answer = $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            [],
            [],
            null,
            ['format' => 'jsonl', 'keys' => ['`Record.id`', '`No. of units`', 'meta.`a.b`'], 'records' => $records],
        );

        // The values were read for the value checks and sent with the keys as the sample names them.
        self::assertSame([
            ['`Record.id`' => 'rec1', '`No. of units`' => '3', 'meta.`a.b`' => 'Lamp'],
            ['`Record.id`' => 'rec2', '`No. of units`' => '5', 'meta.`a.b`' => 'Clock'],
        ], self::payload($provider)['records']);
        self::assertSame('ai', $answer['method']);
        self::assertSame(['expr' => '`Record.id`'], $answer['template']['key']);
        self::assertSame(['type' => 'number', 'expr' => '`No. of units`'], $answer['template']['fields']['menu_order']);
        self::assertSame(['type' => 'text', 'expr' => 'meta.`a.b`'], $answer['template']['fields']['post_title']);
        self::assertSame('`No. of units`', $answer['fields'][0]['from']);
    }

    public function test_html_keys_get_format_html_with_images_imported(): void
    {
        // Notion's page content (`suggest.html`, connectors.md §2.8): HTML, with its images imported.
        $provider = FakeMappingProvider::replying([
            'key' => '_id',
            'slug' => null,
            'fields' => [
                self::item('post_title', 'Name'),
                self::item('post_content', '_content', ['portableTextFormat' => 'markdown']),
                self::item('post_excerpt', 'Summary'),
            ],
        ]);
        $records = [
            ['_id' => 'p1', 'Name' => 'Lamp', '_content' => 'A *soft* light', 'Summary' => '<p>Soft</p>'],
            ['_id' => 'p2', 'Name' => 'Clock', '_content' => '<p>Ticks</p>', 'Summary' => '<p>Loud</p>'],
        ];

        $answer = $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            [],
            [],
            null,
            ['format' => 'jsonl', 'keys' => ['_id', 'Name', '_content', 'Summary'], 'records' => $records],
            ['_content', 'Summary'],
        );

        self::assertSame([
            'post_title' => ['type' => 'text', 'from' => 'Name'],
            'post_content' => [
                'type' => 'portableText',
                'from' => '_content',
                'format' => 'html',
                'images' => 'import',
                'imageErrors' => 'drop',
            ],
            // Not a Portable Text mapping, so no HTML options.
            'post_excerpt' => ['type' => 'text', 'from' => 'Summary'],
        ], $answer['template']['fields']);
        $template = [
            'version' => 1,
            'source' => ['format' => 'jsonl'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
        ] + $answer['template'];
        self::assertSame([], (new TemplateValidator(null, []))->validate($template));

        // Without the hint, the reply's own format stands.
        $provider = FakeMappingProvider::replying([
            'key' => null,
            'slug' => null,
            'fields' => [self::item('post_content', '_content', ['portableTextFormat' => 'markdown'])],
        ]);
        $answer = $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            [],
            [],
            null,
            ['format' => 'jsonl', 'keys' => ['_id', 'Name', '_content', 'Summary'], 'records' => $records],
        );
        self::assertSame(
            ['type' => 'portableText', 'from' => '_content', 'format' => 'markdown'],
            $answer['template']['fields']['post_content'],
        );
    }

    public function test_a_kept_expression_mapping_keeps_its_key_out_of_the_request(): void
    {
        $provider = FakeMappingProvider::replying(['key' => null, 'slug' => null, 'fields' => []]);

        $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            ['fields' => [
                'post_title' => ['type' => 'text', 'expr' => '`Item.name`'],
                // A hand-written expression is no key, even with a backtick.
                'post_excerpt' => ['type' => 'text', 'expr' => '$string(`No. of units`)'],
            ]],
            [],
            null,
            [
                'format' => 'jsonl',
                'keys' => ['`Item.name`', '`No. of units`'],
                'records' => [['Item.name' => 'Lamp', 'No. of units' => 3]],
            ],
        );

        self::assertSame(['`No. of units`'], self::payload($provider)['source']['keys']);
    }

    public function test_a_csv_header_with_a_backtick_is_mapped_with_from(): void
    {
        // CSV and XLSX headers are column names as typed: a backtick in one quotes nothing.
        $provider = FakeMappingProvider::replying([
            'key' => 'Customer`s id',
            'slug' => null,
            'fields' => [self::item('post_title', '`Title`.v1')],
        ]);

        $answer = $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            ['fields' => ['post_excerpt' => ['type' => 'text', 'expr' => '`Title`.v1']]],
            [],
            null,
            [
                'format' => 'csv',
                'keys' => ['Customer`s id', '`Title`.v1'],
                'records' => [['Customer`s id' => 'C1', '`Title`.v1' => 'Lamp']],
            ],
        );

        $payload = self::payload($provider);
        self::assertSame([['Customer`s id' => 'C1', '`Title`.v1' => 'Lamp']], $payload['records'], 'read as columns');
        self::assertSame(['Customer`s id', '`Title`.v1'], $payload['source']['keys'], 'an expression keeps no column out');
        self::assertSame(['from' => 'Customer`s id'], $answer['template']['key']);
        self::assertSame(['type' => 'text', 'from' => '`Title`.v1'], $answer['template']['fields']['post_title']);
    }

    public function test_kept_mappings_and_their_keys_are_not_sent(): void
    {
        $provider = FakeMappingProvider::replying(['key' => 'name', 'slug' => 'sku', 'fields' => []]);

        $answer = $this->suggest($provider, [
            'key' => ['from' => 'sku'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'name']],
            'taxonomies' => ['category' => ['from' => 'colour']],
        ], [], null);

        $payload = self::payload($provider);
        self::assertNotContains('post_title', array_column($payload['fields'], 'slug'));
        // The key column stays; the kept field's and taxonomy's keys don't.
        self::assertSame(['sku', 'body', 'published', 'stock', 'photo', 'handle', 'author'], $payload['source']['keys']);
        // The draft's key is kept, and a slug on the key column is not taken.
        self::assertNull($answer['key']);
        self::assertNull($answer['slug']);
        self::assertSame('fallback', $answer['method']);
    }

    public function test_a_provider_failure_is_a_warning_and_maps_nothing(): void
    {
        $provider = new FakeMappingProvider(['ok' => false, 'code' => 'ai_auth_failed', 'status' => 401]);

        $answer = $this->suggest($provider);

        self::assertSame('fallback', $answer['method']);
        self::assertSame([], $answer['template']['fields']);
        self::assertContains(['code' => 'ai_auth_failed'], $answer['warnings']);
        self::assertNotNull($answer['sent'], 'the request reached the provider');
    }

    public function test_a_reply_that_breaks_the_schema_is_invalid_output(): void
    {
        $provider = FakeMappingProvider::replying(['mappings' => [['source' => 'name', 'destination' => 'post_title']]]);

        $answer = $this->suggest($provider);

        self::assertContains(['code' => 'ai_invalid_output'], $answer['warnings']);
        self::assertSame([], $answer['fields']);
    }

    public function test_ai_turned_off_makes_no_call_and_warns_nothing(): void
    {
        add_filter('wp_supports_ai', static fn (): bool => false);
        $provider = FakeMappingProvider::replying([]);

        $answer = $this->suggest($provider);

        self::assertSame([], $provider->calls);
        self::assertSame(['available' => false], $answer['ai']);
        self::assertSame(['reference_not_suggested'], array_column($answer['warnings'], 'code'));
        self::assertNull($answer['sent']);
    }

    public function test_no_connected_provider_is_not_configured(): void
    {
        FakePromptBuilder::install(new FakePromptBuilder(false));
        $provider = FakeMappingProvider::replying([]);

        $answer = $this->suggest($provider);

        self::assertSame([], $provider->calls);
        self::assertSame(['available' => false], $answer['ai']);
        self::assertContains(['code' => 'ai_not_configured'], $answer['warnings']);
    }

    public function test_the_hourly_limit_stops_the_call(): void
    {
        $this->limit = new MemoryCallLimit(0);
        $provider = FakeMappingProvider::replying([]);

        $answer = $this->suggest($provider);

        self::assertSame([], $provider->calls);
        self::assertContains(['code' => 'ai_rate_limited'], $answer['warnings']);
        self::assertNull($answer['sent']);
    }

    public function test_a_payload_too_large_makes_no_call_and_takes_no_count(): void
    {
        $keys = array_map(static fn (int $i): string => sprintf('k%03d', $i) . str_repeat('<', 196), range(0, 199));
        $provider = FakeMappingProvider::replying([]);

        $answer = $this->suggester($provider)->suggest(
            ['entity' => 'post', 'postType' => 'post'],
            [],
            [],
            null,
            ['format' => 'csv', 'keys' => $keys, 'records' => []],
        );

        self::assertSame([], $provider->calls);
        self::assertSame(0, $this->limit->taken);
        self::assertContains(['code' => 'ai_payload_too_large'], $answer['warnings']);
    }

    public function test_a_model_name_that_is_not_one_is_not_shown(): void
    {
        $provider = FakeMappingProvider::replying(['key' => null, 'slug' => null, 'fields' => []], 'bad model!');

        $answer = $this->suggest($provider);

        self::assertSame(['available' => true, 'provider' => 'wordpress'], $answer['ai']);
    }

    public function test_a_reference_match_hint_leaves_only_the_lookups_that_are_not_references_out(): void
    {
        // connectors.md §2.8: with the provider's `referenceMatch`, name matching suggests a post's Parent as a
        // reference (it links posts of the template's post type), so the warning names only Author. The AI is
        // never asked about either.
        $provider = FakeMappingProvider::replying(['key' => null, 'slug' => null, 'fields' => []]);
        $suggester = $this->suggester($provider);
        $sample = ['format' => 'jsonl', 'keys' => self::KEYS, 'records' => self::RECORDS];

        $posts = $suggester->suggest(['entity' => 'post', 'postType' => 'post'], [], [], 'sku', $sample, [], 'key');
        $users = $suggester->suggest(['entity' => 'user'], [], [], 'sku', $sample, [], 'key');
        $unhinted = $suggester->suggest(['entity' => 'post', 'postType' => 'post'], [], [], 'sku', $sample);

        self::assertContains(['code' => 'reference_not_suggested', 'fields' => ['post_author']], $posts['warnings']);
        self::assertNotContains('post_parent', array_column(self::payload($provider)['fields'], 'slug'));
        self::assertContains(['code' => 'reference_not_suggested', 'fields' => ['role']], $users['warnings']);
        self::assertContains(
            ['code' => 'reference_not_suggested', 'fields' => ['post_author', 'post_parent']],
            $unhinted['warnings'],
        );
    }

    public function test_user_and_term_targets(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [['name' => 'genre', 'label' => 'Genres', 'public' => true]];
        $provider = FakeMappingProvider::replying(['key' => null, 'slug' => null, 'fields' => []]);
        $suggester = $this->suggester($provider);
        $sample = ['format' => 'csv', 'keys' => ['login'], 'records' => [['login' => 'ann']]];

        $suggester->suggest(['entity' => 'user'], [], [], null, $sample);
        $suggester->suggest(['entity' => 'term', 'taxonomy' => 'genre'], [], [], null, $sample);

        $users = self::payload($provider);
        self::assertSame(['slug' => 'user', 'label' => 'Users'], $users['collection']);
        self::assertNotContains('role', array_column($users['fields'], 'slug'));
        $provider->calls = [$provider->calls[1]];
        $terms = self::payload($provider);
        self::assertSame(['slug' => 'genre', 'label' => 'Genres'], $terms['collection']);
        self::assertSame(['name', 'description', 'parent'], array_column($terms['fields'], 'slug'));
    }
}
