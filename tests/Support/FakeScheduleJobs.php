<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Schedules\ScheduleJobs;

/**
 * Jobs for the unit suite: each takes `$chunks` steps, and each step costs `$secondsPerStep` on the clock, or the
 * seconds it is given when that is less (the chunk pauses there, as `ImportBudget` makes it). A template runs one job
 * at a time, as the runner's real jobs do. Records what each job was created from (the source's fetched file, through
 * `$fetchOf`), who the current user was, and each step's budget.
 */
final class FakeScheduleJobs implements ScheduleJobs
{
    /** @var array<int, array{templateId: string, body: string, options: array<string, mixed>, user: int, createdAt: string, launch: ?string, fetched: ?array{sha256: string, stagedId: string}}> */
    public array $created = [];

    /** @var array<int, int> Steps run, by job. */
    public array $steps = [];

    /** @var list<int> The current user at each step. */
    public array $stepUsers = [];

    /** @var list<float> The seconds each step was given. */
    public array $budgets = [];

    /** @var array<int, string> A status a job ends with, by job, in place of `completed`. */
    public array $endWith = [];

    /** @var array<int, string> What `verdict()` answers, by job: `empty_feed` or `missing_refused`. */
    public array $verdicts = [];

    /** @var array<int, true> The jobs that ended. */
    public array $ended = [];

    public ?JobException $refuse = null;

    /** @var (Closure(string): void)|null Runs as `create()` starts, with the template's id. */
    public ?Closure $onCreate = null;

    /** How many times the tick cleared dry runs. */
    public int $clears = 0;

    /** How many times the tick asked for retention (parity slice 7). */
    public int $prunes = 0;

    /** @var list<string> What the tick asked for, in order: `step`, `rollbacks <seconds>`, `prune <seconds>`. */
    public array $calls = [];

    /** Whether a rollback is left unfinished after the tick steps the rollbacks (WordPress Ruling 31). */
    public bool $rollbacksLeft = false;

    /** Whether an unfinished rollback waits for the tick, before it runs (WordPress Ruling 31). */
    public bool $rollbacksWaiting = false;

    /** Whether retention is due at this tick. */
    public bool $retentionDue = false;

    /**
     * @param (Closure(JobSource): ?array{path: string, sha256: string, stagedId: string})|null $fetchOf The source's
     *        fetched file.
     */
    public function __construct(
        private readonly FakeClock $clock,
        public int $chunks = 1,
        public float $secondsPerStep = 1.0,
        private readonly ?Closure $fetchOf = null
    ) {
    }

    public function create(string $templateId, JobSource $source, array $options): int
    {
        if (null !== $this->onCreate) {
            ($this->onCreate)($templateId);
        }
        if (null !== $this->refuse) {
            throw $this->refuse;
        }
        if (null !== $this->active($templateId)) {
            throw new JobException('job_in_progress', 'A job of this template is already pending', 409);
        }
        $fetch = null === $this->fetchOf ? null : ($this->fetchOf)($source);
        if (null === $fetch) {
            throw new JobException('not_fetched', 'The source has no fetched file; fetch it first', 409);
        }
        $launch = $options['launch'] ?? null;
        unset($options['launch']);

        $id = $this->add(
            $templateId,
            (string) file_get_contents($fetch['path']),
            $options,
            gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->clock->now),
            is_string($launch) ? $launch : null,
        );
        $this->created[$id]['fetched'] = ['sha256' => $fetch['sha256'], 'stagedId' => $fetch['stagedId']];

        return $id;
    }

    /**
     * A job of the template made elsewhere (the wizard, or a request that died before recording it), and its id.
     */
    public function seed(string $templateId, string $createdAt, ?string $launch = null): int
    {
        return $this->add($templateId, '', [], $createdAt, $launch);
    }

    public function step(int $jobId, float $seconds): ?string
    {
        if (! isset($this->steps[$jobId])) {
            return null;
        }
        $this->budgets[] = $seconds;
        $this->calls[] = 'step';
        $this->clock->advance(min($this->secondsPerStep, $seconds));
        $this->stepUsers[] = get_current_user_id();
        $this->steps[$jobId]++;
        if ($this->steps[$jobId] < $this->chunks) {
            return 'running';
        }
        $this->ended[$jobId] = true;

        return $this->endWith[$jobId] ?? 'completed';
    }

    public function active(string $templateId): ?array
    {
        foreach ($this->created as $id => $job) {
            if ($templateId === $job['templateId'] && ! isset($this->ended[$id])) {
                return ['id' => $id, 'createdAt' => $job['createdAt'], 'launch' => $job['launch']];
            }
        }

        return null;
    }

    public function fetched(int $jobId): ?array
    {
        return $this->created[$jobId]['fetched'] ?? null;
    }

    public function verdict(int $jobId): ?string
    {
        return isset($this->ended[$jobId]) ? ($this->verdicts[$jobId] ?? null) : null;
    }

    public function clearDryRuns(): void
    {
        ++$this->clears;
    }

    public function prune(float $seconds): void
    {
        ++$this->prunes;
        $this->calls[] = sprintf('prune %.1f', $seconds);
    }

    public function waiting(): array
    {
        return ['rollbacks' => $this->rollbacksWaiting, 'retention' => $this->retentionDue];
    }

    public function stepRollbacks(float $seconds): bool
    {
        $this->calls[] = sprintf('rollbacks %.1f', $seconds);

        return $this->rollbacksLeft;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function add(string $templateId, string $body, array $options, string $createdAt, ?string $launch): int
    {
        $id = count($this->created) + 1;
        $this->created[$id] = [
            'templateId' => $templateId,
            'body'       => $body,
            'options'    => $options,
            'user'       => get_current_user_id(),
            'createdAt'  => $createdAt,
            'launch'     => $launch,
            'fetched'    => null,
        ];
        $this->steps[$id] = 0;

        return $id;
    }
}
