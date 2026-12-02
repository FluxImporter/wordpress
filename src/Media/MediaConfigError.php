<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use RuntimeException;

/**
 * The site can't store media at all (EmDash's `media_config`, spec I11): every upload would fail, so the job fails.
 */
final class MediaConfigError extends RuntimeException
{
    public const CODE = 'media_config';
}
