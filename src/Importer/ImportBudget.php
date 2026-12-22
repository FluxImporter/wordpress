<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * A step's time and memory budget. Time runs on a steady clock (`hrtime()`), so a wall clock that steps (NTP, a resumed
 * VM, an admin changing the time) can neither cut a step short nor stretch it (EmDash #153). A step may also be given a
 * wall-clock stop time, the end of its lease less a margin, which ends it whatever budget is left (EmDash #155).
 */
final class ImportBudget
{
    public const MEMORY_THRESHOLD = 0.85;

    private ?float $startedAt = null;

    /** @var callable(): float The steady clock, in seconds. */
    private $nowFn;

    /** @var callable(): float The wall clock, in Unix seconds: read only against `$stopAt`. */
    private $wallFn;

    /** The step's wall-clock stop time, in Unix seconds, or null for none. */
    private ?float $stopAt = null;

    /** @var callable(): int */
    private $memFn;

    private int $memoryLimitBytes;

    /** How long one step may run: StepBudget::seconds() by default (spec S13). */
    private float $seconds;

    /** The step under way's seconds: `$seconds`, or less when its caller has less left (a scheduled tick). */
    private float $stepSeconds;

    /**
     * @param (callable(): float)|null $now              The steady clock, in seconds; `steadyNow()` by default.
     * @param (callable(): int)|null   $mem              Memory in use, in bytes.
     * @param int|null                 $memoryLimitBytes PHP's memory limit by default.
     * @param float|null               $seconds          `StepBudget::seconds()` by default.
     * @param (callable(): float)|null $wall             The wall clock, in Unix seconds; `microtime(true)` by default.
     */
    public function __construct(
        ?callable $now = null,
        ?callable $mem = null,
        ?int $memoryLimitBytes = null,
        ?float $seconds = null,
        ?callable $wall = null
    ) {
        $this->seconds = $seconds ?? StepBudget::seconds();
        $this->stepSeconds = $this->seconds;
        $this->nowFn = $now ?? static fn (): float => self::steadyNow();
        $this->wallFn = $wall ?? static fn (): float => microtime(true);
        $this->memFn = $mem ?? static fn (): int => memory_get_usage(true);
        $this->memoryLimitBytes = $memoryLimitBytes ?? self::detectMemoryLimit();
    }

    /**
     * The steady clock: `hrtime(true)` in seconds. It never goes back and doesn't follow changes to the wall clock.
     */
    public static function steadyNow(): float
    {
        $nanoseconds = hrtime(true);

        return false === $nanoseconds ? microtime(true) : $nanoseconds / 1e9;
    }

    /**
     * Starts a step of `$seconds`, the whole budget by default; a step given more than the budget still gets the
     * budget. `$stopAt` (Unix seconds) ends the step once the wall clock reaches it, whatever budget is left.
     */
    public function start(?float $seconds = null, ?float $stopAt = null): void
    {
        $this->startedAt = ($this->nowFn)();
        $this->stepSeconds = null === $seconds ? $this->seconds : min($this->seconds, max(0.0, $seconds));
        $this->stopAt = $stopAt;
    }

    public function exhausted(): bool
    {
        if (null === $this->startedAt) {
            return false;
        }
        if ($this->timeExhausted()) {
            return true;
        }

        return $this->memoryExhausted();
    }

    public function reason(): string
    {
        if ($this->memoryExhausted()) {
            return 'memory';
        }

        return 'time';
    }

    private function timeExhausted(): bool
    {
        if (null === $this->startedAt) {
            return false;
        }

        if ((($this->nowFn)() - $this->startedAt) > $this->stepSeconds) {
            return true;
        }

        return null !== $this->stopAt && ($this->wallFn)() >= $this->stopAt;
    }

    private function memoryExhausted(): bool
    {
        if ($this->memoryLimitBytes <= 0) {
            return false;
        }

        return ((($this->memFn)()) / $this->memoryLimitBytes) > self::MEMORY_THRESHOLD;
    }

    private static function detectMemoryLimit(): int
    {
        $raw = (string) ini_get('memory_limit');
        if ('-1' === $raw || '' === $raw) {
            return -1;
        }
        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g'     => $value * 1024 * 1024 * 1024,
            'm'     => $value * 1024 * 1024,
            'k'     => $value * 1024,
            default => $value,
        };
    }
}
