<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;

/**
 * A clock the tests move by hand, in seconds. The fetch runner, the URL provider and `FakeServer` all read it, so a
 * slow download or a step that runs out of time costs no real time.
 */
final class FakeClock
{
    public function __construct(public float $now = 1_700_000_000.0)
    {
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * @return Closure(): float
     */
    public function reader(): Closure
    {
        return fn (): float => $this->now;
    }
}
