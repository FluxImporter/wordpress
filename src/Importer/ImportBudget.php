<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ImportBudget
{
    public const MEMORY_THRESHOLD = 0.85;

    private ?float $startedAt = null;

    /** @var callable(): float */
    private $nowFn;

    /** @var callable(): int */
    private $memFn;

    private int $memoryLimitBytes;

    /** How long one step may run: StepBudget::seconds() by default (spec S13). */
    private float $seconds;

    /**
     * @param (callable(): float)|null $now
     * @param (callable(): int)|null   $mem
     */
    public function __construct(
        ?callable $now = null,
        ?callable $mem = null,
        ?int $memoryLimitBytes = null,
        ?float $seconds = null
    ) {
        $this->seconds = $seconds ?? StepBudget::seconds();
        $this->nowFn = $now ?? static fn (): float => microtime(true);
        $this->memFn = $mem ?? static fn (): int => memory_get_usage(true);
        $this->memoryLimitBytes = $memoryLimitBytes ?? self::detectMemoryLimit();
    }

    public function start(): void
    {
        $this->startedAt = ($this->nowFn)();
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

        return (($this->nowFn)() - $this->startedAt) > $this->seconds;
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
