<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use RuntimeException;

/**
 * The step has no time left for the record's next download (EmDash's `MediaDeferred`, spec I10): the step ends before
 * the record, which the next step processes again. What the record stored so far is in the URL map, so it is reused.
 */
final class MediaDeferred extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No time left in this step for the next download');
    }
}
