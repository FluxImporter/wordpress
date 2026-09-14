<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\Uuid;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\ImporterRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportersEndpoint extends BaseEndpoint
{
    /** @var list<string> Fields that may be set on create/update (everything except server-managed cols). */
    private const WRITABLE = [
        'name', 'description', 'source_type', 'source_config', 'field_mapping',
        'entity_type', 'post_type', 'unique_field', 'status', 'settings',
    ];

    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly ImporterValidator $validator,
        private readonly FileResolver $resolver
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('importers', ['methods' => 'GET',  'callback' => [$this, 'list']]);
        $this->registerRoute('importers', ['methods' => 'POST', 'callback' => [$this, 'create']]);

        $item = 'importers/(?P<id>[0-9a-f-]{36})';
        $this->registerRoute($item, ['methods' => 'GET',       'callback' => [$this, 'get']]);
        $this->registerRoute($item, ['methods' => 'PUT,PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute($item, ['methods' => 'DELETE',    'callback' => [$this, 'delete']]);
        $this->registerRoute($item . '/publish', ['methods' => 'POST', 'callback' => [$this, 'publish']]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success($this->importers->all());
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->importers->find((string) $request->get_param('id'));
        if (null === $row) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        return $this->success($row);
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $name = (string) ($request->get_param('name') ?? '');
        if ('' === $name) {
            return $this->error('name_required', 'The "name" field is required', 400);
        }
        $data = $this->pickWritable($request->get_params());
        if ($this->resolver->namesAFilePath($data['source_config'] ?? null)) {
            return $this->pathRefused();
        }
        $data['id'] = Uuid::v4();
        $data['name'] = $name;
        $data['status'] = 'draft';
        $id = $this->importers->create($data);
        return $this->success($this->importers->find($id), 201);
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        $existing = $this->importers->find($id);
        if (null === $existing) {
            return $this->error('not_found', 'Importer not found', 404);
        }

        $patch = $this->pickWritable($request->get_params());
        if ($this->resolver->namesAFilePath($patch['source_config'] ?? null)) {
            return $this->pathRefused();
        }
        $merged = array_merge($existing, $patch);

        if ('published' === (string) ($merged['status'] ?? '')) {
            // The patch is clean by now, so a path here came off the stored row — one written
            // before this rule existed. Refusing keeps it from reaching a run.
            if ($this->resolver->namesAFilePath($merged['source_config'] ?? null)) {
                return $this->pathRefused();
            }
            $errors = $this->validator->validateForPublish($this->resolveForValidation($merged));
            if ([] !== $errors) {
                return $this->error('validation_failed', 'Importer is not valid', 422, ['errors' => $errors]);
            }
        }

        $this->importers->update($id, $patch);
        return $this->success($this->importers->find($id));
    }

    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        if (null === $this->importers->find($id)) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        $this->importers->delete($id);
        return $this->success(['deleted' => true]);
    }

    public function publish(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        $row = $this->importers->find($id);
        if (null === $row) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        // A stored path can only come from a row written before this rule existed, and
        // resolveForValidation() below would not notice one — resolve() returns such a config
        // untouched, which is the whole vulnerability. This is where such a row stops.
        if ($this->resolver->namesAFilePath($row['source_config'] ?? null)) {
            return $this->pathRefused();
        }
        $errors = $this->validator->validateForPublish($this->resolveForValidation($row));
        if ([] !== $errors) {
            return $this->error('validation_failed', 'Importer is not valid', 422, ['errors' => $errors]);
        }
        $this->importers->update($id, ['status' => 'published']);
        return $this->success($this->importers->find($id));
    }

    /**
     * The endpoint's own validation shape, so the wizard renders this beside any other
     * reason a save was refused, and the caller learns why rather than seeing the key
     * silently dropped.
     */
    private function pathRefused(): WP_Error
    {
        return $this->error(
            'validation_failed',
            'Importer is not valid',
            422,
            ['errors' => [
                'source_config' => 'A server file path is not accepted here. Upload the file and use its file_id.',
            ]],
        );
    }

    /**
     * @phpstan-param array<string, mixed> $params
     * @phpstan-return array<string, mixed>
     */
    private function pickWritable(array $params): array
    {
        return array_intersect_key($params, array_flip(self::WRITABLE));
    }

    /**
     * @phpstan-param array<string, mixed> $row
     * @phpstan-return array<string, mixed>
     */
    private function resolveForValidation(array $row): array
    {
        $config = $row['source_config'] ?? null;
        if (! is_array($config)) {
            return $row;
        }
        try {
            $row['source_config'] = $this->resolver->resolve($config);
        } catch (FileResolverException) {
            return $row;
        }
        return $row;
    }
}
