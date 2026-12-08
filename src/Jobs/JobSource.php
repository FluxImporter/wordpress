<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * What a job reads (spec J4): an uploaded file (`upload`, its id), a saved source's last fetch (`source`, its id),
 * from WP-CLI only, a file on disk (`file`, its path), or an agent's text in the staged store (`text`, its staged id;
 * parity slice 14).
 */
final class JobSource
{
    public const UPLOAD = 'upload';
    public const SOURCE = 'source';
    public const FILE = 'file';
    public const TEXT = 'text';

    public function __construct(public readonly string $kind, public readonly string $id)
    {
    }
}
