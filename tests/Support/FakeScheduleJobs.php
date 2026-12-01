<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Importer\JobException;
use FluxImporter\Schedules\ScheduleJobs;

/**
 * Jobs for the unit suite: each takes `$chunks` steps, and each step costs `$secondsPerStep` on the clock. Records
 * what each job was created from and who the current user was.
 */
final class FakeScheduleJobs implements ScheduleJobs
{
    /** @var array<int, array{templateId: string, body: string, options: array<string, mixed>, user: int}> */
    public array $created = [];

    /** @var array<int, int> Steps run, by job. */
    public array $steps = [];

    /** @var list<int> The current user at each step. */
    public array $stepUsers = [];

    /** @var array<int, string> A status a job ends with, by job, in place of `completed`. */
    public array $endWith = [];

    public ?JobException $refuse = null;

    public function __construct(
        private readonly FakeClock $clock,
        public int $chunks = 1,
        public float $secondsPerStep = 1.0
    ) {
    }

    public function create(string $templateId, string $path, array $options): int
    {
        if (null !== $this->refuse) {
            throw $this->refuse;
        }
        $id = count($this->created) + 1;
        $this->created[$id] = [
            'templateId' => $templateId,
            'body'       => (string) file_get_contents($path),
            'options'    => $options,
            'user'       => get_current_user_id(),
        ];
        $this->steps[$id] = 0;

        return $id;
    }

    public function step(int $jobId): ?string
    {
        if (! isset($this->steps[$jobId])) {
            return null;
        }
        $this->clock->advance($this->secondsPerStep);
        $this->stepUsers[] = get_current_user_id();
        $this->steps[$jobId]++;
        if ($this->steps[$jobId] < $this->chunks) {
            return 'running';
        }

        return $this->endWith[$jobId] ?? 'completed';
    }
}
