<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers\Xlsx;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Vendor\Jsonata\JsNumber;
use Generator;

/**
 * One sheet's rows and cell values, as EmDash's `SheetConverter` reads them (`sources/xlsx.ts`). A cell's value is
 * its JSON text and its text, null when it has none, or false when it has one that can't be read.
 */
final class SheetConverter
{
    /** Excel's last row. */
    public const MAX_ROWS = 1048576;
    /** Excel's last column, XFD. */
    public const MAX_COLUMNS = 16384;

    private const JSON_NUMBER = '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D';
    private const CELL_REF = '/^([A-Z]{1,3})([0-9]+)$/D';
    private const DAY_SECONDS = 86400;
    /** Serial 0 of the 1900 system is 1899-12-31 ("1900-01-00"); of the 1904 system, 1904-01-01. */
    private const EPOCH_1900 = -2209075200;
    private const EPOCH_1904 = -2082844800;
    private const YEAR_MAX = 9999;
    /** JavaScript's last valid time, in seconds. */
    private const TIME_MAX = 8640000000000;

    public int $unreadable = 0;
    public int $ignored = 0;
    public int $skipped = 0;
    public int $firstSkipped = 0;

    /**
     * @param list<bool> $dateStyles
     */
    public function __construct(
        private readonly string $part,
        private readonly SharedStrings $strings,
        private readonly array $dateStyles,
        private readonly bool $date1904
    ) {
    }

    /**
     * A cell's value: null when it has none, false when it has one that can't be read.
     *
     * @param  array<string, mixed> $cell
     * @return array{json: string, text: string}|false|null
     */
    public function value(array $cell): array|false|null
    {
        $v = self::cellText($cell['v'] ?? null);
        switch (Workbook::attr($cell, 't') ?? 'n') {
            case 's':
                if (null === $v || '' === $v) {
                    return null;
                }
                $index = Workbook::integer(Workbook::number($v));
                $s = null === $index ? null : $this->strings->get($index);

                return null === $s ? false : self::text($s);
            case 'inlineStr':
                return array_key_exists('is', $cell) ? self::text(Workbook::richText($cell['is'])) : null;
            case 'str':
                return null === $v ? null : self::text(Workbook::unescapeText($v));
            case 'b':
                if (null === $v) {
                    return null;
                }
                if ('1' === $v || 'true' === $v) {
                    return ['json' => 'true', 'text' => 'true'];
                }
                if ('0' === $v || 'false' === $v) {
                    return ['json' => 'false', 'text' => 'false'];
                }
                return false;
            case 'e':
                return null;
            case 'd':
                return null === $v || '' === $v ? null : self::text($v);
            case 'n':
                if (null === $v || '' === $v) {
                    return null;
                }
                if (1 !== preg_match(self::JSON_NUMBER, $v)) {
                    return false;
                }
                $style = Workbook::integer(Workbook::number(Workbook::attr($cell, 's') ?? '0'));
                if (null === $style || true !== ($this->dateStyles[$style] ?? false)) {
                    return ['json' => $v, 'text' => $v];
                }
                $iso = self::excelDate((float) $v, $this->date1904);

                return null === $iso ? false : self::text($iso);
            default:
                return false;
        }
    }

    /**
     * The cells of one `<row>` by 0-based column: placed by their reference, or after the previous cell.
     *
     * @param  array<string, mixed> $row
     * @return array<int, array{json: string, text: string}|false>
     * @throws XlsxError For a cell past column XFD.
     */
    public function cells(array $row): array
    {
        $cells = [];
        $list = $row['c'] ?? null;
        $list = null === $list ? [] : (Workbook::isList($list) ? $list : [$list]);
        $column = -1;
        foreach ($list as $item) {
            $cell = is_array($item) ? $item : [];
            $column = 1 === preg_match(self::CELL_REF, Workbook::attr($cell, 'r') ?? '', $m)
                ? self::columnIndex($m[1])
                : $column + 1;
            if ($column >= self::MAX_COLUMNS) {
                throw new XlsxError(sprintf(
                    'A cell in column %s is past column XFD, the last column Excel has',
                    self::columnName($column),
                ));
            }
            $value = $this->value($cell);
            if (null !== $value) {
                $cells[$column] = $value;
            }
        }

        return $cells;
    }

    /**
     * The sheet's rows in order, each numbered by its `r` or as the row after the previous one.
     *
     * @return Generator<int, array{number: int, cells: array<int, array{json: string, text: string}|false>}>
     * @throws XlsxError
     */
    public function rows(ZipParts $parts): Generator
    {
        $previous = 0;
        foreach (PartXml::elements($parts, $this->part, 'worksheet/sheetData/row', true) as $row) {
            $r = Workbook::number(Workbook::attr($row, 'r'));
            $whole = is_finite($r) && floor($r) === $r && $r > 0;
            $number = $whole ? $r : (float) ($previous + 1);
            if ($number > self::MAX_ROWS) {
                throw new XlsxError(sprintf(
                    'Row %s is past row 1,048,576, the last row Excel has',
                    JsNumber::toString($number),
                ));
            }
            $number = (int) $number;
            if ($number <= $previous) {
                throw new XlsxError(sprintf('Row %d comes after row %d; rows must be in order', $number, $previous));
            }
            $previous = $number;
            yield ['number' => $number, 'cells' => $this->cells($row)];
        }
    }

    /**
     * A serial date as ISO 8601 text without a zone: the date alone at midnight, else with the time to the second.
     * The 1900 system repeats Excel's leap-year bug: serial 60 is 29 February 1900, which didn't exist, so it gives
     * null and later serials are a day behind. Null too for negative serials and years after 9999.
     */
    public static function excelDate(float $serial, bool $date1904): ?string
    {
        if (! is_finite($serial) || $serial < 0) {
            return null;
        }
        $days = $serial;
        if (! $date1904) {
            if ($serial >= 60 && $serial < 61) {
                return null;
            }
            if ($serial >= 61) {
                --$days;
            }
        }
        $x = $days * self::DAY_SECONDS;
        // Math.round: the nearest integer, halves upwards.
        $seconds = floor($x);
        if ($x - $seconds >= 0.5) {
            ++$seconds;
        }
        $time = ($date1904 ? self::EPOCH_1904 : self::EPOCH_1900) + $seconds;
        if ($time > self::TIME_MAX) {
            return null;
        }
        $time = (int) $time;
        if ((int) gmdate('Y', $time) > self::YEAR_MAX) {
            return null;
        }

        return 0 === $time % self::DAY_SECONDS ? gmdate('Y-m-d', $time) : gmdate('Y-m-d\TH:i:s', $time);
    }

    /** "A" for 0, "Z" for 25, "AA" for 26. */
    public static function columnName(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + (($n - 1) % 26)) . $name;
        }

        return $name;
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /** `textOf` (`xlsx.ts`): a value's text, an element's `#text` (or ""), or null for none or a list. */
    private static function cellText(mixed $v): ?string
    {
        if (is_string($v)) {
            return $v;
        }
        if (Workbook::isElement($v)) {
            /** @var array<string, mixed> $v */
            return is_string($v['#text'] ?? null) ? $v['#text'] : '';
        }

        return null;
    }

    /**
     * @return array{json: string, text: string}
     */
    private static function text(string $value): array
    {
        return ['json' => JsonValue::encode($value), 'text' => $value];
    }
}
