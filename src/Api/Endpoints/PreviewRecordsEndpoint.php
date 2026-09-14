<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Error;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Storage\FileResolver;
use JsonException;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewRecordsEndpoint extends BaseEndpoint
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly RecordFilter $filter
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('preview-records', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "type" field is required', 422);
        }
        $config = (array) ($request->get_param('config') ?? []);
        $limit = min((int) ($request->get_param('limit') ?? self::DEFAULT_LIMIT), self::MAX_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }

        try {
            // resolveFromRequest(), never resolve(): `path` is a filesystem path and this
            // config is request data, so honouring one would hand back any file the web
            // server can read. See FileResolver::resolveFromRequest().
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

        return $this->success(array_slice($records, 0, $limit));
    }
}
