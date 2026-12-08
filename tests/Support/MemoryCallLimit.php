<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Ai\CallLimitInterface;

/**
 * The AI call limit in memory, for the unit suite: `AiRateLimit`'s contract without the options table.
 */
final class MemoryCallLimit implements CallLimitInterface
{
    public int $taken = 0;

    public function __construct(private readonly int $allowed = 30)
    {
    }

    public function take(): bool
    {
        if ($this->taken >= $this->allowed) {
            return false;
        }
        ++$this->taken;

        return true;
    }
}
