<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * One scripted answer of `FakeServer`.
 */
final class FakeResponse
{
    /**
     * @param array<string, string> $headers         Header names in any case.
     * @param float|null            $bytesPerSecond  How fast the body arrives on the fake clock; null is at once.
     * @param float                 $headersAfter    Seconds before the headers arrive.
     * @param int|null              $failAfter       The connection drops after this many body bytes.
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
        public ?float $bytesPerSecond = null,
        public float $headersAfter = 0.0,
        public ?int $failAfter = null
    ) {
    }
}
