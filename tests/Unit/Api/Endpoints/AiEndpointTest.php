<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Ai\SetupDetector;
use FluxImporter\Api\Endpoints\AiEndpoint;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\SourceFieldPaths;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

final class AiEndpointTest extends TestCase
{
    private wpdb $db;
    private FileRepository $files;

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
    }

    private function endpoint(): AiEndpoint
    {
        $store    = new SettingsStore(new SettingsSchema());
        $registry = new ProviderRegistry();
        return new AiEndpoint(
            $registry,
            new AiClientFactory($store, $registry),
            new FieldMappingSuggester(new MappingTransforms(), new DestinationFields()),
            $store,
            new SourceFactory(),
            new FileResolver($this->files),
            new SetupDetector(new DestinationFields()),
            new SourceFieldPaths(),
        );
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
        return (string) json_encode(['choices' => [['message' => ['content' => json_encode([
            'entity_type' => 'post', 'post_type' => '', 'taxonomy' => '', 'record_path' => $recordPath,
            'unique_fields' => $uniqueFields, 'confidence' => 0.8, 'reasoning' => 'ok',
        ])]]]]);
    }

    private function configure(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-live', 'model' => 'gpt-4o-mini', 'instructions' => 'Prefer SKU.'],
        ];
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

    private function goodAnswer(): string
    {
        return json_encode(['choices' => [['message' => ['content' => json_encode([
            'title_source' => 'name', 'content_template' => '',
            'mappings' => [['source' => 'sku', 'destination' => 'meta_sku', 'transform' => null]],
            'unique_fields' => ['sku'], 'confidence' => 0.8, 'reasoning' => 'ok',
        ])]]]]);
    }

    public function test_register_wires_four_routes(): void
    {
        $this->endpoint()->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');

        self::assertContains('/ai/providers', $routes);
        self::assertContains('/settings/ai/test', $routes);
        self::assertContains('/ai/suggest-mappings', $routes);
        self::assertContains('/ai/detect-setup', $routes);
    }

    public function test_providers_describe_the_registry_and_the_configured_state(): void
    {
        $data = $this->endpoint()->providers(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['openai', 'anthropic'], array_column($data['providers'], 'id'));
        self::assertArrayNotHasKey('base_url', $data['providers'][0]);
        self::assertFalse($data['configured']);
        self::assertSame('', $data['provider']);

        $this->configure();
        $data = $this->endpoint()->providers(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertTrue($data['configured']);
        self::assertSame('openai', $data['provider']);
        self::assertStringNotContainsString('sk-live', (string) json_encode($data));
    }

    public function test_test_connection_is_409_when_nothing_is_configured(): void
    {
        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_not_configured', $response->get_error_code());
        self::assertSame(409, $response->get_error_data()['status']);
    }

    public function test_test_connection_reports_models_and_whether_the_model_is_listed(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini']]]), 'status' => 200],
        ];

        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(
            ['ok' => true, 'models_count' => 2, 'model_listed' => true, 'model' => 'gpt-4o-mini'],
            $response->get_data()['data'],
        );
        self::assertSame('Bearer sk-live', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization']);
    }

    public function test_test_connection_uses_draft_values_and_warns_on_an_unlisted_model(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['data' => [['id' => 'claude-opus-5']]]), 'status' => 200]];

        $data = $this->endpoint()->testConnection($this->post([
            'provider' => 'anthropic', 'api_key' => 'sk-ant-draft', 'model' => 'claude-nope',
        ]))->get_data()['data'];

        self::assertFalse($data['model_listed']);
        self::assertSame('claude-nope', $data['model']);
        self::assertSame('sk-ant-draft', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['x-api-key']);
        self::assertSame('https://api.anthropic.com/v1/models', $GLOBALS['wp_test_http_calls'][0]['url']);
    }

    public function test_test_connection_surfaces_a_rejected_key_as_502_without_the_key(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: sk-live']]), 'status' => 401],
        ];

        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_request_failed', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
        self::assertStringContainsString('401', $response->get_error_message());
        self::assertStringNotContainsString('sk-live', $response->get_error_message());
    }

    public function test_suggest_requires_records_and_fields(): void
    {
        $this->configure();

        $response = $this->endpoint()->suggestMappings($this->post(['sample_records' => [], 'source_fields' => ['sku']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_suggest_is_409_when_not_configured(): void
    {
        $response = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'post', 'post_type' => 'post',
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_not_configured', $response->get_error_code());
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'nothing is sent when nothing is configured');
    }

    public function test_suggest_returns_the_filtered_result_and_passes_instructions(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->goodAnswer(), 'status' => 200]];

        $data = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a', 'name' => 'A']], 'source_fields' => ['sku', 'name'],
            'entity_type' => 'post', 'post_type' => 'post', 'taxonomy' => '',
        ]))->get_data()['data'];

        self::assertSame('name', $data['title_source']);
        self::assertSame([['source' => 'sku', 'destination' => 'meta_sku', 'transform' => '']], $data['mappings']);
        self::assertSame(['sku'], $data['unique_fields']);
        self::assertSame([], $data['dropped']);
        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        self::assertStringContainsString('Prefer SKU.', $sent['messages'][0]['content']);
    }

    public function test_suggest_bounds_the_number_of_source_fields_sent_to_the_provider(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->goodAnswer(), 'status' => 200]];

        $fields = array_map(static fn (int $i): string => 'f' . $i, range(0, 599));
        $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => $fields,
            'entity_type' => 'post', 'post_type' => 'post',
        ]));

        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        $userMessage = $sent['messages'][1]['content'];
        self::assertStringContainsString('- f499', $userMessage);
        self::assertStringNotContainsString('- f500', $userMessage);
    }

    public function test_suggest_drops_a_source_field_longer_than_the_limit(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->goodAnswer(), 'status' => 200]];

        $overlong = str_repeat('x', 300);
        $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => ['sku', $overlong],
            'entity_type' => 'post', 'post_type' => 'post',
        ]));

        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        $userMessage = $sent['messages'][1]['content'];
        self::assertStringContainsString('- sku', $userMessage);
        self::assertStringNotContainsString($overlong, $userMessage);
    }

    public function test_suggest_rejects_an_unknown_entity_type(): void
    {
        $this->configure();

        $response = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'comment',
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
    }

    public function test_suggest_maps_provider_and_answer_failures_to_502(): void
    {
        $this->configure();
        $body = ['sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'post', 'post_type' => 'post'];

        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['error' => ['message' => 'overloaded']]), 'status' => 529]];
        $response = $this->endpoint()->suggestMappings($this->post($body));
        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_request_failed', $response->get_error_code());

        $prose = json_encode(['choices' => [['message' => ['content' => 'I would rather chat.']]]]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $prose, 'status' => 200], ['body' => $prose, 'status' => 200]];
        $response = $this->endpoint()->suggestMappings($this->post($body));
        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_bad_response', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
    }

    public function test_detect_setup_reads_the_sample_records_the_wizard_sends(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer('', ['sku']), 'status' => 200]];

        $response = $this->endpoint()->detectSetup($this->post([
            'sample_records' => [['sku' => 'WIZ-1', 'name' => 'Lamp'], ['sku' => 'WIZ-2', 'name' => 'Clock']],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(['sku'], $response->get_data()['data']['unique_fields']);
        $sent = (string) $GLOBALS['wp_test_http_calls'][0]['args']['body'];
        self::assertStringContainsString('WIZ-2', $sent);
    }

    public function test_detect_setup_asks_no_records_path_when_the_wizard_has_one(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => $this->detectAnswer('', ['sku']), 'status' => 200],
            ['body' => $this->detectAnswer('', ['sku']), 'status' => 200],
        ];
        $records = [['sku' => 'WIZ-1', 'name' => 'Lamp']];

        $this->endpoint()->detectSetup($this->post(['sample_records' => $records]));
        $this->endpoint()->detectSetup($this->post(['sample_records' => $records, 'record_path_set' => true]));

        $asked = (string) $GLOBALS['wp_test_http_calls'][0]['args']['body'];
        $told  = (string) $GLOBALS['wp_test_http_calls'][1]['args']['body'];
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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

        $response = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['path' => $secret, 'file_type' => 'csv'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'the provider is never called');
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
            $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

            $response = $this->endpoint()->detectSetup($this->post([
                'type' => $type, 'config' => ['path' => $secret, 'file_type' => 'csv'],
            ]));

            self::assertInstanceOf(WP_Error::class, $response, "{$type} must not succeed");
            self::assertSame(400, $response->get_error_data()['status'], "{$type} must be a 400");
            self::assertSame([], $GLOBALS['wp_test_http_calls'], "{$type} must send nothing to the provider");
            self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $response->get_error_message());
        }
    }

    public function test_detect_setup_ignores_a_path_sent_alongside_a_valid_file_id(): void
    {
        $this->configure();
        $secret = $this->jsonFile("id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");
        $id     = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

        $response = $this->endpoint()->detectSetup($this->post([
            'type'   => 'file',
            'config' => ['path' => $secret, 'file_id' => $id, 'file_type' => 'json'],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertCount(1, $GLOBALS['wp_test_http_calls']);
        $sent = (string) $GLOBALS['wp_test_http_calls'][0]['args']['body'];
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
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'nothing is sent when there is nothing to read');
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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

        $response = $this->endpoint()->detectSetup($this->post(['type' => 'api', 'config' => ['url' => 'x']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
        self::assertSame('That source could not be summarized for the model.', $response->get_error_message());
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'a starved prompt must never be sent');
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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer('products'), 'status' => 200]];

        $data = $this->endpoint()->detectSetup($this->post([
            'type'   => 'file',
            'config' => ['file_id' => $id, 'file_type' => 'json', 'data_path' => 'products'],
        ]))->get_data()['data'];

        $sent   = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        $system = (string) $sent['messages'][0]['content'];
        self::assertStringNotContainsString('is the dot path to where the records live', $system);
        // The sample really is the unwrapped list, which is exactly why asking would be pointless.
        self::assertStringNotContainsString('products', (string) $sent['messages'][1]['content']);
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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer('', ['tags', 'sku']), 'status' => 200]];

        $data = $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]))->get_data()['data'];

        self::assertSame(['sku'], $data['unique_fields']);
        self::assertSame(
            [['field' => 'unique_fields', 'value' => 'tags', 'reason' => 'non_scalar_source']],
            $data['dropped'],
        );
        self::assertStringContainsString('- tags', (string) json_decode(
            (string) $GLOBALS['wp_test_http_calls'][0]['args']['body'],
            true,
        )['messages'][1]['content'], 'the field list still offers it to map from');
    }

    public function test_detect_setup_maps_a_provider_failure_to_502(): void
    {
        $this->configure();
        $id = $this->uploadedFile((string) json_encode([['sku' => 'A1', 'name' => 'Widget']]));
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'overloaded']]), 'status' => 529],
        ];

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
        $prose = json_encode(['choices' => [['message' => ['content' => 'I would rather chat.']]]]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $prose, 'status' => 200], ['body' => $prose, 'status' => 200]];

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
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->detectAnswer(), 'status' => 200]];

        $this->endpoint()->detectSetup($this->post([
            'type' => 'file', 'config' => ['file_id' => $id, 'file_type' => 'json'],
        ]));

        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        $userMessage = $sent['messages'][1]['content'];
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
            ['body' => $this->detectAnswer(), 'status' => 200],
        ];

        $response = $this->endpoint()->detectSetup($this->post([
            'type'   => 'api',
            'config' => [
                'url'     => 'https://api.example.com/products',
                'headers' => ['Authorization' => 'Bearer sk-secret-value-12345'],
            ],
        ]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertCount(2, $GLOBALS['wp_test_http_calls']);
        self::assertSame('https://api.example.com/products', $GLOBALS['wp_test_http_calls'][0]['url']);
        self::assertSame(
            'Bearer sk-secret-value-12345',
            $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization'],
            'the header is real work for the source fetch, so it must reach that request',
        );

        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][1]['args']['body'], true);
        $prompt = $sent['messages'][0]['content'] . "\n" . $sent['messages'][1]['content'];
        self::assertStringNotContainsString('Authorization', $prompt);
        self::assertStringNotContainsString('Bearer', $prompt);
        self::assertStringNotContainsString('sk-secret-value-12345', $prompt);
        // The whole serialized request, not just the two message contents: the provider's own API key
        // legitimately rides in this same request's headers, so this pins the secret out of the body only.
        self::assertStringNotContainsString(
            'sk-secret-value-12345',
            (string) $GLOBALS['wp_test_http_calls'][1]['args']['body'],
        );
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
