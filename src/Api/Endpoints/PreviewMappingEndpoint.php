<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Error;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Storage\FileResolver;
use JsonException;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewMappingEndpoint extends BaseEndpoint
{
    private const DEFAULT_LIMIT = 3;
    private const MAX_LIMIT = 10;

    public function __construct(
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly RecordFilter $filter,
        private readonly MappingPreviewer $previewer
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('preview-mapping', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('source_type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "source_type" field is required', 422);
        }

        $mapping = $request->get_param('mapping');
        if (! is_array($mapping) || [] === $mapping) {
            return $this->error('mapping_required', 'The "mapping" field is required', 422);
        }

        $entityType = (string) ($request->get_param('entity_type') ?? '');
        if ('' === $entityType) {
            return $this->error('entity_type_required', 'The "entity_type" field is required', 422);
        }

        $config = (array) ($request->get_param('source_config') ?? []);
        $limit = min((int) ($request->get_param('limit') ?? self::DEFAULT_LIMIT), self::MAX_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }

        try {
            // resolveFromRequest(), never resolve(): `path` is a filesystem path and this
            // config is request data, so honouring one would hand back any file the web
            // server can read, both raw and mapped. See FileResolver::resolveFromRequest().
            $config  = $this->resolver->resolveFromRequest($config);
            $source  = $this->factory->create($type, $config);
            $records = $source->fetch();
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        } catch (SourceFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        } catch (RuntimeException | JsonException | Error $e) {
            // The two audited exception types above carry safe messages and pass through; everything
            // reading a source can throw beyond them gets one fixed message instead. RuntimeException
            // covers FilesystemReader, whose text is "Unable to read file: /absolute/path", and
            // XmlProcessorException; JsonException covers a malformed JSON file; \Error covers ordinary
            // input, since a CSV row with more columns than its header makes CsvSource's array_combine()
            // throw a ValueError. Each was a 500 before, and the first put a server path in the response.
            return $this->error('source_read_failed', 'That source could not be read.', 422);
        }

        $filters = $request->get_param('filters');
        if (is_array($filters) && array_is_list($filters) && [] !== $filters) {
            $logic = (string) ($request->get_param('filter_logic') ?? 'AND');
            /** @var list<array<string, mixed>> $filters */
            /** @var list<array<array-key, mixed>> $records */
            $records = $this->filter->apply($records, $filters, $logic);
        }

        $records = array_slice($records, 0, $limit);

        $out = [];
        foreach ($records as $record) {
            /** @var array<string, mixed> $record */
            $out[] = [
                'record' => $record,
                'mapped' => $this->previewer->preview($record, $mapping, $entityType),
            ];
        }

        return $this->success($out);
    }
}
