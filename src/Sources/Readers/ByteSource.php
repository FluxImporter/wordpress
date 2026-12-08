<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * Reads a source file in chunks, as EmDash's readers read a stream (sources/reader.ts): the byte offset of each
 * chunk, a UTF-8 byte-order mark skipped and a UTF-16 one refused.
 */
final class ByteSource
{
    /** The largest record the readers accept: a row with its quoted newlines, a JSON value, an XML element. */
    public const MAX_RECORD_BYTES = 4194304;

    /** Deepest nesting of JSON arrays and objects, or of XML elements outside records. */
    public const MAX_NESTING = 1000;

    public const CHUNK = 65536;

    /** Longest name quoted in an error message. */
    private const MESSAGE_NAME_MAX = 64;

    /**
     * Each chunk keyed by the offset of its first byte. With `$bom`, a UTF-8 byte-order mark is skipped and a UTF-16
     * one throws `unsupported_encoding`. From `$start` above 0 (a job resuming, spec J5) the file is read from that
     * byte, and no byte-order mark is looked for.
     *
     * @return Generator<int, string>
     * @throws SourceError When the file can't be read, or is UTF-16.
     */
    public static function chunks(string $path, bool $bom = true, int $start = 0): Generator
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if (false === $handle) {
            throw new SourceError('invalid_source', 'The source file could not be read', 0);
        }
        try {
            $offset = 0;
            $first = true;
            if ($start > 0) {
                if (0 !== fseek($handle, $start)) {
                    throw new SourceError('invalid_source', 'The source file could not be read', $start);
                }
                $offset = $start;
                $first = false;
            }
            while (! feof($handle)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
                $bytes = fread($handle, self::CHUNK);
                if (false === $bytes || '' === $bytes) {
                    break;
                }
                if ($first && $bom) {
                    $short = strlen($bytes) < 3;
                    while ($short && ! feof($handle)) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
                        $more = fread($handle, self::CHUNK);
                        if (false === $more || '' === $more) {
                            break;
                        }
                        $bytes .= $more;
                        $short = strlen($bytes) < 3;
                    }
                    $skip = self::bomLength($bytes);
                    $offset = $skip;
                    $bytes = (string) substr($bytes, $skip);
                }
                $first = false;
                if ('' === $bytes) {
                    continue;
                }
                yield $offset => $bytes;
                $offset += strlen($bytes);
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
            fclose($handle);
        }
    }

    /**
     * @throws SourceError For a UTF-16 byte-order mark.
     */
    public static function bomLength(string $head): int
    {
        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            return 3;
        }
        if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            throw new SourceError('unsupported_encoding', 'The file is UTF-16; save it as UTF-8', 0);
        }

        return 0;
    }

    /** UTF-8 text, or null for invalid bytes. */
    public static function utf8(string $bytes): ?string
    {
        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : null;
    }

    /** UTF-8 with each invalid sequence replaced by U+FFFD, as a non-fatal TextDecoder does. */
    public static function scrub(string $bytes): string
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        $text = mb_scrub($bytes, 'UTF-8');
        mb_substitute_character($previous);

        return $text;
    }

    /** A name from the source, cut short enough to quote in an error message. */
    public static function shortName(string $name): string
    {
        return mb_strlen($name) > self::MESSAGE_NAME_MAX ? mb_substr($name, 0, self::MESSAGE_NAME_MAX) . '…' : $name;
    }
}
