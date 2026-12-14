<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Agent\AgentAccess;
use FluxImporter\Agent\ToolCatalog;
use FluxImporter\Api\Endpoints\SettingsEndpoint;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_current_user_can'] = true;
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function endpoint(?array $constants = null): SettingsEndpoint
    {
        $schema = new SettingsSchema();
        $store  = new SettingsStore($schema, $constants);
        return new SettingsEndpoint(
            $schema,
            $store,
            new SettingsValidator($schema, $store),
            new AgentAccess($store),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(array $body): WP_REST_Request
    {
        $request = new WP_REST_Request('PATCH', '');
        foreach ($body as $section => $fields) {
            $request->set_param($section, $fields);
        }
        return $request;
    }

    public function test_register_wires_three_routes(): void
    {
        $this->endpoint()->register();

        $byRoute = [];
        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] ?? [] as $call) {
            $byRoute[$call['route']][] = $call['args']['methods'];
        }
        self::assertSame(['GET', 'PATCH'], $byRoute['/settings']);
        self::assertSame(['POST'], $byRoute['/settings/reset']);
    }

    public function test_get_returns_defaults_without_the_password(): void
    {
        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['chunk_size' => 50, 'last_import_columns' => []], $data['values']['general']);
        self::assertArrayNotHasKey('reconciliation', $data['values']);
        self::assertSame(['redis_host' => '', 'redis_port' => 6379], $data['values']['queue']);
        self::assertArrayNotHasKey('redis_password', $data['values']['queue']);
        self::assertSame(['instructions' => ''], $data['values']['ai']);
        self::assertSame([], $data['locked']);
        self::assertSame(['queue.redis_password' => false], $data['secrets']);
    }

    public function test_get_never_returns_a_stored_password(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_password' => 'hunter2']];

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertStringNotContainsString('hunter2', (string) json_encode($data));
        self::assertSame(['queue.redis_password' => true], $data['secrets']);
    }

    public function test_get_reports_locked_keys_with_the_constant_value(): void
    {
        $data = $this->endpoint(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local'])
            ->get(new WP_REST_Request('GET', ''))
            ->get_data()['data'];

        self::assertSame('wpconfig.local', $data['values']['queue']['redis_host']);
        self::assertSame(['queue.redis_host'], $data['locked']);
    }

    public function test_patch_merges_and_returns_the_envelope(): void
    {
        $response = $this->endpoint()->update($this->patch(['general' => ['chunk_size' => '2']]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(2, $response->get_data()['data']['values']['general']['chunk_size']);
        self::assertSame(['general' => ['chunk_size' => 2]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_patch_with_a_bad_value_is_422_and_writes_nothing(): void
    {
        $response = $this->endpoint()->update($this->patch([
            'general' => ['chunk_size' => 0],
            'queue'   => ['redis_host' => 'redis.local'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('validation_failed', $response->get_error_code());
        $errorData = $response->get_error_data();
        self::assertSame(422, $errorData['status']);
        self::assertSame(['general.chunk_size' => 'range'], $errorData['errors']);
        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
    }

    public function test_patch_of_a_locked_key_is_422(): void
    {
        $response = $this->endpoint(['FLUXIMPORTER_REDIS_PORT' => 6380])
            ->update($this->patch(['queue' => ['redis_port' => 6381]]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame(['queue.redis_port' => 'locked'], $response->get_error_data()['errors']);
    }

    public function test_patch_with_an_empty_body_changes_nothing(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];

        $response = $this->endpoint()->update(new WP_REST_Request('PATCH', ''));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(['general' => ['chunk_size' => 2]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_secret_replace_clear_keep(): void
    {
        $endpoint = $this->endpoint();

        $endpoint->update($this->patch(['queue' => ['redis_password' => 'first']]));
        self::assertSame('first', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Omitted: kept.
        $endpoint->update($this->patch(['queue' => ['redis_host' => 'redis.local']]));
        self::assertSame('first', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Non-empty: replaced.
        $endpoint->update($this->patch(['queue' => ['redis_password' => 'second']]));
        self::assertSame('second', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Empty: cleared.
        $response = $endpoint->update($this->patch(['queue' => ['redis_password' => '']]));
        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame('', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);
        self::assertSame(['queue.redis_password' => false], $response->get_data()['data']['secrets']);
    }

    public function test_reset_deletes_the_option_and_returns_defaults(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];

        $data = $this->endpoint()->reset(new WP_REST_Request('POST', ''))->get_data()['data'];

        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
        self::assertSame(50, $data['values']['general']['chunk_size']);
    }

    public function test_routes_require_manage_options(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $this->endpoint()->register();

        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] as $call) {
            self::assertFalse(($call['args']['permission_callback'])());
        }
    }

    public function test_get_never_returns_a_section_the_schema_does_not_declare(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'legacy' => ['provider' => 'openai', 'api_key' => 'sk-predecessor'],
        ];

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertArrayNotHasKey('legacy', $data['values']);
        self::assertStringNotContainsString('sk-predecessor', (string) json_encode($data));
    }

    public function test_patch_preserves_a_section_the_schema_does_not_declare(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['legacy' => ['provider' => 'openai']];

        $response = $this->endpoint()->update($this->patch(['general' => ['chunk_size' => 2]]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(
            ['legacy' => ['provider' => 'openai'], 'general' => ['chunk_size' => 2]],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
        self::assertArrayNotHasKey('legacy', $response->get_data()['data']['values']);
    }

    public function test_reset_keeps_a_section_the_schema_does_not_declare(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 2],
            'legacy'  => ['provider' => 'openai'],
        ];

        $data = $this->endpoint()->reset(new WP_REST_Request('POST', ''))->get_data()['data'];

        self::assertSame(50, $data['values']['general']['chunk_size']);
        self::assertSame(['legacy' => ['provider' => 'openai']], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_get_never_returns_a_retired_ai_key(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-predecessor-164-chars', 'model' => 'gpt-4o-mini'],
        ];

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['instructions' => ''], $data['values']['ai']);
        self::assertStringNotContainsString('sk-predecessor', (string) json_encode($data));
        self::assertArrayNotHasKey('ai.api_key', $data['secrets']);
    }

    public function test_patch_cannot_store_an_ai_key(): void
    {
        $response = $this->endpoint()->update($this->patch(['ai' => ['api_key' => 'sk-new', 'instructions' => 'Hi']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame(['ai.api_key' => 'unknown'], $response->get_error_data()['errors']);
        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
    }

    public function test_agent_access_is_off_until_an_administrator_turns_it_on(): void
    {
        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertSame(['enabled' => false], $data['values']['agent']);
        self::assertSame(AgentAccess::OFF, $data['agent']['state']);
        self::assertCount(8, $data['agent']['tools']);

        $on = $this->endpoint()->update($this->patch(['agent' => ['enabled' => true]]));
        self::assertInstanceOf(WP_REST_Response::class, $on);
        self::assertTrue($on->get_data()['data']['values']['agent']['enabled']);
        self::assertSame(AgentAccess::ON, $on->get_data()['data']['agent']['state']);
        self::assertSame(ToolCatalog::hash(), get_option(AgentAccess::OPTION), 'the opt-in names the tools');

        $off = $this->endpoint()->update($this->patch(['agent' => ['enabled' => false]]));
        self::assertInstanceOf(WP_REST_Response::class, $off);
        self::assertFalse($off->get_data()['data']['values']['agent']['enabled']);
        self::assertFalse(get_option(AgentAccess::OPTION));
    }

    public function test_agent_access_reads_off_once_the_tools_change_and_reset_forgets_it(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['agent' => ['enabled' => true]];
        $GLOBALS['wp_test_options'][AgentAccess::OPTION] = 'a hash of older tools';

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertFalse($data['values']['agent']['enabled']);
        self::assertSame(AgentAccess::TOOLS_CHANGED, $data['agent']['state']);

        $this->endpoint()->update($this->patch(['agent' => ['enabled' => true]]));
        $this->endpoint()->reset(new WP_REST_Request('POST', ''));
        self::assertFalse(get_option(AgentAccess::OPTION));
        self::assertSame(
            AgentAccess::OFF,
            $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data']['agent']['state'],
        );
    }

    public function test_agent_access_must_be_a_boolean(): void
    {
        $refused = $this->endpoint()->update($this->patch(['agent' => ['enabled' => 'yes']]));

        self::assertInstanceOf(WP_Error::class, $refused);
        self::assertFalse(get_option(AgentAccess::OPTION));
    }
}
