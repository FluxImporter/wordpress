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

    /**
     * JavaScript's `Date.parse` for the date time string format of ECMA-262 (§21.4.1.32): a date alone is UTC, a time
     * needs its offset (`Z` or `±HH:mm`). Null where JavaScript reads `NaN`; other forms JavaScript engines guess at
     * are not read.
     */
    public static function parseDate(string $text): ?float
    {
        $date = '(?<y>[+-]\d{6}|\d{4})(?:-(?<m>\d\d)(?:-(?<d>\d\d))?)?';
        $time = '(?:T(?<h>\d\d):(?<i>\d\d)(?::(?<s>\d\d)(?:\.(?<f>\d{1,9}))?)?(?<z>Z|[+-]\d\d:\d\d)?)?';
        if (1 !== preg_match('/^' . $date . $time . '$/D', $text, $m)) {
            return null;
        }
        if ('-000000' === $m['y']) {
            return null;
        }
        $year = (int) $m['y'];
        $month = '' === ($m['m'] ?? '') ? 1 : (int) $m['m'];
        $day = '' === ($m['d'] ?? '') ? 1 : (int) $m['d'];
        $hour = '' === ($m['h'] ?? '') ? 0 : (int) $m['h'];
        $minute = '' === ($m['i'] ?? '') ? 0 : (int) $m['i'];
        $second = '' === ($m['s'] ?? '') ? 0 : (int) $m['s'];
        $fraction = '' === ($m['f'] ?? '') ? 0 : (int) substr(str_pad($m['f'], 3, '0'), 0, 3);
        $zone = $m['z'] ?? '';
        $hasTime = '' !== ($m['h'] ?? '');
        if ($hasTime && '' === $zone) {
            // Local time in JavaScript: no fixed instant to compare on a server.
            return null;
        }
        $valid = $month >= 1 && $month <= 12 && $day >= 1 && $day <= self::daysIn($year, $month)
            && ($hour < 24 || (24 === $hour && 0 === $minute && 0 === $second && 0 === $fraction))
            && $minute < 60 && $second < 60;
        if (! $valid) {
            return null;
        }
        $offset = 0;
        if ('' !== $zone && 'Z' !== $zone) {
            $oh = (int) substr($zone, 1, 2);
            $om = (int) substr($zone, 4, 2);
            if ($oh > 23 || $om > 59) {
                return null;
            }
            $offset = ('-' === $zone[0] ? -1 : 1) * ($oh * 60 + $om);
        }
        $days = self::daysFromCivil($year, $month, $day);

        return (float) ((($days * 24 + $hour) * 60 + $minute - $offset) * 60 + $second) * 1000 + $fraction;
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

    private static function daysIn(int $year, int $month): int
    {
        if (2 === $month) {
            $leap = (0 === $year % 4 && 0 !== $year % 100) || 0 === $year % 400;
            return $leap ? 29 : 28;
        }

        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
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
