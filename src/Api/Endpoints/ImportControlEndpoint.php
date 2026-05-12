<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportControlEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly LogRepository $logs,
        private readonly ChunkQueueInterface $queue
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/pause/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handlePause']],
        );
        $this->registerRoute(
            'import/resume/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handleResume']],
        );
        $this->registerRoute(
            'import/cancel/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handleCancel']],
        );
    }

    public function handlePause(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->transition($request, fromStates: ['running'], to: 'paused');
    }

    public function handleResume(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->transition($request, fromStates: ['paused'], to: 'running');
    }

    public function handleCancel(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $result = $this->transition(
            $request,
            fromStates: ['pending', 'running', 'paused'],
            to: 'cancelled',
        );
        if (! ($result instanceof WP_Error)) {
            $this->queue->purge((string) $request->get_param('id'));
        }
        return $result;
    }

    /**
     * @param WP_REST_Request $request    Incoming REST request carrying the `id` route param.
     * @param list<string>    $fromStates Allowed source states for the transition.
     * @param string          $to         Target state to write into the log row.
     */
    private function transition(WP_REST_Request $request, array $fromStates, string $to): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            return $this->error('not_runnable', 'No active run for this importer', 409);
        }
        $current = (string) ($log['status'] ?? '');
        if (! in_array($current, $fromStates, true)) {
            return $this->error('invalid_state', "Cannot transition from {$current} to {$to}", 409);
        }
        $this->logs->update((int) $log['id'], ['status' => $to]);
        return $this->success([
            'status' => $to,
            'log_id' => (int) $log['id'],
        ]);
    }
}
