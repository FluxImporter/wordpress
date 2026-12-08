<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\Xlsx\SharedStrings;
use FluxImporter\Sources\Readers\Xlsx\SheetConverter;
use FluxImporter\Sources\Readers\Xlsx\Workbook;
use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use FluxImporter\Sources\Readers\Xlsx\ZipParts;
use Generator;

/**
 * One sheet of an `.xlsx` workbook, read into the records EmDash reads from it (`sources/xlsx.ts` `openXlsx`, then
 * its JSON Lines reader; spec `parity-02-xlsx`). `source.sheet` chooses the sheet (a name, ignoring case, or a number
 * from 1; the first by default) and `source.headerRow` the header row (1 by default). Each row with a value below
 * the header is a record: header name to cell value (null when empty), plus `_row`, the sheet's row number, unless
 * a header is named `_row`. After a read, `columns()` gives the header names and `warnings()` the job warnings.
 *
 * A workbook that can't be converted is `invalid_source`; one over its limit, or converting to more than the source
 * limit, is `too_large`.
 */
final class XlsxReader implements ReaderInterface
{
    public const MAX_BYTES = 10485760;
    public const ROW_FIELD = '_row';

    /** @var list<string> */
    private array $columns = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array{offset: int, seq: int} */
    private array $position = ['offset' => 0, 'seq' => 0];

    private int $rows = 0;

    /** The rows of only unreadable cells the last conversion skipped (parity slice 8: records with no key). */
    private int $skipped = 0;

    /**
     * @param int|null $maxBytes       The workbook limit; `maxBytes()` by default.
     * @param int|null $maxSourceBytes The limit on the converted records; `wp_max_upload_size()` by default.
     * @param bool     $zipArchive     Whether to inflate with `ext-zip` when it is loaded (else zlib).
     */
    public function __construct(
        private readonly ?int $maxBytes = null,
        private readonly ?int $maxSourceBytes = null,
        private readonly bool $zipArchive = true
    ) {
    }

    /** 10 MiB, or the upload limit when it is lower. */
    public static function maxBytes(): int
    {
        return function_exists('wp_max_upload_size')
            ? min(self::MAX_BYTES, (int) wp_max_upload_size())
            : self::MAX_BYTES;
    }

    /**
     * The header names of the last read.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * The last read's warnings: header renames, then cells right of the header, rows skipped and cells unreadable.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * The workbook's records; with the option `converted`, the records of a sheet `convert()` wrote, read as JSON
     * Lines from `startOffset` (spec J6). A direct read's `position()` counts the converted bytes, so it is where the
     * same record ends in the converted file.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        if (true === ($options['converted'] ?? false)) {
            $lines = new JsonlReader();
            foreach ($lines->records($path, [], $options) as $seq => $value) {
                $this->position = $lines->position();
                yield $seq => is_array($value) ? self::jsOrder($value) : $value;
            }
            return;
        }
        $this->position = ['offset' => 0, 'seq' => 0];
        $seq = 0;
        $offset = 0;
        foreach ($this->convertedLines($path, $source) as $line) {
            if ($line instanceof ReaderError) {
                yield $seq => new ReaderError($seq, $line->code, $line->message, true);
                return;
            }
            $offset += strlen($line) + 1;
            $this->position = ['offset' => $offset, 'seq' => $seq + 1];
            $value = JsonReader::value(['seq' => $seq] + JsonScanner::parseRecord($line));
            yield $seq => is_array($value) ? self::jsOrder($value) : $value;
            ++$seq;
        }
    }

    public function position(): array
    {
        return $this->position;
    }

    /**
     * Converts the sheet into a JSON Lines file at `$to`, one record a line, holding one row at a time (spec J6).
     * Null once written (`columns()`, `warnings()` and `converted()` then describe it); the source error otherwise,
     * with `$to` left empty.
     *
     * @param array<string, mixed> $source
     */
    public function convert(string $path, array $source, string $to): ?ReaderError
    {
        $this->rows = 0;
        $this->skipped = 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $out = fopen($to, 'wb');
        if (false === $out) {
            return new ReaderError(0, 'invalid_source', 'The converted sheet could not be written', true);
        }
        $error = null;
        try {
            foreach ($this->convertedLines($path, $source) as $line) {
                if ($line instanceof ReaderError) {
                    $error = new ReaderError($this->rows, $line->code, $line->message, true);
                    break;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite
                if (false === fwrite($out, $line . "\n")) {
                    $message = 'The converted sheet could not be written';
                    $error = new ReaderError($this->rows, 'invalid_source', $message, true);
                    break;
                }
                ++$this->rows;
            }
        } finally {
            if (null !== $error) {
                ftruncate($out, 0);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
            fclose($out);
        }

        return $error;
    }

    /**
     * The rows of only unreadable cells the last `convert()` skipped: records whose key couldn't be read, so the
     * missing phase is not run (parity slice 8, spec M8).
     */
    public function skipped(): int
    {
        return $this->skipped;
    }

    /**
     * The records the last `convert()` wrote.
     */
    public function converted(): int
    {
        return $this->rows;
    }

    /**
     * The sheet's JSON lines, checked against the limits; a fatal error ends them.
     *
     * @param  array<string, mixed> $source
     * @return Generator<int, string|ReaderError>
     */
    private function convertedLines(string $path, array $source): Generator
    {
        $this->columns = [];
        $this->warnings = [];
        $limit = $this->maxBytes ?? self::maxBytes();
        $size = is_file($path) ? filesize($path) : false;
        if (false === $size) {
            yield new ReaderError(0, 'invalid_source', 'The source file could not be read', true);
            return;
        }
        if ($size > $limit) {
            yield new ReaderError(0, 'too_large', sprintf('XLSX files are limited to %d bytes', $limit), true);
            return;
        }
        try {
            $sourceLimit = $this->maxSourceBytes
                ?? (function_exists('wp_max_upload_size') ? (int) wp_max_upload_size() : PHP_INT_MAX);
            $converted = 0;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.PHP.ForbiddenFunctions.Found
            $bytes = (string) file_get_contents($path);
            foreach ($this->lines($bytes, $path, $source) as $line) {
                $converted += strlen($line) + 1;
                if ($converted > $sourceLimit) {
                    yield new ReaderError(
                        0,
                        'too_large',
                        sprintf('The converted sheet exceeds the limit of %d bytes', $sourceLimit),
                        true,
                    );
                    return;
                }
                if (strlen($line) > ByteSource::MAX_RECORD_BYTES) {
                    $message = sprintf('A record is larger than %d bytes', ByteSource::MAX_RECORD_BYTES);
                    yield new ReaderError(0, 'source_syntax', $message, true);
                    return;
                }
                yield $line;
            }
        } catch (XlsxError $e) {
            yield new ReaderError(0, 'invalid_source', $e->getMessage(), true);
        }
    }

    /**
     * `openXlsx`: the sheet's JSON lines, one per row with a value below the header.
     *
     * @param  array<string, mixed> $source
     * @return Generator<int, string>
     * @throws XlsxError
     */
    private function lines(string $bytes, string $path, array $source): Generator
    {
        $zip = ZipParts::open($bytes, $path, $this->zipArchive);
        $workbook = Workbook::read($zip);
        $wanted = self::whole($source['sheet'] ?? null);
        $sheet = $workbook->choose(is_int($wanted) || is_string($wanted) ? $wanted : null);
        $strings = null === $workbook->sharedStrings ? new SharedStrings()
            : Workbook::sharedStrings($zip, $workbook->sharedStrings);
        $dateStyles = null === $workbook->styles ? [] : Workbook::dateStyles($zip, $workbook->styles);
        $converter = new SheetConverter($sheet['part'], $strings, $dateStyles, $workbook->date1904);
        $headerRow = self::whole($source['headerRow'] ?? null);
        $headerRow = is_int($headerRow) ? $headerRow : 1;
        $quoted = ByteSource::shortName($sheet['name']);

        $rows = $converter->rows($zip);
        $rows->rewind();
        while ($rows->valid() && $rows->current()['number'] < $headerRow) {
            $rows->next();
        }
        if (! $rows->valid()) {
            throw new XlsxError(sprintf('The sheet "%s" has no row %d', $quoted, $headerRow));
        }
        $header = $headerRow === $rows->current()['number'] ? $rows->current() : null;
        $named = [];
        foreach (null === $header ? [] : $header['cells'] as $column => $cell) {
            if (false !== $cell && '' !== self::trim($cell['text'])) {
                $named[] = $column;
            }
        }
        if (null === $header || [] === $named) {
            throw new XlsxError(sprintf('Header row %d of the sheet "%s" is empty', $headerRow, $quoted));
        }
        // The header ends at its last named column; an unreadable header cell counts as empty.
        $width = max($named) + 1;
        foreach ($header['cells'] as $column => $cell) {
            if (false === $cell && $column < $width) {
                ++$converter->unreadable;
            }
        }
        [$names, $renames] = self::headerNames($header['cells'], $width);
        $this->columns = $names;
        $this->warnings = $renames;
        $keys = array_map(static fn (string $name): string => self::json($name) . ':', $names);
        $rowField = in_array(self::ROW_FIELD, $names, true) ? '' : ',' . self::json(self::ROW_FIELD) . ':';

        $rows->next();
        while ($rows->valid()) {
            $row = $rows->current();
            $rows->next();
            $values = array_fill(0, $width, 'null');
            $any = false;
            $unreadable = 0;
            foreach ($row['cells'] as $column => $cell) {
                if ($column >= $width) {
                    ++$converter->ignored;
                } elseif (false === $cell) {
                    ++$unreadable;
                } else {
                    $values[$column] = $cell['json'];
                    // An empty string (a formula giving "") is written, but alone keeps a row empty.
                    if ('' !== $cell['text']) {
                        $any = true;
                    }
                }
            }
            if (! $any) {
                if ($unreadable > 0) {
                    if (0 === $converter->skipped) {
                        $converter->firstSkipped = $row['number'];
                    }
                    ++$converter->skipped;
                }
                continue;
            }
            $converter->unreadable += $unreadable;
            $fields = [];
            foreach ($keys as $i => $key) {
                $fields[] = $key . $values[$i];
            }
            yield '{' . implode(',', $fields) . ('' === $rowField ? '' : $rowField . $row['number']) . '}';
        }
        $this->warnings = array_merge($renames, self::counts($converter, $width));
        $this->skipped = $converter->skipped;
    }

    /**
     * Names the header row's columns: trimmed text, `column_<letter>` for an empty one, `_2`, `_3`, ... added to a
     * repeated one; with a warning for each rename.
     *
     * @param  array<int, array{json: string, text: string}|false> $cells
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function headerNames(array $cells, int $width): array
    {
        $names = [];
        $renames = [];
        $used = [];
        for ($i = 0; $i < $width; ++$i) {
            $letter = SheetConverter::columnName($i);
            $cell = $cells[$i] ?? false;
            $name = false === $cell ? '' : self::trim($cell['text']);
            if ('' === $name) {
                $name = 'column_' . $letter;
                $renames[] = sprintf('Column %s has no header; it is named "%s"', $letter, $name);
            }
            if (isset($used[$name])) {
                $n = 2;
                while (isset($used[$name . '_' . $n])) {
                    ++$n;
                }
                $renamed = $name . '_' . $n;
                $renames[] = sprintf(
                    'The header "%s" in column %s repeats; it is named "%s"',
                    ByteSource::shortName($name),
                    $letter,
                    ByteSource::shortName($renamed),
                );
                $name = $renamed;
            }
            $used[$name] = true;
            $names[] = $name;
        }

        return [$names, $renames];
    }

    /**
     * The warnings counted while converting.
     *
     * @return list<string>
     */
    private static function counts(SheetConverter $converter, int $width): array
    {
        $out = [];
        if ($converter->ignored > 0) {
            $out[] = sprintf(
                '%s right of the last header column (%s) %s ignored',
                self::plural($converter->ignored, 'cell', 'cells'),
                SheetConverter::columnName($width - 1),
                1 === $converter->ignored ? 'was' : 'were',
            );
        }
        if ($converter->skipped > 0) {
            $out[] = sprintf(
                '%s had only unreadable cells and %s skipped (first at row %d)',
                self::plural($converter->skipped, 'row', 'rows'),
                1 === $converter->skipped ? 'was' : 'were',
                $converter->firstSkipped,
            );
        }
        if ($converter->unreadable > 0) {
            $out[] = sprintf(
                '%s could not be read and %s imported as empty',
                self::plural($converter->unreadable, 'cell', 'cells'),
                1 === $converter->unreadable ? 'was' : 'were',
            );
        }

        return $out;
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . (1 === $n ? $one : $many);
    }

    /**
     * JavaScript's property order (spec X8): keys that are array indexes first, ascending, then the others in order.
     *
     * @param  array<int|string, mixed> $record
     * @return array<int|string, mixed>
     */
    private static function jsOrder(array $record): array
    {
        $indexes = [];
        $rest = [];
        foreach ($record as $key => $value) {
            if (is_int($key) && $key >= 0 && $key <= 4294967294) {
                $indexes[$key] = $value;
            } else {
                $rest[$key] = $value;
            }
        }
        if ([] === $indexes) {
            return $record;
        }
        ksort($indexes, SORT_NUMERIC);

        return $indexes + $rest;
    }

    /**
     * A whole-number float (`2.0`, `3e0`, which the validator accepts) as an int; anything else as it is.
     */
    private static function whole(mixed $value): mixed
    {
        return is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX
            ? (int) $value
            : $value;
    }

    private static function trim(string $text): string
    {
        return \FluxImporter\Template\ValueConverters::jsTrim($text);
    }

    private static function json(string $value): string
    {
        return JsonValue::encode($value);
    }
}
