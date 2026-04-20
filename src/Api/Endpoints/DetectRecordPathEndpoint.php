<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\DetectorFactoryException;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Storage\FileResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class DetectRecordPathEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly DetectorFactory $factory,
        private readonly FileResolver $resolver
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('detect-record-path', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "type" field is required', 422);
        }
        $config = (array) ($request->get_param('config') ?? []);

        try {
            $config = $this->resolver->resolve($config);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        try {
            $detector = $this->factory->create($type, $config);
        } catch (DetectorFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        return $this->success($detector->detect($config));
    }
}
