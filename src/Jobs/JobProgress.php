<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * A job after a step (spec J7): its status (`JobStatus`), whether another step has work to do, and its counters
 * (EmDash's `Counters`).
 */
final class JobProgress
{
    /**
     * @param array<string, int> $counters
     */
    public function __construct(
        public readonly string $status,
        public readonly bool $more,
        public readonly array $counters
    ) {
    }
}
