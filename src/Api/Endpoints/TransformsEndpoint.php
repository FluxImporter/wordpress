<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Importer\MappingTransforms;
use WP_REST_Request;
use WP_REST_Response;

final class TransformsEndpoint extends BaseEndpoint
{
    public function __construct(private readonly MappingTransforms $transforms)
    {
    }

    public function register(): void
    {
        $this->registerRoute('transforms', ['methods' => 'GET', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success($this->transforms->names());
    }
}
