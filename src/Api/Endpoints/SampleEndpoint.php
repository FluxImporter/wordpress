<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\SourcePaths;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\Problem;
use FluxImporter\Template\TemplateValidator;
use InvalidArgumentException;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/sample` (Task 15, spec §7; EmDash's `sources/sample`): the first records of an upload or of a
 * saved source's last fetch, read with the template's `source` block by the job's own readers, and the keys a mapping
 * can name in them. The New import wizard shows them on Source and Map and sends them to the AI routes.
 */
final class SampleEndpoint extends BaseEndpoint
{
    /** EmDash's `SAMPLE_MAX`. */
    public const SAMPLE_MAX = 20;

    /** EmDash's `PATHS_MAX_COUNT` and `PATHS_MAX_DEPTH` (`sources/paths.ts`). */
    private const PATHS_MAX = 1000;
    private const DEPTH_MAX = 32;

    public function __construct(
        private readonly ReaderFactory $readers,
        private readonly TemplateValidator $validator,
        private readonly FileRepository $files,
        private readonly SourceRepository $sources,
        private readonly StagedFiles $staged
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('sample', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $source = $this->sourceBlock($request);
        $problems = $this->sourceProblems($source);
        if ([] !== $problems) {
            return $this->error('invalid_source', 'The source block is invalid', 400, ['problems' => $problems]);
        }
        $path = $this->path($request);
        if ($path instanceof WP_Error) {
            return $path;
        }
        $n = $request->get_param('n');
        $n = is_numeric($n) ? max(1, min(self::SAMPLE_MAX, (int) $n)) : self::SAMPLE_MAX;
        $options = [];
        $delimiter = $request->get_param('delimiter');
        if (is_string($delimiter) && '' !== $delimiter) {
            $options['delimiter'] = $delimiter;
        }
        $format = is_string($source['format'] ?? null) ? $source['format'] : 'csv';
        try {
            $reader = $this->readers->for($format);
        } catch (InvalidArgumentException) {
            return $this->error('invalid_source', 'No reader for the format', 400);
        }

        $records = [];
        $more = false;
        foreach ($reader->records($path, $source, $options) as $value) {
            if ($value instanceof ReaderError) {
                if ($value->fatal) {
                    $status = 'too_large' === $value->code ? 413 : 422;
                    return $this->error('source_error', $value->message, $status, ['reason' => $value->code]);
                }
                continue;
            }
            if (count($records) >= $n) {
                $more = true;
                break;
            }
            $records[] = $value;
        }

        return new WP_REST_Response([
            'columns' => self::columns($records, $format),
            'records' => $records,
            'more'    => $more,
        ]);
    }

    /**
     * The request's `source` block, its objects kept as the validator reads them.
     *
     * @param  WP_REST_Request<array<string, mixed>> $request
     * @return array<string, mixed>
     */
    private function sourceBlock(WP_REST_Request $request): array
    {
        $source = $request->get_param('source');

        return is_array($source) && ! array_is_list($source) ? $source : ['format' => 'csv'];
    }

    /**
     * The problems of the `source` block, as a template holding it would have them.
     *
     * @param  array<string, mixed> $source
     * @return list<string>
     */
    private function sourceProblems(array $source): array
    {
        $template = ['version' => 1, 'source' => $source, 'key' => ['from' => 'id'], 'fields' => new stdClass()];
        $problems = $this->validator->validate(JsonValue::decodeTemplate(JsonValue::encode($template)));

        return array_values(array_map(
            'strval',
            array_filter($problems, static fn (Problem $p): bool => str_starts_with($p->path, 'source')),
        ));
    }

    /**
     * The file to read: the upload `fileId`, or the last fetch of the saved source `sourceId`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function path(WP_REST_Request $request): string|WP_Error
    {
        $sourceId = $request->get_param('sourceId');
        if (is_string($sourceId) && '' !== $sourceId) {
            $row = $this->sources->find($sourceId);
            if (null === $row) {
                return $this->error('source_not_found', 'sourceId names no source', 404);
            }
            $fetch = $row['lastFetch'];
            $path = $fetch instanceof LastFetch ? $this->staged->path($fetch->stagedId) : null;

            return null === $path
                ? $this->error('not_fetched', 'The source has no fetched file; fetch it first', 409)
                : $path;
        }
        $fileId = $request->get_param('fileId');
        $file = is_numeric($fileId) ? $this->files->find((int) $fileId) : null;
        if (null === $file || ! is_file((string) $file['path'])) {
            return $this->error('file_not_found', 'fileId names no uploaded file', 404);
        }

        return (string) $file['path'];
    }

    /**
     * One column per key: CSV and XLSX the record's columns in order; JSON, JSON Lines and XML the distinct paths in
     * first-seen order (EmDash's `collectPaths`). Each holds one value per record, null where it has none.
     *
     * @param  list<mixed> $records
     * @return list<array{key: string, values: list<mixed>}>
     */
    private static function columns(array $records, string $format): array
    {
        $keys = [];
        foreach ($records as $record) {
            if (SourcePaths::isFlat($format)) {
                foreach (array_keys(self::object($record) ?? []) as $key) {
                    $keys[(string) $key] = true;
                }
                continue;
            }
            self::walk(self::object($record) ?? [], '', 0, 'xml' === $format ? '/' : '.', $format, $keys);
            if (count($keys) >= self::PATHS_MAX) {
                break;
            }
        }
        $columns = [];
        foreach (array_slice(array_keys($keys), 0, self::PATHS_MAX) as $key) {
            $key = (string) $key;
            $columns[] = [
                'key'    => $key,
                'values' => array_map(
                    static fn (mixed $record): mixed => SourcePaths::resolve($record, $key, $format),
                    $records,
                ),
            ];
        }

        return $columns;
    }

    /**
     * Adds the paths of one record: nested objects are walked; arrays and scalars are leaves. A JSON key holding a
     * dot can't be addressed and is left out; XML lists attributes and text elements, `#text` implied.
     *
     * @param array<string, mixed> $object The record, or an object in it.
     * @param string               $prefix The object's own path, '' for the record.
     * @param int                  $depth  How deep the object is.
     * @param string               $sep    The path separator: '.' or, for XML, '/'.
     * @param string               $format The source's format.
     * @param array<string, true>  $keys   The paths found so far.
     */
    private static function walk(
        array $object,
        string $prefix,
        int $depth,
        string $sep,
        string $format,
        array &$keys
    ): void {
        foreach ($object as $key => $value) {
            if (count($keys) >= self::PATHS_MAX) {
                return;
            }
            $key = (string) $key;
            if ('#text' === $key || ('xml' !== $format && str_contains($key, '.'))) {
                continue;
            }
            $path = '' === $prefix ? $key : $prefix . $sep . $key;
            $child = self::object($value);
            if (null === $child || $depth + 1 >= self::DEPTH_MAX) {
                $keys[$path] = true;
                continue;
            }
            if ('xml' === $format && self::isTextElement($child)) {
                $keys[$path] = true;
            }
            self::walk($child, $path, $depth + 1, $sep, $format, $keys);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            return [];
        }
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $object
     */
    private static function isTextElement(array $object): bool
    {
        foreach (array_keys($object) as $key) {
            if ('#text' !== $key && ! str_starts_with((string) $key, '@')) {
                return false;
            }
        }

        return true;
    }
}
