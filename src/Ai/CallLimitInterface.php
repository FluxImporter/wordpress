<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

/**
 * The hourly limit on AI mapping suggestions (EmDash `plugin/ai/rate-limit.ts`): each call is counted before it is
 * made, and a call the limit refuses is not made.
 */
interface CallLimitInterface
{
    /**
     * True when a call may be made, and it is counted.
     */
    public function take(): bool;
}
