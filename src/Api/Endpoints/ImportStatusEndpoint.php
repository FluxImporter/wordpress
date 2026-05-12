<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportStatusEndpoint extends BaseEndpoint
{
    public function __construct(private readonly LogRepository $logs)
    {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/status/(?P<id>\d+)',
            ['methods' => 'GET', 'callback' => [$this, 'handle']],
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $logId = (int) $request->get_param('id');
        $row = $this->logs->find($logId);
        if (null === $row) {
            return $this->error('log_not_found', 'Log not found', 404);
        }
        return $this->success($row);
    }
}
