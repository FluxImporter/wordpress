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
use FluxImporter\Template\TemplateValidator;
use JsonException;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AiEndpoint extends BaseEndpoint
{
    /** A provider call can outlast a shared host's default 30 seconds. */
    public const TIME_LIMIT = 120;

    /** Seconds Detect with AI keeps back from `TIME_LIMIT` to answer before the host stops the request. */
    public const DEADLINE_MARGIN = 15;

    /** EmDash `PATHS_MAX_COUNT`: more keys than this are not matched or sent. */
    private const MAX_SOURCE_FIELDS = 1000;

    private const ENTITY_TYPES = ['post', 'user', 'term'];

    private const FORMATS = ['csv', 'json', 'jsonl', 'xml', 'xlsx'];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AiClientFactory $factory,
        private readonly FieldMappingSuggester $suggester,
        private readonly SettingsStore $settings,
        private readonly SourceFactory $sources,
        private readonly FileResolver $resolver,
        private readonly SetupDetector $detector,
        private readonly SourceFieldPaths $paths,
        private readonly TemplateValidator $validator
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

    /**
     * `ai/suggest-mappings` (parity slice 13): the AI's suggestion for the fields the Map step's draft leaves empty,
     * as template field mappings. Provider failures are warning codes on a 200 answer, as on EmDash; only a malformed
     * request is an error.
     */
    public function suggestMappings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->jsonBody($request);
        $target = is_array($body['target'] ?? null) ? $body['target'] : [];
        $entity = is_string($target['entity'] ?? null) ? $target['entity'] : '';
        if (! in_array($entity, self::ENTITY_TYPES, true)) {
            return $this->error('invalid_request', 'Unknown entity type.', 400);
        }
        $sample = is_array($body['sample'] ?? null) ? $body['sample'] : [];
        $format = is_string($sample['format'] ?? null) ? $sample['format'] : 'csv';
        if (! in_array($format, self::FORMATS, true)) {
            return $this->error('invalid_request', 'Unknown source format.', 400);
        }
        $keys = $this->listOfStrings($sample['keys'] ?? null);
        $records = array_slice($this->listOfArrays($sample['records'] ?? null), 0, FieldMappingSuggester::SAMPLE_MAX);
        if ([] === $keys) {
            return $this->error('invalid_request', 'Send the sample\'s keys.', 400);
        }
        $draft = is_array($body['template'] ?? null) ? $body['template'] : [];
        $custom = [];
        foreach ($this->listOfStrings($body['custom'] ?? null) as $key) {
            if (str_contains($key, ':') && null === $this->validator->writableTargetProblem($key, $entity)) {
                $custom[] = $key;
            }
        }
        $keyColumn = is_string($body['key_column'] ?? null) && in_array($body['key_column'], $keys, true)
            ? $body['key_column']
            : null;

        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default limit
            set_time_limit(self::TIME_LIMIT);
        }

        $answer = $this->suggester->suggest(
            [
                'entity' => $entity,
                'postType' => is_string($target['postType'] ?? null) ? $target['postType'] : 'post',
                'taxonomy' => is_string($target['taxonomy'] ?? null) ? $target['taxonomy'] : '',
            ],
            $draft,
            array_values(array_unique($custom)),
            $keyColumn,
            ['format' => $format, 'keys' => $keys, 'records' => $records],
        );
        // An empty mapping list is a JSON object, as a template's `fields` is.
        $answer['template']['fields'] = (object) $answer['template']['fields'];

        return $this->success($answer);
    }

    /**
     * Only the records fetched below — and the field paths derived from them — ever
     * reach the prompt; the source config (auth headers included) is used solely to
     * fetch those records and never travels any further.
     */
    public function detectSetup(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        // The limit first, and the deadline from it: reading the source counts against both.
        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default
            set_time_limit(self::TIME_LIMIT);
        }
        $deadline = microtime(true) + self::TIME_LIMIT - self::DEADLINE_MARGIN;
        $body = $this->jsonBody($request);
        // The New import wizard (Task 15) sends the records it sampled with the template's own readers, as it does
        // for suggest-mappings; nothing else of the source travels. `record_path_set` says its records path already
        // picked them out, so the model is not asked for one.
        $sampled = $this->listOfArrays($body['sample_records'] ?? null);
        if ([] !== $sampled) {
            return $this->detectFrom(
                array_slice($sampled, 0, SetupDetector::MAX_RECORDS),
                true === ($body['record_path_set'] ?? false),
                $deadline,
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

        return $this->detectFrom($records, $this->hasRecordPath($config), $deadline, $client);
    }

    /**
     * Asks the provider what the records are and how to import them.
     *
     * @param list<array<string, mixed>> $records         The records.
     * @param bool                       $recordPathIsSet Whether a records path already picked them out.
     * @param float                      $deadline        When the route must answer (StructuredCompletion).
     * @param AiClientInterface|null     $client          The provider, when already made.
     */
    private function detectFrom(
        array $records,
        bool $recordPathIsSet,
        float $deadline,
        ?AiClientInterface $client = null
    ): WP_REST_Response|WP_Error {
        if (null === $client) {
            try {
                $client = $this->factory->create();
            } catch (AiNotConfiguredException $e) {
                return $this->error('ai_not_configured', $e->getMessage(), 409);
            }
        }

        try {
            $result = $this->detector->detect(
                $client,
                $records,
                $this->paths->collect($records),
                $this->paths->scalarPaths($records),
                $recordPathIsSet,
                $this->settings->ai()['instructions'],
                $deadline,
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
            // A key starting with NUL can't be a PHP property name, so the payload couldn't hold it.
            if (is_string($item) && '' !== $item && ! str_starts_with($item, "\0")) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
