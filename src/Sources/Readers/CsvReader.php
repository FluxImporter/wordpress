<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * CSV as EmDash reads it (sources/csv.ts): RFC 4180 quoting, a carriage return outside quotes ignored, rows without
 * content skipped, a UTF-8 byte-order mark skipped. The first row is the header: names trimmed, a blank name
 * `column_<n>`, a repeated name `csv_syntax`. Each record maps every header name to its cell (`""` when the row is
 * short); a row with another number of cells is a `column_count` record error. The delimiter is a source setting
 * (Decision P13), a comma by default.
 */
final class CsvReader implements ReaderInterface
{
    private const QUOTE = '"';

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
        [$start, $seq] = self::start($options);
        $this->position = ['offset' => $start, 'seq' => $seq];
        $delimiter = self::delimiter($options);
        $headers = null;
        try {
            if ($start > 0) {
                // Resuming at a row: the header is the file's first row, read again.
                $header = $this->header($path, $options);
                if ($header instanceof ReaderError) {
                    yield $seq => new ReaderError($seq, $header->code, $header->message, true);
                    return;
                }
                $headers = $header;
            }
            foreach ($this->rows($path, $delimiter, $start) as [$fields, $end]) {
                if (null === $headers) {
                    $headers = self::normalizeHeaders($fields);
                    $this->position = ['offset' => $end, 'seq' => $seq];
                    continue;
                }
                $this->position = ['offset' => $end, 'seq' => $seq + 1];
                if (count($fields) !== count($headers)) {
                    $message = sprintf('Expected %d columns', count($headers));
                    yield $seq => new ReaderError($seq, 'column_count', $message, false);
                    ++$seq;
                    continue;
                }
                $values = [];
                foreach ($headers as $i => $name) {
                    $values[$name] = $fields[$i] ?? '';
                }
                yield $seq => $values;
                ++$seq;
            }
            if (null === $headers) {
                throw new SourceError('csv_syntax', 'CSV has no header row', 0);
            }
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }

    public function position(): array
    {
        return $this->position;
    }

    /**
     * The resume options (`startOffset`, `startSeq`), each 0 when absent.
     *
     * @param  array<string, mixed> $options
     * @return array{0: int, 1: int}
     */
    public static function start(array $options): array
    {
        $offset = $options['startOffset'] ?? 0;
        $seq = $options['startSeq'] ?? 0;

        return [is_int($offset) && $offset > 0 ? $offset : 0, is_int($seq) && $seq > 0 ? $seq : 0];
    }

    /**
     * The header's column names, as records name them, or the error that refuses the file.
     *
     * @param  array<string, mixed> $options
     * @return list<string>|ReaderError
     */
    public function header(string $path, array $options): array|ReaderError
    {
        try {
            foreach ($this->rows($path, self::delimiter($options)) as [$fields]) {
                return self::normalizeHeaders($fields);
            }
        } catch (SourceError $e) {
            return new ReaderError(0, $e->sourceCode, $e->getMessage(), true);
        }

        return new ReaderError(0, 'csv_syntax', 'CSV has no header row', true);
    }

    /** Why `$delimiter` can't split a CSV file, or null: one byte, not a line break or the quote. */
    public static function delimiterProblem(mixed $delimiter): ?string
    {
        if (! is_string($delimiter) || 1 !== strlen($delimiter) || in_array($delimiter, ["\n", "\r", '"'], true)) {
            return 'delimiter: The delimiter is one character, not a line break or a double quote';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function delimiter(array $options): string
    {
        $delimiter = $options['delimiter'] ?? ',';

        return is_string($delimiter) && 1 === strlen($delimiter) && "\n" !== $delimiter && '"' !== $delimiter
            && "\r" !== $delimiter ? $delimiter : ',';
    }

    /**
     * @param  list<string> $raw
     * @return list<string>
     * @throws SourceError For a repeated name.
     */
    public static function normalizeHeaders(array $raw): array
    {
        $seen = [];
        $names = [];
        foreach ($raw as $i => $header) {
            $trimmed = \FluxImporter\Template\ValueConverters::jsTrim($header);
            $name = '' === $trimmed ? 'column_' . ($i + 1) : $trimmed;
            if (isset($seen[$name])) {
                throw new SourceError('csv_syntax', sprintf('Duplicate header "%s"', $name), 0);
            }
            $seen[$name] = true;
            $names[] = $name;
        }

        return $names;
    }

    /**
     * `parseCsvRows`: each row with content, as its decoded fields and the offset just past it, from `$start` (a row's
     * start) on.
     *
     * @return Generator<int, array{0: list<string>, 1: int}>
     * @throws SourceError On an unterminated quote or a record over 4 MiB.
     */
    private function rows(string $path, string $delimiter, int $start = 0): Generator
    {
        $field = '';
        $fields = [];
        $state = 'start';
        $rowStart = $start;
        $hasContent = false;
        $first = 0 === $start;
        $stops = $delimiter . "\n\r";
        $fileEnd = $start;
        foreach (ByteSource::chunks($path, false, $start) as $offset => $bytes) {
            if ($first) {
                $first = false;
                if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
                    $bytes = (string) substr($bytes, 3);
                    $offset = 3;
                    $rowStart = 3;
                }
            }
            $length = strlen($bytes);
            $fileEnd = $offset + $length;
            $i = 0;
            while ($i < $length) {
                $b = $bytes[$i];
                if ('quoted' === $state) {
                    $next = strpos($bytes, self::QUOTE, $i);
                    $end = false === $next ? $length : $next;
                    $field .= substr($bytes, $i, $end - $i);
                    $i = $end;
                    if (false !== $next) {
                        $state = 'quoteInQuoted';
                        ++$i;
                    }
                } elseif ('quoteInQuoted' === $state && self::QUOTE === $b) {
                    $field .= self::QUOTE;
                    $state = 'quoted';
                    ++$i;
                } elseif ('start' === $state && self::QUOTE === $b) {
                    $state = 'quoted';
                    $hasContent = true;
                    ++$i;
                } elseif ($delimiter === $b) {
                    $fields[] = ByteSource::scrub($field);
                    $field = '';
                    $state = 'start';
                    $hasContent = true;
                    ++$i;
                } elseif ("\n" === $b) {
                    $fields[] = ByteSource::scrub($field);
                    $field = '';
                    if ($hasContent) {
                        yield [$fields, $offset + $i + 1];
                    }
                    $fields = [];
                    $rowStart = $offset + $i + 1;
                    $hasContent = false;
                    $state = 'start';
                    ++$i;
                } elseif ("\r" === $b) {
                    ++$i;
                } else {
                    $run = strcspn($bytes, $stops, $i);
                    $field .= substr($bytes, $i, $run);
                    $state = 'unquoted';
                    $hasContent = true;
                    $i += $run;
                }
                if ($offset + $i - $rowStart > ByteSource::MAX_RECORD_BYTES) {
                    throw new SourceError(
                        'csv_syntax',
                        sprintf('A record is larger than %d bytes', ByteSource::MAX_RECORD_BYTES),
                        $rowStart,
                    );
                }
            }
        }
        if ('quoted' === $state) {
            throw new SourceError('csv_syntax', 'Unterminated quoted field', $rowStart);
        }
        $fields[] = ByteSource::scrub($field);
        if ($hasContent) {
            yield [$fields, $fileEnd];
        }
    }
}
