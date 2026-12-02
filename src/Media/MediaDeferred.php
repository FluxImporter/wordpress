<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use RuntimeException;

/**
 * The step has no time left for the record's next download (EmDash's `MediaDeferred`, spec I10): the step ends before
 * the record, which the next step processes again. What the record stored so far is in the URL map, so it is reused,
 * and what failed for good is carried (`$failed`, at most `MAX_CARRIED`), so the next step does not fetch it again and
 * defer at the same point (EmDash's `e.failed`; fix round 1, I2).
 */
final class MediaDeferred extends RuntimeException
{
    /** EmDash's `MAX_CARRIED_FAILURES`. */
    public const MAX_CARRIED = 50;

    /**
     * @param array<string, array{code: string, message: string}> $failed The step's failed downloads, by URL.
     */
    public function __construct(public readonly array $failed = [])
    {
        parent::__construct('No time left in this step for the next download');
    }
}
