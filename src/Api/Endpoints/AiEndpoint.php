<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Error;
use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\AiClientInterface;
use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\Exceptions\AiSampleException;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Ai\SetupDetector;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\SourceFieldPaths;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\FileResolver;
use JsonException;
use RuntimeException;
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
        private readonly SettingsStore $settings,
        private readonly SourceFactory $sources,
        private readonly FileResolver $resolver,
        private readonly SetupDetector $detector,
        private readonly SourceFieldPaths $paths
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('ai/providers', ['methods' => 'GET', 'callback' => [$this, 'providers']]);
        $this->registerRoute('settings/ai/test', ['methods' => 'POST', 'callback' => [$this, 'testConnection']]);
        $this->registerRoute('ai/suggest-mappings', ['methods' => 'POST', 'callback' => [$this, 'suggestMappings']]);
        $this->registerRoute('ai/detect-setup', ['methods' => 'POST', 'callback' => [$this, 'detectSetup']]);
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
     * Only the records fetched below — and the field paths derived from them — ever
     * reach the prompt; the source config (auth headers included) is used solely to
     * fetch those records and never travels any further.
     */
    public function detectSetup(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->jsonBody($request);
        // The New import wizard (Task 15) sends the records it sampled with the template's own readers, as it does
        // for suggest-mappings; nothing else of the source travels. `record_path_set` says its records path already
        // picked them out, so the model is not asked for one.
        $sampled = $this->listOfArrays($body['sample_records'] ?? null);
        if ([] !== $sampled) {
            return $this->detectFrom(
                array_slice($sampled, 0, SetupDetector::MAX_RECORDS),
                true === ($body['record_path_set'] ?? false),
            );
        }
        $type = is_string($body['type'] ?? null) ? $body['type'] : '';
        if ('' === $type) {
            return $this->error('invalid_request', 'Choose a source type first.', 400);
        }

        try {
            $client = $this->factory->create();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        }

        try {
            // resolveFromRequest(), never resolve(): the config is request data, and this route
            // sends what it reads to a third-party provider. See FileResolver::resolveFromRequest().
            $config  = $this->resolver->resolveFromRequest(is_array($body['config'] ?? null) ? $body['config'] : []);
            $source  = $this->sources->create($type, $config);
            $records = array_values(array_filter($source->fetch(), 'is_array'));
            $records = array_slice($records, 0, SetupDetector::MAX_RECORDS);
        } catch (FileResolverException | SourceFactoryException $e) {
            return $this->error('invalid_request', $e->getMessage(), 400);
        } catch (RuntimeException | JsonException | Error $e) {
            // \Error is caught alongside the two audited exception types — whose own messages are safe
            // and pass through above — because reading a source throws Error subclasses on ordinary
            // input: any CSV row with more columns than its header makes CsvSource's array_combine()
            // throw a ValueError, and a filter-supplied source class with a different constructor
            // signature throws an ArgumentCountError. Either would otherwise be a WP fatal, which under
            // WP_DEBUG prints the absolute path this fixed message exists to hide.
            return $this->error('invalid_request', 'That source could not be read.', 400);
        }

        if ([] === $records) {
            return $this->error('invalid_request', 'That source returned no records to read.', 400);
        }

        return $this->detectFrom($records, $this->hasRecordPath($config), $client);
    }

    /**
     * Asks the provider what the records are and how to import them.
     *
     * @param list<array<string, mixed>> $records
     */
    private function detectFrom(
        array $records,
        bool $recordPathIsSet,
        ?AiClientInterface $client = null
    ): WP_REST_Response|WP_Error {
        if (null === $client) {
            try {
                $client = $this->factory->create();
            } catch (AiNotConfiguredException $e) {
                return $this->error('ai_not_configured', $e->getMessage(), 409);
            }
        }

        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default
            set_time_limit(self::TIME_LIMIT);
        }

        try {
            $result = $this->detector->detect(
                $client,
                $records,
                $this->paths->collect($records),
                $this->paths->scalarPaths($records),
                $recordPathIsSet,
                $this->settings->ai()['instructions'],
            );
        } catch (AiSampleException $e) {
            // The sample could not be encoded, so no prompt was built and no request left the site.
            // The message is fixed: the exception's own text describes the source, not the model.
            return $this->error('invalid_request', 'That source could not be summarized for the model.', 400);
        } catch (AiBadResponseException $e) {
            return $this->error('ai_bad_response', $e->getMessage(), 502);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success($result);
    }

    /**
     * Whether the resolved source config already applies a record path.
     *
     * Both source branches extract through the configured path before returning records
     * (`FileSource::fetchJson()`, `ApiSource::fetchOnce()`), so once one is set the sample
     * the model sees is the unwrapped list and the wrapper is not in it. The detector is
     * told, rather than left to guess from a sample that cannot show it.
     *
     * The camelCase aliases are listed because `FileSource` reads them in preference to
     * the snake_case keys, so an importer stored with one would otherwise look pathless.
     *
     * @param array<string, mixed> $config
     */
    private function hasRecordPath(array $config): bool
    {
        foreach (['data_path', 'dataPath', 'element_path', 'recordPath'] as $key) {
            $value = $config[$key] ?? null;
            if (is_string($value) && '' !== $value) {
                return true;
            }
        }
        return false;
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
