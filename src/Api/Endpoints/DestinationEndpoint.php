<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Destination\DestinationRegistry;
use WP_REST_Request;
use WP_REST_Response;

final class DestinationEndpoint extends BaseEndpoint
{
    public function __construct(private readonly DestinationRegistry $registry)
    {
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
        $types = get_post_types(['public' => true], 'objects');
        $rows = [];
        foreach ($types as $slug => $obj) {
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => $obj->label,
                'hierarchical' => $obj->hierarchical,
            ];
        }
        return $this->success($rows);
    }

    public function taxonomies(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        $rows = [];
        foreach ($taxonomies as $slug => $obj) {
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => $obj->label,
                'hierarchical' => $obj->hierarchical,
                'post_types'   => array_values($obj->object_type),
            ];
        }
        return $this->success($rows);
    }
}
