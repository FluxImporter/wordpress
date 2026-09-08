<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Api\Endpoints\AiEndpoint;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AiEndpointTest extends TestCase
{
    protected function setUp(): void
    {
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

    private function endpoint(): AiEndpoint
    {
        $store    = new SettingsStore(new SettingsSchema());
        $registry = new ProviderRegistry();
        return new AiEndpoint(
            $registry,
            new AiClientFactory($store, $registry),
            new FieldMappingSuggester(new MappingTransforms(), new DestinationFields()),
            $store,
        );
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

    public function test_register_wires_three_routes(): void
    {
        $this->endpoint()->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');

        self::assertContains('/ai/providers', $routes);
        self::assertContains('/settings/ai/test', $routes);
        self::assertContains('/ai/suggest-mappings', $routes);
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

    public function test_routes_require_manage_options(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $this->endpoint()->register();

        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] as $call) {
            self::assertFalse(($call['args']['permission_callback'])());
        }
    }
}
