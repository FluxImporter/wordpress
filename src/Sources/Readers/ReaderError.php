<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

/**
 * A problem a reader found. A record-level one (`column_count`, `invalid_record`) is not fatal: that record fails and
 * reading goes on. A source-level one (`csv_syntax`, `source_syntax`, `invalid_source`, `unsupported_encoding`,
 * `xml_dtd_not_allowed`) is fatal and ends the read; `seq` is then the record it stopped at. EmDash's codes
 * (sources/reader.ts).
 */
final class ReaderError
{
    public function __construct(
        public readonly int $seq,
        public readonly string $code,
        public readonly string $message,
        public readonly bool $fatal
    ) {
    }
}
