<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Storage\FileResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewRecordsEndpoint extends BaseEndpoint
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver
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
            $config = $this->resolver->resolve($config);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        try {
            $source = $this->factory->create($type, $config);
        } catch (SourceFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        return $this->success(array_slice($source->fetch(), 0, $limit));
    }
}
