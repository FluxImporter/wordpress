<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FileDeleteEndpoint extends BaseEndpoint
{
    public function __construct(private readonly FileRepository $files)
    {
    }

    public function register(): void
    {
        $this->registerRoute('files/(?P<id>\d+)', ['methods' => 'DELETE', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $row = $this->files->find($id);
        if (null === $row) {
            return $this->error('not_found', 'File not found', 404);
        }
        wp_delete_file((string) $row['path']);
        $this->files->delete($id);
        return $this->success(['deleted' => true]);
    }
}
