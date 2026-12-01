<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

use RuntimeException;

/**
 * A problem with the whole source, at a byte offset (EmDash's `SourceError`). Readers turn it into a fatal
 * ReaderError.
 */
final class SourceError extends RuntimeException
{
    public function __construct(
        public readonly string $sourceCode,
        string $message,
        public readonly int $offset
    ) {
        parent::__construct($message);
    }
}
