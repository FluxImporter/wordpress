<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * The date format `"rfc2822"` (template-format.md §12.1; EmDash's `parseRfc2822`, `engine/dates.ts`): RSS 2.0 dates as
 * real feeds write them, with `GMT`, `UT`, the US zone names, one-digit days, no day name or a wrong one, and
 * two-digit years. Not PHP's `DATE_RFC2822`, which refuses `EST`, a missing day name and two-digit years.
 */
final class Rfc2822
{
    public const FORMAT = 'rfc2822';

    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /** RFC 5322 §4.3's zone names, in minutes east of UTC. */
    private const ZONES = [
        'ut' => 0,
        'gmt' => 0,
        'z' => 0,
        'est' => -300,
        'edt' => -240,
        'cst' => -360,
        'cdt' => -300,
        'mst' => -420,
        'mdt' => -360,
        'pst' => -480,
        'pdt' => -420,
    ];

    private const GRAMMAR = '/^(?:(?:mon|tue|wed|thu|fri|sat|sun), ?)?([0-9]{1,2}) ([a-z]{3}) ([0-9]{4}|[0-9]{2})'
        . ' ([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?(?: ([+-][0-9]{4}|[a-z]{1,3}))?$/iD';

    /**
     * The date and time the text writes, and its zone's offset (null when it names none), or null when the text isn't
     * one or names a date or time that doesn't exist.
     *
     * @return array{fields: array{year: int, month: int, day: int, hour: int, minute: int, second: int},
     *     offsetMinutes: ?int}|null
     */
    public static function parse(string $text): ?array
    {
        $cleaned = self::clean($text);
        if (null === $cleaned || 1 !== preg_match(self::GRAMMAR, $cleaned, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $month = array_search(strtolower((string) $m[2]), self::MONTHS, true);
        if (false === $month) {
            return null;
        }
        $month++;
        $year = (int) $m[3];
        if (2 === strlen((string) $m[3])) {
            $year += $year < 50 ? 2000 : 1900;
        }
        $day = (int) $m[1];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = null === $m[6] ? 0 : (int) $m[6];
        if ($hour > 23 || $minute > 59 || $second > 59 || $day < 1 || $day > LuxonFormat::daysInMonth($year, $month)) {
            return null;
        }
        $offset = null;
        $zone = $m[7] ?? null;
        if (null !== $zone) {
            if ('+' === $zone[0] || '-' === $zone[0]) {
                $hh = (int) substr($zone, 1, 2);
                $mm = (int) substr($zone, 3);
                if ($hh > 23 || $mm > 59) {
                    return null;
                }
                $offset = ('-' === $zone[0] ? -1 : 1) * ($hh * 60 + $mm);
            } else {
                $offset = self::ZONES[strtolower($zone)] ?? null;
                if (null === $offset) {
                    return null;
                }
            }
        }

        return [
            'fields' => [
                'year' => $year,
                'month' => $month,
                'day' => $day,
                'hour' => $hour,
                'minute' => $minute,
                'second' => $second,
            ],
            'offsetMinutes' => $offset,
        ];
    }

    /**
     * The written date and time as milliseconds since the epoch, read as if in UTC (LuxonFormat's wall time).
     *
     * @param array{year: int, month: int, day: int, hour: int, minute: int, second: int} $fields
     */
    public static function wall(array $fields): int
    {
        return LuxonFormat::daysFromCivil($fields['year'], $fields['month'], $fields['day']) * 86_400_000
            + $fields['hour'] * 3_600_000 + $fields['minute'] * 60_000 + $fields['second'] * 1000;
    }

    /**
     * Step 1 of §12.1: comments in parentheses (they nest) become a space, each run of space, tab, CR and LF one space,
     * and the text is trimmed of those four only: other whitespace (a no-break space, a form feed) stays, and fails
     * the grammar. Null for an unmatched `(` or `)`.
     */
    private static function clean(string $text): ?string
    {
        $depth = 0;
        $out = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ('(' === $c) {
                if (0 === $depth) {
                    $out .= ' ';
                }
                $depth++;
            } elseif (')' === $c) {
                if (0 === $depth) {
                    return null;
                }
                $depth--;
            } elseif (0 === $depth) {
                $out .= $c;
            }
        }
        if (0 !== $depth) {
            return null;
        }

        return trim((string) preg_replace('/[ \t\r\n]+/', ' ', $out), ' ');
    }
}
