<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * JSON Lines (EmDash's `jsonlReader`): one record per line that isn't blank. A line feed ends a line; a carriage
 * return before it is JSON whitespace. A line that isn't JSON is an `invalid_record` record error.
 */
final class JsonlReader implements ReaderInterface
{
    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        unset($source, $options);
        $seq = 0;
        $line = '';
        $start = -1;
        try {
            foreach (ByteSource::chunks($path) as $offset => $bytes) {
                $at = 0;
                $length = strlen($bytes);
                while ($at < $length) {
                    if ($start < 0) {
                        $start = $offset + $at;
                    }
                    $newline = strpos($bytes, "\n", $at);
                    $end = false === $newline ? $length : $newline;
                    $line .= substr($bytes, $at, $end - $at);
                    if (strlen($line) > ByteSource::MAX_RECORD_BYTES) {
                        throw new SourceError(
                            'source_syntax',
                            sprintf('A record is larger than %d bytes', ByteSource::MAX_RECORD_BYTES),
                            $start,
                        );
                    }
                    $at = $end;
                    if (false !== $newline) {
                        ++$at;
                        if ('' !== trim($line, " \t\r\n")) {
                            yield $seq => JsonReader::value(['seq' => $seq] + JsonScanner::parseRecord($line));
                            ++$seq;
                        }
                        $line = '';
                        $start = -1;
                    }
                }
            }
            if ('' !== trim($line, " \t\r\n")) {
                yield $seq => JsonReader::value(['seq' => $seq] + JsonScanner::parseRecord($line));
            }
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }
}
