<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Ai\CoreAi;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SetupDetector;
use FluxImporter\Api\Endpoints\AiEndpoint;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\SourceFieldPaths;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\FakeAiResult;
use FluxImporter\Tests\Support\FakePromptBuilder;
use FluxImporter\Tests\Support\MemoryCallLimit;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

final class AiEndpointTest extends TestCase
{
    private wpdb $db;
    private FileRepository $files;

    /** WordPress's AI Client: no provider connected until `configure()`. */
    private FakePromptBuilder $ai;

    /** @var list<string> Temp files to remove after the test. */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->db        = new wpdb();
        $this->files     = new FileRepository($this->db);
        $this->tempFiles = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_current_user_can'] = true;
        $this->ai = FakePromptBuilder::install(new FakePromptBuilder(false));
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }
        $this->tempFiles = [];
        unset($GLOBALS['wp_test_ai_prompt']);
    }

    private function endpoint(): AiEndpoint
    {
        $store = new SettingsStore(new SettingsSchema());
        $ai    = new CoreAi();
        return new AiEndpoint(
            $ai,
            new FieldMappingSuggester(
                $ai,
                new MappingProvider($ai),
                new MemoryCallLimit(),
                new DestinationFields(),
            ),
            $store,
            new SourceFactory(),
            new FileResolver($this->files),
            new SetupDetector(new DestinationFields()),
            new SourceFieldPaths(),
            new TemplateValidator(self::site(), []),
        );
    }

    /**
     * A site whose only capability meta is `wp_capabilities` (the unit suite has no database).
     */
    private static function site(): SiteInterface
    {
        return new class implements SiteInterface {
            public function postTypeExists(string $postType): bool
            {
                return true;
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return true;
            }

            public function taxonomiesOf(string $postType): array
            {
                return [];
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return false;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return true;
            }

            public function layout(string $pattern): ?array
            {
                return null;
            }

            public function timezone(): string
            {
                return 'UTC';
            }

            public function isCapabilityMeta(string $key): bool
            {
                return 'wp_capabilities' === $key;
            }
        };
    }

    /**
     * @return string Path to a temp file, removed in tearDown().
     */
    private function jsonFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'flux');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }

    /**
     * A file the site itself stored, the only kind the detect route will read.
     *
     * @return int The file_id a request may name.
     */
    private function uploadedFile(string $contents, string $type = 'application/json'): int
    {
        $path = $this->jsonFile($contents);
        return $this->files->create([
            'name'     => 'sample',
            'filename' => basename($path),
            'path'     => $path,
            'type'     => $type,
            'size'     => strlen($contents),
        ]);
    }

    /**
     * @param list<string> $uniqueFields
     */
    private function detectAnswer(string $recordPath = '', array $uniqueFields = ['sku']): string
    {
        return (string) json_encode([
            'entity_type' => 'post', 'post_type' => '', 'taxonomy' => '', 'record_path' => $recordPath,
            'unique_fields' => $uniqueFields, 'confidence' => 0.8, 'reasoning' => 'ok',
        ]);
    }

    /**
     * A provider connected to WordPress (Settings → Connectors), and Detect's instructions saved.
     */
    private function configure(): void
    {
        $this->ai->supported = true;
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['instructions' => 'Prefer SKU.']];
    }

    /**
     * The user message and the instruction of the `$i`th prompt sent, as one text.
     */
    private function sent(int $i = 0): string
    {
        $prompt = $this->ai->generated[$i] ?? ['user' => '', 'system' => ''];

        return (string) $prompt['system'] . "\n" . (string) $prompt['user'];
    }

    /**
     * The mapping payload of the first suggestion prompt sent.
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return (array) json_decode(substr((string) $this->ai->generated[0]['user'], 14, -15), true);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '');
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        return $request;
    }

    /**
     * The AI Client's result holding the mapping reply.
     */
    private function goodAnswer(): FakeAiResult
    {
        $item = static fn (string $field, ?string $from): array => [
            'field' => $field, 'from' => $from, 'confidence' => 'high', 'rationale' => 'Fits.',
            'dateFormat' => null, 'decimalComma' => null, 'portableTextFormat' => null,
        ];
        $reply = ['key' => 'sku', 'slug' => null, 'fields' => [$item('post_title', 'name'), $item('meta:price', 'cost')]];

        return FakeAiResult::json($reply);
    }

    /**
     * A suggestion request from the Map step.
     *
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function suggestBody(array $extra = []): array
    {
        return $extra + [
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'template' => [],
            'custom' => [],
            'key_column' => 'sku',
            'sample' => ['format' => 'csv', 'keys' => ['sku', 'name', 'cost'], 'records' => [
                ['sku' => 'a', 'name' => 'A', 'cost' => '1'],
            ]],
        ];
    }

    public function test_register_wires_three_routes(): void
    {
        $this->endpoint()->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');

        self::assertSame(['/ai/status', '/ai/suggest-mappings', '/ai/detect-setup'], $routes);
    }

    public function test_status_says_whether_wordpress_has_a_provider_connected(): void
    {
        $data = $this->endpoint()->status(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertSame(
            ['available' => false, 'reason' => 'no_provider', 'message' => CoreAi::MESSAGES['no_provider']],
            $data,
        );

        $this->configure();
        $data = $this->endpoint()->status(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertSame(['available' => true, 'reason' => null, 'message' => null], $data);
    }

    public function test_status_says_when_the_site_turned_ai_off(): void
    {
        $this->configure();
        add_filter('wp_supports_ai', static fn (): bool => false);

        $data = $this->endpoint()->status(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame('off', $data['reason']);
        self::assertFalse($data['available']);
    }

    public function test_suggest_requires_the_sample_keys(): void
    {
        $this->configure();

        $response = $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'sample' => ['format' => 'csv', 'keys' => [], 'records' => []],
        ])));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_suggest_without_a_provider_answers_and_sends_nothing(): void
    {
        $response = $this->endpoint()->suggestMappings($this->post($this->suggestBody()));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        $data = $response->get_data()['data'];
        self::assertSame('fallback', $data['method']);
        self::assertSame(['available' => false], $data['ai']);
        self::assertSame([], $this->ai->generated, 'nothing is sent when nothing is configured');
    }

    public function test_suggest_returns_template_field_mappings(): void
    {
        $this->configure();
        $this->ai->results = [$this->goodAnswer()];

        $data = $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'custom' => ['meta:price', 'post_title', 'nope:x', 'meta:'],
        ])))->get_data()['data'];

        self::assertSame('ai', $data['method']);
        self::assertEquals(
            (object) [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:price' => ['type' => 'text', 'from' => 'cost'],
            ],
            $data['template']['fields'],
        );
        self::assertSame(['from' => 'sku'], $data['template']['key']);
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'the plugin makes no request of its own');
        $payload = $this->payload();
        $slugs = array_column($payload['fields'], 'slug');
        self::assertContains('meta:price', $slugs, 'a custom field the Map step lists is sent');
        self::assertNotContains('nope:x', $slugs, 'a target the site has no destination for is not');
        self::assertSame(1, count(array_keys($slugs, 'post_title')));
        self::assertStringNotContainsString('Prefer SKU.', $this->sent());
    }

    public function test_suggest_reads_the_html_keys_the_source_names_as_html(): void
    {
        // The source provider's `suggest.html` (connectors.md §2.8); a key the sample lacks is ignored.
        $this->configure();
        $item = static fn (string $field, string $from): array => [
            'field' => $field, 'from' => $from, 'confidence' => 'high', 'rationale' => 'Fits.',
            'dateFormat' => null, 'decimalComma' => null, 'portableTextFormat' => null,
        ];
        $this->ai->results = [FakeAiResult::json([
            'key' => null,
            'slug' => null,
            'fields' => [$item('post_content', 'name')],
        ])];

        $data = $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'html' => ['name', 'absent', 5],
        ])))->get_data()['data'];

        self::assertEquals(
            (object) ['post_content' => [
                'type' => 'portableText',
                'from' => 'name',
                'format' => 'html',
                'images' => 'import',
                'imageErrors' => 'drop',
            ]],
            $data['template']['fields'],
        );
    }

    public function test_suggest_reads_the_reference_match_the_source_names(): void
    {
        // The source provider's `suggest.referenceMatch` (connectors.md §2.8): `id`, `slug` or `key`, else ignored.
        $this->configure();
        $warning = function (mixed $match): array {
            $this->ai->results = [FakeAiResult::json(['key' => null, 'slug' => null, 'fields' => []])];
            $extra = null === $match ? [] : ['reference_match' => $match];
            $data = $this->endpoint()->suggestMappings($this->post($this->suggestBody($extra)))->get_data()['data'];
            $found = array_values(array_filter(
                $data['warnings'],
                static fn (array $w): bool => 'reference_not_suggested' === $w['code'],
            ));

            return $found[0]['fields'] ?? [];
        };

        self::assertSame(['post_author'], $warning('key'));
        self::assertSame(['post_author'], $warning('id'));
        self::assertSame(['post_author'], $warning('slug'));
        self::assertSame(['post_author', 'post_parent'], $warning('name'));
        self::assertSame(['post_author', 'post_parent'], $warning(['key']));
        self::assertSame(['post_author', 'post_parent'], $warning(null));
    }

    public function test_suggest_never_sends_a_custom_target_an_import_may_not_write(): void
    {
        $this->configure();
        $this->ai->results = [$this->goodAnswer()];

        $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'target' => ['entity' => 'user'],
            'custom' => ['meta:wp_capabilities', "meta:caf\u{e9}", 'meta:nickname'],
        ])));

        $payload = $this->payload();
        $slugs = array_column($payload['fields'], 'slug');
        self::assertContains('meta:nickname', $slugs);
        self::assertNotContains('meta:wp_capabilities', $slugs, 'capability meta (Ruling 59)');
        self::assertNotContains("meta:caf\u{e9}", $slugs, 'a user key that is not plain ASCII (Ruling 62)');
    }

    public function test_suggest_leaves_out_a_key_starting_with_nul_instead_of_failing(): void
    {
        $this->configure();
        $this->ai->results = [$this->goodAnswer()];

        $response = $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'sample' => ['format' => 'json', 'keys' => ["\0x", 'sku', 'name'], 'records' => [
                ["\0x" => 'hidden', 'sku' => 'a', 'name' => 'A'],
            ]],
        ])));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        $payload = $this->payload();
        self::assertSame(['sku', 'name'], $payload['source']['keys']);
    }

    public function test_suggest_an_empty_mapping_list_is_an_object(): void
    {
        $data = $this->endpoint()->suggestMappings($this->post($this->suggestBody()))->get_data()['data'];

        self::assertEquals(new \stdClass(), $data['template']['fields']);
    }

    public function test_suggest_rejects_an_unknown_entity_type_or_format(): void
    {
        $this->configure();

        $entity = $this->endpoint()->suggestMappings($this->post($this->suggestBody(['target' => ['entity' => 'comment']])));
        $format = $this->endpoint()->suggestMappings($this->post($this->suggestBody([
            'sample' => ['format' => 'pdf', 'keys' => ['a'], 'records' => []],
        ])));

        self::assertInstanceOf(WP_Error::class, $entity);
        self::assertSame('invalid_request', $entity->get_error_code());
        self::assertInstanceOf(WP_Error::class, $format);
    }

    public function test_suggest_turns_a_provider_failure_into_a_warning_without_its_words(): void
    {
        $this->configure();
        $this->ai->results = [
            new WP_Error('prompt_upstream_server_error', 'overloaded, key sk-live', ['status' => 529]),
        ];

        $response = $this->endpoint()->suggestMappings($this->post($this->suggestBody()));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        $data = $response->get_data()['data'];
        self::assertContains(['code' => 'ai_provider_error'], $data['warnings']);
        self::assertSame('fallback', $data['method']);
        self::assertStringNotContainsString('sk-live', (string) json_encode($data));
        self::assertStringNotContainsString('overloaded', (string) json_encode($data));
    }

    public function test_detect_setup_reads_the_sample_records_the_wizard_sends(): void
    {
        $this->configure();
        $this->ai->results = [$this->detectAnswer('', ['sku'])];

        $response = $this->endpoint()->detectSetup($this->post([
            'sample_records' => [['sku' => 'WIZ-1', 'name' => 'Lamp'], ['sku' => 'WIZ-2', 'name' => 'Clock']],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(['sku'], $response->get_data()['data']['unique_fields']);
        self::assertStringContainsString('WIZ-2', $this->sent());
    }

    public function test_detect_setup_asks_no_records_path_when_the_wizard_has_one(): void
    {
        $this->configure();
        $this->ai->results = [$this->detectAnswer('', ['sku']), $this->detectAnswer('', ['sku'])];
        $records = [['sku' => 'WIZ-1', 'name' => 'Lamp']];

        $this->endpoint()->detectSetup($this->post(['sample_records' => $records]));
        $this->endpoint()->detectSetup($this->post(['sample_records' => $records, 'record_path_set' => true]));

        $asked = $this->sent(0);
        $told  = $this->sent(1);
        self::assertStringContainsString('is the dot path to where the records live', $asked);
        self::assertStringNotContainsString('is the dot path to where the records live', $told);
    }

    public function test_detect_setup_requires_a_type(): void
    {
        $response = $this->endpoint()->detectSetup($this->post([]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_detect_setup_rejects_an_unknown_source_type(): void
    {
        $this->configure();

        $response = $this->endpoint()->detectSetup($this->post(['type' => 'nope', 'config' => []]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_detect_setup_surfaces_an_unknown_file_id_as_400(): void
    {
        $this->configure();

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => 999],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertStringContainsString('999', $response->get_error_message());
    }

    /**
     * THE CRITICAL. This route reads the configured source and ships a sample of it to
     * a third party, so a config naming a server path by hand would send any file the
     * web server can read off-site — `manage_options` does not make that acceptable,
     * because a multisite site administrator holds it without being a super admin.
     *
     * A 400 alone would not prove the fix: the file could have been read and sent
     * before the failure. So the sentinel is asserted absent from every outbound byte
     * and from the response, and the provider is asserted never to have been called.
     */
    public function test_detect_setup_refuses_a_client_supplied_path_and_reads_nothing(): void
    {
        $this->configure();
        $secret = $this->jsonFile("id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");
        $this->ai->results = [$this->detectAnswer()];

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['path' => $secret, 'file_type' => 'csv'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame([], $this->ai->generated, 'the provider is never called');
        $rendered = (string) json_encode([
            $response->get_error_code(),
            $response->get_error_message(),
            $response->get_error_data(),
        ]);
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'no file content in the response');
        self::assertStringNotContainsString($secret, $rendered, 'nor the path it was asked to read');
    }

    /**
     * The path is dropped before the source type is even chosen, so no type — including
     * the `csv` and `xml` types `SourceFactory` still registers and which read `path`
     * directly — can be used to reach the file the `file` type is now refused.
     */
    public function test_no_source_type_turns_a_client_path_into_provider_input(): void
    {
        $this->configure();
        $secret = $this->jsonFile("id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        foreach (['file', 'csv', 'xml'] as $type) {
            $GLOBALS['wp_test_http_calls'] = [];
            $this->ai->results = [$this->detectAnswer()];

            $response = $this->endpoint()->detectSetup($this->post([
                'type' => $type, 'config' => ['path' => $secret, 'file_type' => 'csv'],
            ]));

            self::assertInstanceOf(WP_Error::class, $response, "{$type} must not succeed");
            self::assertSame(400, $response->get_error_data()['status'], "{$type} must be a 400");
            self::assertSame([], $this->ai->generated, "{$type} must send nothing to the provider");
            self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $response->get_error_message());
        }
    }

    public function test_detect_setup_ignores_a_path_sent_alongside_a_valid_file_id(): void
    {
        $this->configure();
        $secret = $this->jsonFile("id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");
        $id     = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $this->ai->results = [$this->detectAnswer()];

        $response = $this->endpoint()->detectSetup($this->post([
            'type'   => 'file',
            'config' => ['path' => $secret, 'file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertCount(1, $this->ai->generated);
        $sent = $this->sent();
        self::assertStringContainsString('A1', $sent, 'the stored file is what was read');
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $sent, 'the request path was never read');
    }

    public function test_detect_setup_returns_400_without_the_server_path_when_the_stored_file_is_gone(): void
    {
        $this->configure();
        $id   = $this->uploadedFile('[]');
        $row  = $this->files->find($id);
        $path = (string) ($row['path'] ?? '');
        unlink($path);

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertStringNotContainsString($path, $response->get_error_message());
    }

    public function test_detect_setup_returns_400_on_malformed_json(): void
    {
        $this->configure();
        $id   = $this->uploadedFile('{not valid json');
        $path = (string) ($this->files->find($id)['path'] ?? '');

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertStringNotContainsString($path, $response->get_error_message());
    }

    public function test_detect_setup_returns_400_instead_of_crashing_on_a_scalar_only_source(): void
    {
        $this->configure();
        $source = new class ([]) implements SourceInterface {
            /** @param array<string, mixed> $config */
            public function __construct(array $config)
            {
            }

            public function fetch(): array
            {
                // A misbehaving third-party source: satisfies the native `array` return type while every
                // element is a scalar, not the array<array-key, mixed> record shape the interface promises.
                return [1, 'two', 3];
            }

            public function validate(): bool
            {
                return true;
            }

            public function getMetadata(): array
            {
                return [];
            }
        };
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => get_class($source);

        $response = $this->endpoint()->detectSetup($this->post(['type' => 'api', 'config' => ['url' => 'x']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_detect_setup_returns_400_and_calls_nothing_when_the_source_has_no_records(): void
    {
        $this->configure();
        $id = $this->uploadedFile('[]');

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame([], $this->ai->generated, 'nothing is sent when there is nothing to read');
    }

    public function test_detect_setup_returns_400_on_a_ragged_csv_instead_of_a_fatal(): void
    {
        $this->configure();
        // CsvSource pads a short row but array_pad() never truncates, so a row with more
        // columns than its header makes array_combine() throw a ValueError — an Error, not
        // an Exception, which used to escape the catch and become a WP fatal carrying the
        // absolute path under WP_DEBUG. Ragged CSVs are ordinary.
        $id = $this->uploadedFile("a,b\n1,2,3\n", 'text/csv');

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'csv'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame('That source could not be read.', $response->get_error_message());
        self::assertSame([], $GLOBALS['wp_test_http_calls']);
    }

    public function test_detect_setup_returns_400_and_calls_nothing_when_the_sample_cannot_be_encoded(): void
    {
        $this->configure();
        // A source is used rather than a file because a file this deep cannot be decoded
        // either, and the read would fail before the detector was ever reached. The record
        // is built inside fetch() because SourceFactory constructs its own instance with
        // only the config, so nothing captured here would survive.
        $source = new class ([]) implements SourceInterface {
            /** @param array<string, mixed> $config */
            public function __construct(array $config)
            {
            }

            public function fetch(): array
            {
                $deep = 'x';
                for ($i = 0; $i < 600; $i++) {
                    $deep = ['n' => $deep];
                }
                return [['id' => 1, 'deep' => $deep]];
            }

            public function validate(): bool
            {
                return true;
            }

            public function getMetadata(): array
            {
                return [];
            }
        };
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => get_class($source);
        $this->ai->results = [$this->detectAnswer()];

        $response = $this->endpoint()->detectSetup($this->post(['type' => 'api', 'config' => ['url' => 'x']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame('That source could not be summarized for the model.', $response->get_error_message());
        self::assertSame([], $this->ai->generated, 'a starved prompt must never be sent');
    }

    public function test_detect_setup_is_409_when_not_configured(): void
    {
        // An "api" source with pagination would fire several outbound requests once fetched; using it here
        // proves the client is built, and the request rejected, before the source is ever touched.
        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'api', 'config' => ['url' => 'https://api.example.com/products'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_not_configured', $response->get_error_code());
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'the source is never fetched when nothing is configured');
    }

    public function test_detect_setup_returns_the_detector_shape(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $this->ai->results = [$this->detectAnswer()];

        $data = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]))->get_data()['data'];

        self::assertSame('post', $data['entity_type']);
        self::assertSame(['sku'], $data['unique_fields']);
        self::assertSame([], $data['dropped']);
    }

    public function test_detect_setup_does_not_ask_for_a_record_path_the_source_already_applies(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode(['products' => [['sku' => 'A1', 'name' => 'Widget']]]));
        $this->ai->results = [$this->detectAnswer('products')];

        $data = $this->endpoint()->detectSetup($this->post([
            'type'   => 'file',
            'config' => ['file_id' => $id, 'file_type' => 'json', 'data_path' => 'products'],
        ]))->get_data()['data'];

        $system = (string) $this->ai->generated[0]['system'];
        self::assertStringNotContainsString('is the dot path to where the records live', $system);
        // The sample really is the unwrapped list, which is exactly why asking would be pointless.
        self::assertStringNotContainsString('products', (string) $this->ai->generated[0]['user']);
        self::assertSame('', $data['record_path']);
        self::assertSame(
            [['field' => 'record_path', 'value' => 'products', 'reason' => 'path_already_set']],
            $data['dropped'],
        );
    }

    public function test_detect_setup_refuses_a_list_valued_unique_field(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'tags' => ['x', 'y']]]));
        $this->ai->results = [$this->detectAnswer('', ['tags', 'sku'])];

        $data = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]))->get_data()['data'];

        self::assertSame(['sku'], $data['unique_fields']);
        self::assertSame(
            [['field' => 'unique_fields', 'value' => 'tags', 'reason' => 'non_scalar_source']],
            $data['dropped'],
        );
        self::assertStringContainsString(
            '- tags',
            (string) $this->ai->generated[0]['user'],
            'the field list still offers it to map from',
        );
    }

    public function test_detect_setup_maps_a_provider_failure_to_502(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $this->ai->results = [new WP_Error('prompt_upstream_server_error', 'overloaded', ['status' => 529])];

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_request_failed', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
    }

    public function test_detect_setup_maps_a_bad_answer_to_502(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $prose = 'I would rather chat.';
        $this->ai->results = [$prose, $prose];

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_bad_response', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
    }

    public function test_detect_setup_bounds_the_records_passed_to_source_field_collection(): void
    {
        $this->configure();
        $records = [];
        for ($i = 0; $i < SetupDetector::MAX_RECORDS + 2; $i++) {
            $records[] = ['field_' . $i => 'value'];
        }
        $id = $this->uploadedFile((string) json_encode($records));
        $this->ai->results = [$this->detectAnswer()];

        $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        $userMessage = (string) $this->ai->generated[0]['user'];
        self::assertStringContainsString('- field_' . (SetupDetector::MAX_RECORDS - 1), $userMessage);
        self::assertStringNotContainsString('- field_' . SetupDetector::MAX_RECORDS, $userMessage);
    }

    /**
     * THE REQUIREMENT THAT MATTERS MOST: an API source config carries auth headers,
     * and the prompt is sent to a third party. This is the first place that genuinely
     * holds both the config and a path to the model, so this is where the proof lives:
     * the config reaches the source fetch (call 0, where the header belongs) and never
     * the provider prompt (call 1).
     */
    public function test_the_source_config_never_reaches_the_prompt(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode([['sku' => 'A1', 'name' => 'Widget']]), 'status' => 200],
        ];
        $this->ai->results = [$this->detectAnswer()];

        $response = $this->endpoint()->detectSetup($this->post([
            'type'   => 'api',
            'config' => [
                'url'     => 'https://api.example.com/products',
                'headers' => ['Authorization' => 'Bearer sk-secret-value-12345'],
            ],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertCount(1, $GLOBALS['wp_test_http_calls'], 'the source fetch');
        self::assertCount(1, $this->ai->generated, 'and one prompt');
        self::assertSame('https://api.example.com/products', $GLOBALS['wp_test_http_calls'][0]['url']);
        self::assertSame(
            'Bearer sk-secret-value-12345',
            $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization'],
            'the header is real work for the source fetch, so it must reach that request',
        );

        $prompt = $this->sent();
        self::assertStringNotContainsString('Authorization', $prompt);
        self::assertStringNotContainsString('Bearer', $prompt);
        self::assertStringNotContainsString('sk-secret-value-12345', $prompt);
        self::assertStringNotContainsString('sk-secret-value-12345', (string) json_encode($this->ai->calls));
    }

    public function test_routes_require_manage_options(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $this->endpoint()->register();

        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] as $call) {
            self::assertFalse(($call['args']['permission_callback'])());
        }
    }
}
