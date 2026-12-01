<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

/**
 * How one HTTP exchange ended: the body arrived whole (`complete`), a callback stopped it (`stopped`), no response
 * headers came before their deadline (`headers_timeout`), the body didn't finish before the step's deadline
 * (`deadline`), or the connection failed (`failed`, with the client's message).
 */
final class TransportResult
{
    public const COMPLETE = 'complete';

    public const STOPPED = 'stopped';

    public const HEADERS_TIMEOUT = 'headers_timeout';

    public const DEADLINE = 'deadline';

    public const FAILED = 'failed';

    public function __construct(public readonly string $outcome, public readonly string $error = '')
    {
    }
}
