<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * A job after a step (spec J7): its status (`JobStatus`), whether another step has work to do, its counters
 * (EmDash's `Counters`), and whether the step did nothing because another step holds the job (`busy`): a caller
 * stepping it in a loop then waits before it asks again.
 */
final class JobProgress
{
    /**
     * @param array<string, int> $counters
     */
    public function __construct(
        public readonly string $status,
        public readonly bool $more,
        public readonly array $counters,
        public readonly bool $busy = false
    ) {
    }
}
