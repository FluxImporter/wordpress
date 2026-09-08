<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Settings\SettingsStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AiEndpoint extends BaseEndpoint
{
    /** A provider call can outlast a shared host's default 30 seconds. */
    public const TIME_LIMIT = 120;

    /** More than 500 fields is not a real feed. */
    private const MAX_SOURCE_FIELDS = 500;

    /** A source path longer than 200 characters is not a real path. */
    private const MAX_FIELD_LENGTH = 200;

    private const ENTITY_TYPES = ['post', 'user', 'term'];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AiClientFactory $factory,
        private readonly FieldMappingSuggester $suggester,
        private readonly SettingsStore $settings
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('ai/providers', ['methods' => 'GET', 'callback' => [$this, 'providers']]);
        $this->registerRoute('settings/ai/test', ['methods' => 'POST', 'callback' => [$this, 'testConnection']]);
        $this->registerRoute('ai/suggest-mappings', ['methods' => 'POST', 'callback' => [$this, 'suggestMappings']]);
    }

    public function providers(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success([
            'providers'  => $this->registry->describe(),
            'configured' => $this->factory->isConfigured(),
            'provider'   => $this->settings->ai()['provider'],
        ]);
    }

    public function testConnection(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body     = $this->jsonBody($request);
        $override = [];
        foreach (['provider', 'api_key', 'model'] as $key) {
            if (is_string($body[$key] ?? null) && '' !== $body[$key]) {
                $override[$key] = $body[$key];
            }
        }

        try {
            $client = $this->factory->create($override);
            $models = $client->listModels();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success([
            'ok'           => true,
            'models_count' => count($models),
            'model_listed' => in_array($client->model(), $models, true),
            'model'        => $client->model(),
        ]);
    }

    public function suggestMappings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body    = $this->jsonBody($request);
        $records = $this->listOfArrays($body['sample_records'] ?? null);
        $fields  = $this->listOfStrings($body['source_fields'] ?? null);
        if ([] === $records || [] === $fields) {
            return $this->error('invalid_request', 'Send at least one sample record and one source field.', 400);
        }
        $entityType = is_string($body['entity_type'] ?? null) ? $body['entity_type'] : 'post';
        if (! in_array($entityType, self::ENTITY_TYPES, true)) {
            return $this->error('invalid_request', 'Unknown entity type.', 400);
        }

        try {
            $client = $this->factory->create();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        }

        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default limit
            set_time_limit(self::TIME_LIMIT);
        }

        try {
            $result = $this->suggester->suggest(
                $client,
                $records,
                $fields,
                $entityType,
                is_string($body['post_type'] ?? null) ? $body['post_type'] : '',
                is_string($body['taxonomy'] ?? null) ? $body['taxonomy'] : '',
                $this->settings->ai()['instructions'],
            );
        } catch (AiBadResponseException $e) {
            return $this->error('ai_bad_response', $e->getMessage(), 502);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        return is_array($body) ? $body : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOfArrays(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function listOfStrings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (count($out) >= self::MAX_SOURCE_FIELDS) {
                break;
            }
            if (is_string($item) && '' !== $item && mb_strlen($item) <= self::MAX_FIELD_LENGTH) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
