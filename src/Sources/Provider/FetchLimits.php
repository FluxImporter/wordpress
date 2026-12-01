<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * The limits of one fetch step (spec U14-U15, plan P5; EmDash `FetchLimits`, `sources/fetcher.ts:19-34`).
 *
 * `maxBytes` is the upload limit. `connectSeconds` covers DNS, connecting, TLS and redirects until the response
 * headers, per step. `totalSeconds` is the whole fetch, summed over its steps; `usedSeconds` of it are gone before
 * this step. `stepSeconds` is the most this step may take. `yieldSeconds`, for a step a web request runs (slice 4,
 * spec C15), is when it stops early if the download can resume.
 */
final class FetchLimits
{
    public const CONNECT_SECONDS = 15;

    public const TOTAL_SECONDS = 120;

    public function __construct(
        public readonly int $maxBytes,
        public readonly float $stepSeconds,
        public readonly float $usedSeconds = 0.0,
        public readonly int $connectSeconds = self::CONNECT_SECONDS,
        public readonly int $totalSeconds = self::TOTAL_SECONDS,
        public readonly ?float $yieldSeconds = null
    ) {
    }

    /**
     * What is left of the total.
     */
    public function remainingSeconds(): float
    {
        return max(0.0, $this->totalSeconds - $this->usedSeconds);
    }

    /**
     * Whether this step ends with the total: running out of time then ends the fetch, not the step.
     */
    public function lastStep(): bool
    {
        return $this->remainingSeconds() <= $this->stepSeconds;
    }

    /**
     * How long this step may run: the step's length, or what is left of the total when that is less.
     */
    public function stepBudget(): float
    {
        return min($this->stepSeconds, $this->remainingSeconds());
    }

    /**
     * When, after the step's start, a resumable download stops to let a web request answer; null when it doesn't.
     */
    public function yieldAfter(): ?float
    {
        return null !== $this->yieldSeconds && $this->yieldSeconds < $this->stepBudget() ? $this->yieldSeconds : null;
    }
}
