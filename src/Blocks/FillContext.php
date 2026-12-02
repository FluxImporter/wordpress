<?php

declare(strict_types=1);

namespace FluxImporter\Blocks;

use FluxImporter\Media\MediaImporter;

/**
 * What filling one record's layout may do with images (parity slice 10, spec B10): `$postId` is the post a new
 * attachment belongs to (0 while a create's post doesn't exist yet), `$media` the job step's media session (null on a
 * site that can't import media, where image placeholders are dropped), and `$dryRun` looks images up without the
 * network: a dry run, or a real run's provisional plan, where a miss keeps its URL and waits.
 */
final class FillContext
{
    public function __construct(
        public readonly int $postId,
        public readonly ?MediaImporter $media,
        public readonly bool $dryRun
    ) {
    }
}
