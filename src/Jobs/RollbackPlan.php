<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * What a rollback does or would do (spec R11; EmDash `planOf`): the four tiles of the rollback dialog, entries to
 * delete, to restore and to bring back, and entries kept because they changed since, are locked or failed; plus the
 * entries already gone.
 */
final class RollbackPlan
{
    public function __construct(
        public readonly int $toDelete,
        public readonly int $toRestore,
        public readonly int $toBringBack,
        public readonly int $kept,
        public readonly int $gone = 0
    ) {
    }

    /**
     * The plan a rollback job's counters and `stats.undo` give.
     *
     * @param array<string, mixed> $job A job row (`JobRepository::find()`) or view.
     */
    public static function ofJob(array $job): self
    {
        $counters = JobCounters::of(is_array($job['counters'] ?? null) ? $job['counters'] : []);
        $undo = is_array($job['stats']['undo'] ?? null) ? $job['stats']['undo'] : [];

        return new self(
            (int) ($undo['deleted'] ?? 0),
            (int) ($undo['restored'] ?? 0),
            (int) ($undo['recovered'] ?? 0),
            $counters['conflict'] + $counters['failed'] + $counters['locked'],
            $counters['unchanged'],
        );
    }

    /**
     * The entries the rollback changes.
     */
    public function changes(): int
    {
        return $this->toDelete + $this->toRestore + $this->toBringBack;
    }

    /**
     * Every entry the rollback looked at.
     */
    public function found(): int
    {
        return $this->changes() + $this->kept + $this->gone;
    }

    /**
     * @return array{toDelete: int, toRestore: int, toBringBack: int, kept: int, gone: int}
     */
    public function toArray(): array
    {
        return [
            'toDelete' => $this->toDelete,
            'toRestore' => $this->toRestore,
            'toBringBack' => $this->toBringBack,
            'kept' => $this->kept,
            'gone' => $this->gone,
        ];
    }
}
