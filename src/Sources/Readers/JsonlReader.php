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
    /** @var array{offset: int, seq: int} */
    private array $position = ['offset' => 0, 'seq' => 0];

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        unset($source);
        [$from, $seq] = CsvReader::start($options);
        $this->position = ['offset' => $from, 'seq' => $seq];
        $line = '';
        $start = -1;
        $fileEnd = $from;
        try {
            foreach (ByteSource::chunks($path, true, $from) as $offset => $bytes) {
                $at = 0;
                $length = strlen($bytes);
                $fileEnd = $offset + $length;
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
                            $this->position = ['offset' => $offset + $at, 'seq' => $seq + 1];
                            yield $seq => JsonReader::value(['seq' => $seq] + JsonScanner::parseRecord($line));
                            ++$seq;
                        }
                        $line = '';
                        $start = -1;
                    }
                }
            }
            if ('' !== trim($line, " \t\r\n")) {
                $this->position = ['offset' => $fileEnd, 'seq' => $seq + 1];
                yield $seq => JsonReader::value(['seq' => $seq] + JsonScanner::parseRecord($line));
            }
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }

    public function position(): array
    {
        return $this->position;
    }
}
