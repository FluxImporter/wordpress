<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FilterRecordsEndpoint extends BaseEndpoint
{
    public function __construct(private readonly RecordFilter $filter)
    {
    }

    public function register(): void
    {
        $this->registerRoute('filter-records', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $records = $request->get_param('records');
        if (! is_array($records) || ! array_is_list($records)) {
            return $this->error('records_required', 'The "records" field must be a list', 400);
        }

        $filters = $request->get_param('filters') ?? [];
        if (! is_array($filters) || ! array_is_list($filters)) {
            return $this->error('invalid_filters', 'The "filters" field must be a list', 422);
        }

        $logic = (string) ($request->get_param('logic') ?? 'AND');

        /** @var list<array<string, mixed>> $records */
        /** @var list<array<string, mixed>> $filters */
        return $this->success($this->filter->apply($records, $filters, $logic));
    }
}
