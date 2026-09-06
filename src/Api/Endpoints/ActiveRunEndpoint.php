<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Exposes the in-flight run for an importer so a reloaded admin page can resume it.
 *
 * Unlike ImportStatusEndpoint — which is keyed by the numeric log id a fresh page has no way to
 * know — this is keyed by the importer id, matching prepare/pause/resume/cancel.
 */
final class ActiveRunEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/active/(?P<id>[a-z0-9-]+)',
            ['methods' => 'GET', 'callback' => [$this, 'handle']],
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        if (null === $this->importers->find($importerId)) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            // An absent run is a normal state, not an error.
            return $this->success(null);
        }

        $stats = is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $cursor = is_array($stats['cursor'] ?? null) ? $stats['cursor'] : [];

        // $wpdb returns every column as a string; cast here so the client gets real numbers.
        return $this->success([
            'log_id'        => (int) $log['id'],
            'status'        => (string) ($log['status'] ?? ''),
            'total_records' => (int) ($log['total_records'] ?? 0),
            'total_chunks'  => (int) ($log['total_chunks'] ?? 0),
            'chunk_index'   => (int) ($cursor['chunk_index'] ?? 0),
            'resume_offset' => (int) ($cursor['resume_offset'] ?? 0),
            'stats'         => $stats,
            'started_at'    => $log['started_at'] ?? null,
        ]);
    }
}
