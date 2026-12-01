<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Schedules\LockInterface;

/**
 * Locks in memory, for the unit suite: `OptionLock`'s contract without the options table.
 */
final class MemoryLock implements LockInterface
{
    /** @var array<string, string> */
    public array $held = [];

    /** @var list<string> Every name asked for, in order. */
    public array $asked = [];

    public function acquire(string $name): ?string
    {
        $this->asked[] = $name;
        if (isset($this->held[$name])) {
            return null;
        }
        $token = bin2hex(random_bytes(8));
        $this->held[$name] = $token;

        return $token;
    }

    public function release(string $name, string $token): void
    {
        if (($this->held[$name] ?? null) === $token) {
            unset($this->held[$name]);
        }
    }
}
