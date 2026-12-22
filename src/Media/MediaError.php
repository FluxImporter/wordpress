<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use RuntimeException;

/**
 * A media problem for one URL (EmDash's `MediaError`, `sources/media-fetch.ts`): it fails the record that asked for the
 * file, or drops an image inside HTML, never the job. Messages never quote a header value.
 */
final class MediaError extends RuntimeException
{
    /** A timeout caused by the step's deadline, not by the download's own limits. */
    public bool $deadline = false;

    /**
     * @param ?int $httpStatus The status a server refused the download with (`media_http_error`), if any.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null
    ) {
        parent::__construct($message);
    }

    /**
     * @return array{code: string, message: string}
     */
    public function issue(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage()];
    }
}
