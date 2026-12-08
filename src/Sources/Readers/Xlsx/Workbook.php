<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\ByteSource;
use FluxImporter\Template\ValueConverters;
use FluxImporter\Utils\Utf8;

/**
 * A workbook's worksheets, date system, shared strings and date styles, as EmDash reads them
 * (`sources/xlsx-workbook.ts`), with the helpers for the element shapes `PartXml` gives.
 */
final class Workbook
{
    public const SHARED_STRINGS_MAX = 1000000;
    public const SHARED_STRINGS_MAX_BYTES = 52428800;

    /**
     * Caps on the workbook-level lists (spec X11, `template-format.md` §1): past one the workbook is refused, where it
     * would otherwise exhaust PHP's memory. Excel stays far below them: at most 64,000 cell formats and a few hundred
     * custom number formats; a workbook relationship per sheet plus the styles, strings, theme and a few others.
     */
    public const RELATIONSHIPS_MAX = 131072;
    public const SHEETS_MAX = 65536;
    public const NUMBER_FORMATS_MAX = 65536;
    public const CELL_STYLES_MAX = 65536;

    /**
     * Built-in number formats that are dates or times (ECMA-376 Part 1, 18.8.30): 14-22, 45 and 47, plus the East
     * Asian 27-36 and 50-58. 46 is `[h]:mm:ss`, an elapsed time, which stays a number.
     */
    private const DATE_FORMAT_IDS = [
        14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 45, 47, 50, 51, 52, 53, 54, 55, 56,
        57, 58,
    ];
    private const WORKBOOK = 'xl/workbook.xml';
    private const WORKBOOK_RELS = 'xl/_rels/workbook.xml.rels';
    private const SHEETS_LISTED = 10;

    /**
     * @param list<array{name: string, part: string}> $sheets Worksheets in workbook order.
     */
    private function __construct(
        public readonly array $sheets,
        public readonly bool $date1904,
        public readonly ?string $sharedStrings,
        public readonly ?string $styles
    ) {
    }

    /**
     * `readWorkbook`: the worksheets in order, the date system, and where the shared strings and styles are.
     *
     * @throws XlsxError
     */
    public static function read(ZipParts $parts): self
    {
        if (! $parts->has(self::WORKBOOK)) {
            throw new XlsxError(sprintf('The file is not an Excel workbook (it has no %s)', self::WORKBOOK));
        }
        /** @var array<string, array{type: string, part: string}> $targets */
        $targets = [];
        if ($parts->has(self::WORKBOOK_RELS)) {
            $count = 0;
            foreach (PartXml::elements($parts, self::WORKBOOK_RELS, 'Relationships/Relationship') as $rel) {
                self::cap(++$count, self::RELATIONSHIPS_MAX, 'relationships');
                if ('External' === self::attr($rel, 'TargetMode')) {
                    continue;
                }
                $id = self::attr($rel, 'Id');
                $target = self::attr($rel, 'Target');
                $part = null === $target ? null : self::partName($target);
                if (null !== $id && null !== $part) {
                    $targets['#' . $id] = ['type' => self::attr($rel, 'Type') ?? '', 'part' => $part];
                }
            }
        }
        $sheets = [];
        $count = 0;
        foreach (PartXml::elements($parts, self::WORKBOOK, 'workbook/sheets/sheet') as $sheet) {
            self::cap(++$count, self::SHEETS_MAX, 'sheets');
            $name = self::attr($sheet, 'name');
            $id = self::relationshipId($sheet);
            $rel = null === $id ? null : ($targets['#' . $id] ?? null);
            if (null !== $name && null !== $rel && str_ends_with($rel['type'], '/worksheet')) {
                $sheets[] = ['name' => $name, 'part' => $rel['part']];
            }
        }
        if ([] === $sheets) {
            throw new XlsxError('The workbook has no worksheets');
        }
        $date1904 = false;
        foreach (PartXml::elements($parts, self::WORKBOOK, 'workbook/workbookPr', true) as $pr) {
            $value = self::attr($pr, 'date1904');
            $date1904 = '1' === $value || 'true' === $value;
        }
        $byType = static function (string $suffix, string $fallback) use ($targets, $parts): ?string {
            foreach ($targets as $target) {
                if (str_ends_with($target['type'], $suffix)) {
                    return $target['part'];
                }
            }

            return $parts->has($fallback) ? $fallback : null;
        };

        return new self(
            $sheets,
            $date1904,
            $byType('/sharedStrings', 'xl/sharedStrings.xml'),
            $byType('/styles', 'xl/styles.xml'),
        );
    }

    /**
     * `chooseSheet`: the sheet named (ignoring case, as Excel does) or numbered from 1; the first by default.
     *
     * @return array{name: string, part: string}
     * @throws XlsxError
     */
    public function choose(string|int|null $sheet): array
    {
        if (null === $sheet) {
            return $this->sheets[0];
        }
        if (is_int($sheet)) {
            $found = $this->sheets[$sheet - 1] ?? null;
            if (null !== $found) {
                return $found;
            }
            $count = 1 === count($this->sheets) ? '1 worksheet' : count($this->sheets) . ' worksheets';
            throw new XlsxError(sprintf('The workbook has %s; there is no sheet %d', $count, $sheet));
        }
        $wanted = mb_strtolower($sheet);
        foreach ($this->sheets as $candidate) {
            if (mb_strtolower($candidate['name']) === $wanted) {
                return $candidate;
            }
        }
        $listed = array_map(
            static fn (array $s): string => '"' . $s['name'] . '"',
            array_slice($this->sheets, 0, self::SHEETS_LISTED),
        );
        if (count($this->sheets) > self::SHEETS_LISTED) {
            $listed[] = '…';
        }
        throw new XlsxError(sprintf(
            'The workbook has no sheet named "%s"; its sheets are %s',
            ByteSource::shortName($sheet),
            implode(', ', $listed),
        ));
    }

    /**
     * `readSharedStrings`: the strings in order, rich text runs joined; at most `$maxStrings` and 50 MiB.
     *
     * @throws XlsxError
     */
    public static function sharedStrings(
        ZipParts $parts,
        string $part,
        int $maxStrings = self::SHARED_STRINGS_MAX
    ): SharedStrings {
        $strings = new SharedStrings();
        foreach (PartXml::elements($parts, $part, 'sst/si', false, self::SHARED_STRINGS_MAX_BYTES) as $item) {
            if ($strings->count() >= $maxStrings) {
                throw new XlsxError(sprintf(
                    'The workbook has more than %s shared strings',
                    number_format($maxStrings),
                ));
            }
            $strings->add(self::richText($item));
        }

        return $strings;
    }

    /**
     * `readDateStyles`: whether each cell style (an index into `cellXfs`) shows dates.
     *
     * @return list<bool>
     * @throws XlsxError
     */
    public static function dateStyles(ZipParts $parts, string $part): array
    {
        $codes = [];
        $count = 0;
        foreach (PartXml::elements($parts, $part, 'styleSheet/numFmts/numFmt', true) as $fmt) {
            self::cap(++$count, self::NUMBER_FORMATS_MAX, 'custom number formats');
            $id = self::number(self::attr($fmt, 'numFmtId'));
            $code = self::attr($fmt, 'formatCode');
            if (null !== self::integer($id) && null !== $code) {
                $codes[self::integer($id)] = $code;
            }
        }
        $dates = [];
        foreach (PartXml::elements($parts, $part, 'styleSheet/cellXfs/xf', true) as $xf) {
            self::cap(count($dates) + 1, self::CELL_STYLES_MAX, 'cell styles');
            $id = self::integer(self::number(self::attr($xf, 'numFmtId') ?? '0'));
            $code = null === $id ? null : ($codes[$id] ?? null);
            $dates[] = null === $code ? null !== $id && in_array($id, self::DATE_FORMAT_IDS, true)
                : self::isDateFormat($code);
        }

        return $dates;
    }

    /**
     * Whether a number format code shows a date or time: `d`, `m`, `y`, `h` or `s` outside quoted text, `[…]`
     * sections and escaped characters (`\x`, `_x`, `*x`). An elapsed-time section (`[h]`, `[mm]`, `[ss]`) makes it a
     * duration, which stays a number.
     */
    public static function isDateFormat(string $code): bool
    {
        $plain = '';
        $length = strlen($code);
        for ($i = 0; $i < $length; ++$i) {
            $ch = $code[$i];
            if ('"' === $ch) {
                $end = strpos($code, '"', $i + 1);
                $i = false === $end ? $length : $end;
            } elseif ('\\' === $ch || '_' === $ch || '*' === $ch) {
                ++$i;
            } elseif ('[' === $ch) {
                $end = strpos($code, ']', $i + 1);
                $section = substr($code, $i + 1, (false === $end ? $length : $end) - $i - 1);
                if (1 === preg_match('/^(h+|m+|s+)$/iD', $section)) {
                    return false;
                }
                $i = false === $end ? $length : $end;
            } else {
                $plain .= $ch;
            }
        }

        return 1 === preg_match('/[dmyhs]/i', $plain);
    }

    /**
     * The text of a string item (`<si>`, `<is>`): its `<t>`, or its runs' `<t>`s joined; phonetic runs left out.
     */
    public static function richText(mixed $item): string
    {
        if (! self::isElement($item)) {
            return is_string($item) ? self::unescapeText($item) : '';
        }
        /** @var array<string, mixed> $item */
        if (array_key_exists('t', $item)) {
            return self::unescapeText(self::textOf($item['t']));
        }
        $runs = $item['r'] ?? null;
        $runs = null === $runs ? [] : (self::isList($runs) ? $runs : [$runs]);
        $text = '';
        foreach ($runs as $run) {
            $text .= self::isElement($run) ? self::textOf($run['t'] ?? null) : '';
        }

        return self::unescapeText($text);
    }

    /**
     * Decodes the `_xHHHH_` escapes Excel writes for characters XML can't hold (`_x000D_` is a carriage return,
     * `_x005F_` a literal underscore). A surrogate pair is joined; a lone surrogate becomes U+FFFD.
     */
    public static function unescapeText(string $text): string
    {
        if (! str_contains($text, '_x')) {
            return $text;
        }
        return (string) preg_replace_callback(
            '/_x([dD][89abAB][0-9a-fA-F]{2})__x([dD][c-fC-F][0-9a-fA-F]{2})_|_x([0-9A-Fa-f]{4})_/',
            static function (array $m): string {
                if (isset($m[3])) {
                    return self::character((int) hexdec($m[3]));
                }
                $high = (int) hexdec($m[1]);
                $low = (int) hexdec($m[2]);

                return Utf8::chr(0x10000 + (($high - 0xd800) << 10) + ($low - 0xdc00));
            },
            $text,
        );
    }

    /**
     * `attr`: an attribute's value, when the element has it as text.
     */
    public static function attr(mixed $element, string $name): ?string
    {
        if (! is_array($element)) {
            return null;
        }
        $value = $element['@' . $name] ?? null;

        return is_string($value) ? $value : null;
    }

    /** An element rather than a list of repeated elements or a text. */
    public static function isElement(mixed $value): bool
    {
        return is_array($value) && ([] === $value || ! array_is_list($value));
    }

    /** A list of repeated elements. */
    public static function isList(mixed $value): bool
    {
        return is_array($value) && [] !== $value && array_is_list($value);
    }

    /**
     * JavaScript's `Number()` of a text, or of an absent one (NaN).
     */
    public static function number(?string $text): float
    {
        if (null === $text) {
            return NAN;
        }
        $s = ValueConverters::jsTrim($text);
        if ('' === $s) {
            return 0.0;
        }
        if (1 === preg_match('/^([+-]?)Infinity$/D', $s, $m)) {
            return '-' === $m[1] ? -INF : INF;
        }
        if (1 === preg_match('/^0([xob])([0-9a-f]+)$/iD', $s, $m)) {
            $digits = strtolower($m[2]);
            $base = ['x' => 16, 'o' => 8, 'b' => 2][strtolower($m[1])];
            $valid = ['x' => '/^[0-9a-f]+$/', 'o' => '/^[0-7]+$/', 'b' => '/^[01]+$/'][strtolower($m[1])];
            if (1 !== preg_match($valid, $digits)) {
                return NAN;
            }
            $n = 0.0;
            foreach (str_split($digits) as $digit) {
                $n = $n * $base + (float) hexdec($digit);
            }

            return $n;
        }
        if (1 === preg_match('/^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?$/D', $s)) {
            return (float) $s;
        }

        return NAN;
    }

    /** A number that is a whole number from 0, as an index; null otherwise. */
    public static function integer(float $n): ?int
    {
        return is_finite($n) && $n >= 0 && floor($n) === $n && $n <= PHP_INT_MAX ? (int) $n : null;
    }

    /**
     * `textOf` (`xlsx-workbook.ts`): a text, the texts of a list joined, an element's `#text`, or "".
     */
    public static function textOf(mixed $t): string
    {
        if (is_string($t)) {
            return $t;
        }
        if (self::isList($t)) {
            /** @var list<mixed> $t */
            return implode('', array_map([self::class, 'textOf'], $t));
        }
        if (self::isElement($t)) {
            /** @var array<string, mixed> $t */
            return is_string($t['#text'] ?? null) ? $t['#text'] : '';
        }

        return '';
    }

    /**
     * Refuses the workbook once a list holds more than its cap.
     *
     * @throws XlsxError
     */
    private static function cap(int $count, int $max, string $what): void
    {
        if ($count > $max) {
            throw new XlsxError(sprintf('The workbook has more than %s %s', number_format($max), $what));
        }
    }

    /** A UTF-16 code unit as UTF-8; a surrogate becomes U+FFFD. */
    private static function character(int $unit): string
    {
        if ($unit >= 0xd800 && $unit <= 0xdfff) {
            return "\u{FFFD}";
        }

        return Utf8::chr($unit);
    }

    /** A relationship target as a part name, or null for one outside the archive. */
    private static function partName(string $target): ?string
    {
        $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                if (null === array_pop($out)) {
                    return null;
                }
            } elseif ('.' !== $segment && '' !== $segment) {
                $out[] = $segment;
            }
        }

        return implode('/', $out);
    }

    /**
     * A sheet's relationship ID: its namespaced `id` attribute (`r:id`).
     *
     * @param array<string, mixed> $sheet
     */
    private static function relationshipId(array $sheet): ?string
    {
        foreach ($sheet as $key => $value) {
            if (1 === preg_match('/^@[^:]+:id\z/', (string) $key) && is_string($value)) {
                return $value;
            }
        }

        return null;
    }
}
