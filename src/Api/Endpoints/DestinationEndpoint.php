<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Destination\DestinationRegistry;
use WP_REST_Request;
use WP_REST_Response;

final class DestinationEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly DestinationRegistry $registry,
        private readonly DestinationFields $fields
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('destinations', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('destinations/post-types', ['methods' => 'GET', 'callback' => [$this, 'postTypes']]);
        $this->registerRoute('destinations/taxonomies', ['methods' => 'GET', 'callback' => [$this, 'taxonomies']]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->registry->describe());
    }

    public function postTypes(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->fields->postTypes());
    }

    public function taxonomies(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->fields->taxonomies());
    }
}
