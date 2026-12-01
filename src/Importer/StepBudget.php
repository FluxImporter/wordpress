<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * How long one step of a job may run (spec S13, P5): 20 seconds, or PHP's `max_execution_time` less 8 seconds when
 * that is lower, and never under 5. One expression evaluation can take about a second, so a step checks the budget
 * after every record.
 */
final class StepBudget
{
    public const DEFAULT_SECONDS = 20.0;

    public const MIN_SECONDS = 5.0;

    /** Left for the request's own work after the step: writing the job, the response, shutdown. */
    public const RESERVE_SECONDS = 8;

    /**
     * @param int|null $maxExecutionTime PHP's limit in seconds, 0 for none; read from `max_execution_time` by default.
     */
    public static function seconds(?int $maxExecutionTime = null): float
    {
        $limit = $maxExecutionTime ?? (int) ini_get('max_execution_time');
        if ($limit <= 0) {
            return self::DEFAULT_SECONDS;
        }

        return max(self::MIN_SECONDS, min(self::DEFAULT_SECONDS, (float) ($limit - self::RESERVE_SECONDS)));
    }
}
