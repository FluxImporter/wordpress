<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * A named lock that one request holds at a time (spec C7).
 */
interface LockInterface
{
    /**
     * Takes the lock and returns the holder's token; null when another holder has it.
     */
    public function acquire(string $name): ?string;

    /**
     * Gives the lock up, if `$token` still holds it.
     */
    public function release(string $name, string $token): void;
}
