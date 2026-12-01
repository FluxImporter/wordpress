<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * A file `FakeServer::serveFile()` serves as Flux Relay does (`connectors.md` §8.4). Change `body` or `etag` between
 * fetches to make the file change on the server.
 */
final class FakeFile
{
    public function __construct(
        public string $body,
        public ?string $etag = null,
        public ?string $lastModified = null,
        public ?float $bytesPerSecond = null,
        public bool $ranges = true,
        public bool $conditional = true,
        public bool $length = true,
        public string $contentType = 'text/csv'
    ) {
    }
}
