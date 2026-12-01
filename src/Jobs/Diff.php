<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Expressions\JsonValue;
use stdClass;

/**
 * EmDash's `same` and `deepEqual` (engine/diff.ts, spec J9): whether a value an entity holds equals a mapped one under
 * the field's comparison. `instant` compares two texts as the instants JavaScript's `Date.parse` reads from them,
 * `boolean` and `deep` accept 1 and 0 for a mapped true and false, `deep` compares objects with keys in any order and
 * arrays in order, and `plain` accepts a stored object for text that is exactly its JSON. A PHP list is an array; an
 * associative array or a `stdClass` is an object.
 */
final class Diff
{
    public const PLAIN = 'plain';
    public const INSTANT = 'instant';
    public const BOOLEAN = 'boolean';
    public const DEEP = 'deep';

    public static function same(mixed $before, mixed $after, string $how): bool
    {
        $b = $before;
        if (null === $b || null === $after) {
            return null === $b && null === $after;
        }
        if ((self::BOOLEAN === $how || self::DEEP === $how) && is_bool($after)) {
            return self::strictEqual($b, $after) || self::strictEqual($b, $after ? 1 : 0);
        }
        switch ($how) {
            case self::INSTANT:
                if (is_string($b) && is_string($after)) {
                    $tb = self::parseDate($b);
                    return null !== $tb && $tb === self::parseDate($after);
                }
                return self::strictEqual($b, $after);
            case self::DEEP:
                return self::deepEqual($b, $after);
            default:
                if (is_string($after) && (is_array($b) || $b instanceof stdClass)) {
                    return JsonValue::encode($b) === $after;
                }
                return self::strictEqual($b, $after);
        }
    }

    /**
     * The comparison a mapping's values are compared under, by its type (EmDash's `comparisonsOf` reads the target
     * field's type; WordPress's meta has no field types, so the mapping's own type stands in for it).
     *
     * @param array<string, mixed> $mapping
     */
    public static function comparisonOf(array $mapping): string
    {
        return match ($mapping['type'] ?? null) {
            'date' => self::INSTANT,
            'boolean' => self::BOOLEAN,
            'multiSelect', 'json' => self::DEEP,
            default => self::PLAIN,
        };
    }

    /**
     * Object keys in any order, arrays in order, numbers by value.
     */
    public static function deepEqual(mixed $a, mixed $b): bool
    {
        if (self::strictEqual($a, $b)) {
            return true;
        }
        $aList = is_array($a) && array_is_list($a);
        $bList = is_array($b) && array_is_list($b);
        $aObject = $a instanceof stdClass || (is_array($a) && ! $aList);
        $bObject = $b instanceof stdClass || (is_array($b) && ! $bList);
        if ((! $aList && ! $aObject) || (! $bList && ! $bObject)) {
            return false;
        }
        if ($aList || $bList) {
            if (! $aList || ! $bList || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $item) {
                if (! self::deepEqual($item, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        $ao = self::properties($a);
        $bo = self::properties($b);
        if (count($ao) !== count($bo)) {
            return false;
        }
        foreach ($ao as $key => $item) {
            if (! array_key_exists($key, $bo) || ! self::deepEqual($item, $bo[$key])) {
                return false;
            }
        }

        return true;
    }

    /** The largest instant JavaScript holds, in milliseconds either side of 1970 (ECMA-262 §21.4.1.1). */
    private const MAX_INSTANT = 8.64e15;

    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /**
     * JavaScript's `Date.parse` as EmDash runs it on workerd, whose clock zone is UTC (spec §4). It reads the date time
     * string format of ECMA-262 (§21.4.1.32), with a date-time without a zone as UTC, and the other forms V8 reads that
     * imports commonly carry: a space for `T`, `UTC`, `GMT` (in any case) and offsets without a colon,
     * `2026/12/01`, `12/01/2026` (month first), English month names (`Dec 1, 2026`, `1 December 2026 06:00`) and
     * the `toUTCString` form. A day past the month's end rolls over as in V8 (`2026-04-31` is 1 May). Null where
     * JavaScript reads `NaN`, and for the forms V8 guesses at beyond these (two-digit years, AM and PM, zone names
     * such as `EST`).
     */
    public static function parseDate(string $text): ?float
    {
        $tail = '(?:\s+(?<h>\d{1,2}):(?<i>\d{1,2})(?::(?<s>\d{1,2})(?:\.(?<f>\d+))?)?)?'
            . '(?:\s*(?<z>(?i:Z|UTC|GMT|(?:UTC|GMT)?[+-]\d\d:?\d\d)))?';
        $month = '(?<mn>jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?';
        $weekday = '(?:(?:sun|mon|tue|wed|thu|fri|sat)[a-z]*\.?,?\s+)?';
        $iso = '/^(?<y>[+-]\d{6}|\d{4})(?:-(?<m>\d\d)(?:-(?<d>\d\d))?)?'
            . '(?:[Tt](?<h>\d\d):(?<i>\d\d)(?::(?<s>\d\d)(?:\.(?<f>\d+))?)?'
            . '(?<z>[Zz]|[+-]\d\d:?\d\d)?)?$/D';
        $forms = [
            '/^(?<y>\d{4})[-\/](?<m>\d{1,2})[-\/](?<d>\d{1,2})' . $tail . '$/D',
            '/^(?<m>\d{1,2})\/(?<d>\d{1,2})\/(?<y>\d{4})' . $tail . '$/D',
            '/^' . $weekday . $month . '\s+(?<d>\d{1,2}),?\s+(?<y>\d{4})' . $tail . '(?:\s*\([^)]*\))?$/Di',
            '/^' . $weekday . '(?<d>\d{1,2})\s+' . $month . ',?\s+(?<y>\d{4})' . $tail . '(?:\s*\([^)]*\))?$/Di',
        ];
        if (1 === preg_match($iso, $text, $m)) {
            if ('-000000' === $m['y']) {
                return null;
            }
            return self::instant($m);
        }
        foreach ($forms as $form) {
            if (1 === preg_match($form, $text, $m)) {
                if (isset($m['mn'])) {
                    $m['m'] = (string) (1 + (int) array_search(strtolower($m['mn']), self::MONTHS, true));
                }
                return self::instant($m);
            }
        }

        return null;
    }

    /**
     * The instant of a parsed date: its parts, with a missing month or day as 1 and a missing time as midnight UTC.
     *
     * @param array<int|string, string> $m
     */
    private static function instant(array $m): ?float
    {
        $part = static fn (string $name, int $default): int => '' === ($m[$name] ?? '') ? $default : (int) $m[$name];
        $year = $part('y', 0);
        $month = $part('m', 1);
        $day = $part('d', 1);
        $hour = $part('h', 0);
        $minute = $part('i', 0);
        $second = $part('s', 0);
        $fraction = '' === ($m['f'] ?? '') ? 0 : (int) substr(str_pad($m['f'], 3, '0'), 0, 3);
        $valid = $month >= 1 && $month <= 12 && $day >= 1 && $day <= 31
            && ($hour < 24 || (24 === $hour && 0 === $minute && 0 === $second && 0 === $fraction))
            && $minute < 60 && $second < 60;
        if (! $valid) {
            return null;
        }
        $offset = 0;
        // Upper-cased first: V8 reads `gmt+0200` and `utc` as it reads `GMT+0200` and `UTC`.
        $zone = str_replace([':', 'UTC', 'GMT'], '', strtoupper($m['z'] ?? ''));
        if ('' !== $zone && 'Z' !== $zone) {
            $oh = (int) substr($zone, 1, 2);
            $om = (int) substr($zone, 3, 2);
            if ($oh > 23 || $om > 59) {
                return null;
            }
            $offset = ('-' === $zone[0] ? -1 : 1) * ($oh * 60 + $om);
        }
        $days = self::daysFromCivil($year, $month, 1) + $day - 1;
        $time = (float) ((($days * 24 + $hour) * 60 + $minute - $offset) * 60 + $second) * 1000 + $fraction;

        return abs($time) > self::MAX_INSTANT ? null : $time;
    }

    private static function strictEqual(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b && ! is_array($a) && ! $a instanceof stdClass;
    }

    /**
     * @return array<string, mixed>
     */
    private static function properties(mixed $value): array
    {
        $vars = $value instanceof stdClass ? get_object_vars($value) : (array) $value;
        $out = [];
        foreach ($vars as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /** Days from 1970-01-01 in the proleptic Gregorian calendar (Howard Hinnant's `days_from_civil`). */
    private static function daysFromCivil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }
}
