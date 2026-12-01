<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\PartStream;
use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use Generator;
use PHPUnit\Framework\TestCase;

final class PartStreamTest extends TestCase
{
    public function test_reads_the_chunks_in_order(): void
    {
        $url = PartStream::open($this->chunks(['ab', 'c', '', 'def']));

        self::assertSame('abcdef', file_get_contents($url));
        self::assertNull(PartStream::release($url));
    }

    public function test_keeps_the_error_its_chunks_threw(): void
    {
        $url = PartStream::open($this->chunks(['ab'], new XlsxError('boom')));

        self::assertSame('ab', file_get_contents($url));
        $error = PartStream::release($url);
        self::assertInstanceOf(XlsxError::class, $error);
        self::assertSame('boom', $error->getMessage());
    }

    /**
     * @param  list<string> $chunks
     * @return Generator<int, string>
     */
    private function chunks(array $chunks, ?XlsxError $error = null): Generator
    {
        yield from $chunks;
        if (null !== $error) {
            throw $error;
        }
    }
}
