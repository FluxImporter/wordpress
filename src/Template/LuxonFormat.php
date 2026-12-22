<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * The part of Luxon a template's dates use: `DateTime.fromFormat`, `DateTime.fromISO` and `toFormat`, with English
 * names, for the tokens template-format.md §5 lists. Parsing gives the written wall-clock time (as milliseconds
 * since the epoch, read as if in UTC) and the offset or zone the text named, if any; ValueConverters turns that into
 * an instant as EmDash's dateConverter does.
 */
final class LuxonFormat
{
    private const DAY_MS = 86_400_000;

    public const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public const MONTHS_LONG = [
        'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November',
        'December',
    ];

    public const WEEKDAYS_SHORT = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public const WEEKDAYS_LONG = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** Tokens both parsing and formatting implement. */
    private const TOKENS = [
        'y', 'yy', 'yyyy', 'M', 'MM', 'MMM', 'MMMM', 'L', 'LL', 'LLL', 'LLLL', 'd', 'dd', 'o', 'ooo', 'E', 'EEE',
        'EEEE', 'c', 'ccc', 'cccc', 'H', 'HH', 'h', 'hh', 'a', 'm', 'mm', 's', 'ss', 'S', 'SSS', 'Z', 'ZZ', 'ZZZ', 'z',
    ];

    /**
     * Unix seconds and milliseconds, for output only: formatting writes them, while `parse` reads them as the literal
     * letters "X" and "x" (any case), as Luxon 3.7.2's `fromFormat` does. A source of Unix times uses `"unix"` or
     * `"unixMs"` instead (template-format.md §5).
     */
    private const UNIX_TOKENS = ['X', 'x'];

    /** The formats a `format` names instead of giving Luxon tokens. */
    private const NAMED = ['unix', 'unixMs', Rfc2822::FORMAT];

    private const TIME = '([0-9][0-9])(?::?([0-9][0-9])(?::?([0-9][0-9])(?:[.,]([0-9]{1,30}))?)?)?'
        . '(?:(Z)|([+-][0-9][0-9])(?::?([0-9][0-9]))?)?';

    /**
     * Luxon's `Formatter.parseFormat`: runs of one character are tokens, `'…'` is literal text, `''` a quote, and a
     * run of whitespace is literal.
     *
     * @return list<array{literal: bool, text: string}>
     */
    public static function split(string $format): array
    {
        $chars = preg_split('//u', $format, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $splits = [];
        $current = null;
        $full = '';
        $bracketed = false;
        foreach ($chars as $c) {
            if ("'" === $c) {
                if ('' !== $full || $bracketed) {
                    $splits[] = [
                        'literal' => $bracketed || 1 === preg_match('/^\s+$/u', $full),
                        'text' => '' === $full ? "'" : $full,
                    ];
                }
                $current = null;
                $full = '';
                $bracketed = ! $bracketed;
            } elseif ($bracketed || $c === $current) {
                $full .= $c;
            } else {
                if ('' !== $full) {
                    $splits[] = ['literal' => 1 === preg_match('/^\s+$/u', $full), 'text' => $full];
                }
                $full = $c;
                $current = $c;
            }
        }
        if ('' !== $full) {
            $splits[] = ['literal' => $bracketed || 1 === preg_match('/^\s+$/u', $full), 'text' => $full];
        }

        return $splits;
    }

    /**
     * Whether `$format` is a named format, not Luxon tokens: `"unix"` and `"unixMs"` (template-format.md §5) and
     * `"rfc2822"` (§12.1). The token check doesn't apply to them.
     */
    public static function isNamed(string $format): bool
    {
        return in_array($format, self::NAMED, true);
    }

    /**
     * The first token of `$format` WordPress doesn't implement (template-format.md §5), or null. A run of ASCII
     * letters outside quotes is a token; anything else is literal.
     */
    public static function unsupportedToken(string $format): ?string
    {
        $allowed = array_merge(self::TOKENS, self::UNIX_TOKENS);
        foreach (self::split($format) as $part) {
            if ($part['literal'] || 1 !== preg_match('/^[A-Za-z]+$/', $part['text'])) {
                continue;
            }
            if (! in_array($part['text'], $allowed, true)) {
                return $part['text'];
            }
        }

        return null;
    }

    /**
     * `DateTime.fromFormat` with Luxon's whole-string, case-insensitive matching.
     *
     * @return array{wall: int, offset: ?int, zone: ?Zone, zoneName: ?string, dateOnly: bool}|null Null when the text
     *         doesn't match or names no valid date.
     */
    public static function parse(string $text, string $format, Zone $zone, int $nowMs): ?array
    {
        $regex = '';
        $units = [];
        $timeTokens = false;
        foreach (self::split($format) as $part) {
            $token = $part['text'];
            // `X` and `x` are output tokens only: Luxon's parser reads them, as any token it has no parser for, as the
            // literal letters, matched case-insensitively (`yyyy-MM-dd X` reads "2024-01-02 x"). `unix` and
            // `unixMs` read Unix times.
            $pattern = $part['literal'] ? null : self::tokenPattern($token);
            if (null === $pattern) {
                $regex .= preg_quote($token, '/');
                continue;
            }
            $regex .= '(' . $pattern . ')';
            $units[] = $token;
            $timeTokens = $timeTokens || 1 === preg_match('/^[HhmsSaZz]/', $token);
        }
        // A format without a single unit token reads no date in Luxon, whatever the text.
        if ([] === $units || 1 !== preg_match('/^' . $regex . '$/iu', $text, $m)) {
            return null;
        }
        $found = [];
        foreach ($units as $i => $token) {
            $found[$token[0]] = [$token, $m[$i + 1]];
        }

        $values = [];
        $offset = null;
        $named = null;
        $zoneName = null;
        foreach ($found as $letter => [$token, $value]) {
            switch ($letter) {
                case 'y':
                    $year = (int) $value;
                    if ('yy' === $token && $year <= 99) {
                        $year += $year > 60 ? 1900 : 2000;
                    }
                    $values['year'] = $year;
                    break;
                case 'M':
                case 'L':
                    $values['month'] = self::nameIndex($token, $value, self::MONTHS_SHORT, self::MONTHS_LONG);
                    break;
                case 'd':
                    $values['day'] = (int) $value;
                    break;
                case 'o':
                    $values['ordinal'] = (int) $value;
                    break;
                case 'E':
                case 'c':
                    $values['weekday'] = self::nameIndex($token, $value, self::WEEKDAYS_SHORT, self::WEEKDAYS_LONG);
                    break;
                case 'H':
                case 'h':
                    $values['hour'] = (int) $value;
                    break;
                case 'm':
                    $values['minute'] = (int) $value;
                    break;
                case 's':
                    $values['second'] = (int) $value;
                    break;
                case 'S':
                    $values['millisecond'] = (int) $value;
                    break;
                case 'Z':
                    $offset = self::offsetMinutes($value);
                    break;
                case 'z':
                    $zoneName = $value;
                    $named = Zone::named($value);
                    if (null === $named) {
                        return null;
                    }
                    break;
            }
        }
        if (isset($found['a'])) {
            if (isset($found['H'])) {
                return null;
            }
            $pm = 'pm' === strtolower($found['a'][1]);
            if (isset($values['hour'])) {
                if ($values['hour'] < 12 && $pm) {
                    $values['hour'] += 12;
                } elseif (12 === $values['hour'] && ! $pm) {
                    $values['hour'] = 0;
                }
            }
        }

        $wall = self::fromObject($values, $nowMs, $named ?? self::fillZone($offset, $zone));
        if (null === $wall) {
            return null;
        }

        return [
            'wall'     => $wall,
            'offset'   => $offset,
            'zone'     => $named,
            'zoneName' => $zoneName,
            'dateOnly' => ! $timeTokens,
        ];
    }

    /**
     * `DateTime.fromISO`: calendar, week and ordinal dates, basic or extended, with an optional `T` time, fraction
     * and offset, or a time alone (today).
     *
     * @return array{wall: int, offset: ?int, zone: ?Zone, zoneName: ?string, dateOnly: bool}|null
     */
    public static function parseIso(string $text, Zone $zone, int $nowMs): ?array
    {
        $time = '(?:[Tt]' . self::TIME . ')?';
        $values = [];
        $calendar = '/^([+-][0-9]{6}|[0-9]{4})(?:-?([0-9][0-9])(?:-?([0-9][0-9]))?)?' . $time . '$/D';
        if (1 === preg_match($calendar, $text, $m)) {
            $values = ['year' => (int) $m[1], 'month' => self::group($m, 2) ?? 1, 'day' => self::group($m, 3) ?? 1];
            $t = 4;
        } elseif (1 === preg_match('/^([0-9]{4})-?W([0-9][0-9])(?:-?([0-9]))?' . $time . '$/D', $text, $m)) {
            $date = self::fromWeek((int) $m[1], (int) $m[2], self::group($m, 3) ?? 1);
            if (null === $date) {
                return null;
            }
            $values = $date;
            $t = 4;
        } elseif (1 === preg_match('/^([0-9]{4})-?([0-9]{3})' . $time . '$/D', $text, $m)) {
            $values = ['year' => (int) $m[1], 'ordinal' => (int) $m[2]];
            $t = 3;
        } elseif (1 === preg_match('/^' . self::TIME . '$/D', $text, $m)) {
            $t = 1;
        } else {
            return null;
        }
        $offset = null;
        if ('' !== ($m[$t] ?? '')) {
            $values['hour'] = (int) $m[$t];
            $values['minute'] = self::group($m, $t + 1) ?? 0;
            $values['second'] = self::group($m, $t + 2) ?? 0;
            $fraction = $m[$t + 3] ?? '';
            $values['millisecond'] = '' === $fraction ? 0 : (int) floor((float) ('0.' . $fraction) * 1000);
            if ('Z' === ($m[$t + 4] ?? '')) {
                $offset = 0;
            } elseif ('' !== ($m[$t + 5] ?? '')) {
                $offset = self::offsetMinutes($m[$t + 5] . ('' === ($m[$t + 6] ?? '') ? '' : ':' . $m[$t + 6]));
            }
        }
        $wall = self::fromObject($values, $nowMs, self::fillZone($offset, $zone));
        if (null === $wall) {
            return null;
        }

        return [
            'wall'     => $wall,
            'offset'   => $offset,
            'zone'     => null,
            'zoneName' => null,
            'dateOnly' => '' === ($m[$t] ?? ''),
        ];
    }

    /**
     * The zone whose "now" fills the units the text leaves out (the day of `HH:mm`, the month of `d`). EmDash reads
     * text without an offset a second time in UTC to take its written fields (`engine/dates.ts`), so the missing
     * units come from now in UTC, except under a fixed-offset `tz`, which it reads in once.
     */
    private static function fillZone(?int $offset, Zone $zone): Zone
    {
        if (null !== $offset) {
            return Zone::ofMinutes($offset);
        }

        return $zone->isUniversal() ? $zone : Zone::utc();
    }

    /** `toFormat` of the instant `$ms` in `$zone`. */
    public static function format(int $ms, string $format, Zone $zone): string
    {
        $offset = $zone->offset($ms);
        $c = self::civil($ms + $offset * 60_000);
        $out = '';
        foreach (self::split($format) as $part) {
            $out .= $part['literal'] ? $part['text'] : self::formatToken($part['text'], $c, $offset, $zone, $ms);
        }

        return $out;
    }

    /** `toISO()` in UTC: `2024-03-01T08:00:00.000Z`. */
    public static function iso(int $ms): string
    {
        $c = self::civil($ms);

        return sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d.%03dZ',
            $c['year'],
            $c['month'],
            $c['day'],
            $c['hour'],
            $c['minute'],
            $c['second'],
            $c['millisecond'],
        );
    }

    /**
     * The fields of `$ms` read as UTC.
     *
     * @return array{year: int, month: int, day: int, hour: int, minute: int, second: int, millisecond: int,
     *               weekday: int, ordinal: int}
     */
    public static function civil(int $ms): array
    {
        $days = intdiv($ms - self::mod($ms, self::DAY_MS), self::DAY_MS);
        $rest = self::mod($ms, self::DAY_MS);
        [$year, $month, $day] = self::civilFromDays($days);

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'hour' => intdiv($rest, 3_600_000),
            'minute' => intdiv($rest % 3_600_000, 60_000),
            'second' => intdiv($rest % 60_000, 1000),
            'millisecond' => $rest % 1000,
            'weekday' => self::mod($days + 3, 7) + 1,
            'ordinal' => $days - self::daysFromCivil($year, 1, 1) + 1,
        ];
    }

    /** Days since 1970-01-01 of a proleptic Gregorian date. */
    public static function daysFromCivil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }

    public static function daysInMonth(int $year, int $month): int
    {
        return match ($month) {
            2 => self::isLeap($year) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function civilFromDays(int $z): array
    {
        $z += 719468;
        $era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $y = $yoe + $era * 400;
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp + ($mp < 10 ? 3 : -9);

        return [$m <= 2 ? $y + 1 : $y, $m, $d];
    }

    private static function isLeap(int $year): bool
    {
        return 0 === $year % 4 && (0 !== $year % 100 || 0 === $year % 400);
    }

    private static function mod(int $a, int $b): int
    {
        return (($a % $b) + $b) % $b;
    }

    /**
     * Luxon's `fromObject` for parsed units: units before the first one given come from now in `$zone`, units after
     * it default to their lowest value; then the date and time are checked. Returns the wall time as UTC
     * milliseconds.
     *
     * @param array<string, int> $v
     */
    private static function fromObject(array $v, int $nowMs, Zone $zone): ?int
    {
        $now = self::civil($nowMs + $zone->offset($nowMs) * 60_000);
        $hasOrdinal = isset($v['ordinal']);
        $hasMonthDay = isset($v['month']) || isset($v['day']);
        if ($hasOrdinal && $hasMonthDay) {
            return null;
        }
        $hasGregor = isset($v['year']) || $hasMonthDay;
        if (isset($v['weekday']) && ! $hasGregor && ! $hasOrdinal) {
            // Luxon reads a weekday alone in the current ISO week.
            $week = self::isoWeek($now['year'], $now['month'], $now['day']);
            $date = self::fromWeek($week[0], $week[1], $v['weekday']);
            if (null === $date) {
                return null;
            }
            $v = array_merge($v, $date);
            unset($v['weekday']);
        }
        $units = $hasOrdinal
            ? ['year', 'ordinal', 'hour', 'minute', 'second', 'millisecond']
            : ['year', 'month', 'day', 'hour', 'minute', 'second', 'millisecond'];
        $lowest = ['year' => 1, 'month' => 1, 'day' => 1, 'ordinal' => 1, 'hour' => 0, 'minute' => 0, 'second' => 0,
            'millisecond' => 0];
        $foundFirst = false;
        foreach ($units as $unit) {
            if (isset($v[$unit])) {
                $foundFirst = true;
            } elseif ($foundFirst) {
                $v[$unit] = $lowest[$unit];
            } else {
                $v[$unit] = 'ordinal' === $unit ? $now['ordinal'] : $now[$unit];
            }
        }
        $year = $v['year'];
        if ($hasOrdinal) {
            $days = self::isLeap($year) ? 366 : 365;
            if ($v['ordinal'] < 1 || $v['ordinal'] > $days) {
                return null;
            }
            $day = self::daysFromCivil($year, 1, 1) + $v['ordinal'] - 1;
        } else {
            if ($v['month'] < 1 || $v['month'] > 12 || $v['day'] < 1) {
                return null;
            }
            if ($v['day'] > self::daysInMonth($year, $v['month'])) {
                return null;
            }
            $day = self::daysFromCivil($year, $v['month'], $v['day']);
        }
        $midnight24 = 24 === $v['hour'] && 0 === $v['minute'] && 0 === $v['second'] && 0 === $v['millisecond'];
        if (($v['hour'] < 0 || $v['hour'] > 23) && ! $midnight24) {
            return null;
        }
        if ($v['minute'] > 59 || $v['second'] > 59 || $v['millisecond'] > 999) {
            return null;
        }
        if (isset($v['weekday']) && self::mod($day + 3, 7) + 1 !== $v['weekday']) {
            return null;
        }

        return $day * self::DAY_MS + $v['hour'] * 3_600_000 + $v['minute'] * 60_000 + $v['second'] * 1000
            + $v['millisecond'];
    }

    /**
     * The ISO week-numbering year and week of a date.
     *
     * @return array{0: int, 1: int}
     */
    private static function isoWeek(int $year, int $month, int $day): array
    {
        $days = self::daysFromCivil($year, $month, $day);
        $weekday = self::mod($days + 3, 7) + 1;
        $thursday = $days + 4 - $weekday;
        $weekYear = self::civilFromDays($thursday)[0];
        $week = intdiv($thursday - self::daysFromCivil($weekYear, 1, 1), 7) + 1;

        return [$weekYear, $week];
    }

    /**
     * The date of an ISO week date, or null for a week the year doesn't have.
     *
     * @return array{year: int, month: int, day: int}|null
     */
    private static function fromWeek(int $weekYear, int $week, int $weekday): ?array
    {
        $weeks = self::isoWeek($weekYear, 12, 28)[1];
        if ($week < 1 || $week > $weeks || $weekday < 1 || $weekday > 7) {
            return null;
        }
        $jan4 = self::daysFromCivil($weekYear, 1, 4);
        $monday = $jan4 - (self::mod($jan4 + 3, 7));
        [$y, $m, $d] = self::civilFromDays($monday + ($week - 1) * 7 + $weekday - 1);

        return ['year' => $y, 'month' => $m, 'day' => $d];
    }

    /**
     * @param array<int, string> $m
     */
    private static function group(array $m, int $i): ?int
    {
        return isset($m[$i]) && '' !== $m[$i] ? (int) $m[$i] : null;
    }

    /** Minutes of `+5`, `-05:30` or `+0530`, signed as Luxon's `signedOffset`. */
    private static function offsetMinutes(string $text): int
    {
        preg_match('/^([+-])([0-9]{1,2})(?::?([0-9]{2}))?$/', $text, $m);
        $hours = (int) ($m[2] ?? 0);
        $minutes = (int) ($m[3] ?? 0);
        $total = $hours * 60 + $minutes;

        return '-' === ($m[1] ?? '+') ? -$total : $total;
    }

    private static function tokenPattern(string $token): ?string
    {
        $names = static fn (array $list): string => implode('|', array_map(
            static fn (string $n): string => preg_quote($n, '/'),
            $list,
        ));

        return match ($token) {
            'y' => '[0-9]{1,6}',
            'yy' => '[0-9]{2,4}',
            'yyyy' => '[0-9]{4}',
            'M', 'L', 'd', 'H', 'h', 'm', 's' => '[0-9]{1,2}',
            'MM', 'LL', 'dd', 'HH', 'hh', 'mm', 'ss' => '[0-9]{2}',
            'MMM', 'LLL' => $names(self::MONTHS_SHORT),
            'MMMM', 'LLLL' => $names(self::MONTHS_LONG),
            'o', 'S' => '[0-9]{1,3}',
            'ooo', 'SSS' => '[0-9]{3}',
            'E', 'c' => '[0-9]',
            'EEE', 'ccc' => $names(self::WEEKDAYS_SHORT),
            'EEEE', 'cccc' => $names(self::WEEKDAYS_LONG),
            'a' => 'AM|PM',
            'Z', 'ZZ' => '[+-][0-9]{1,2}(?::[0-9]{2})?',
            'ZZZ' => '[+-][0-9]{1,2}(?:[0-9]{2})?',
            'z' => '[a-z_+\-\/]{1,256}?',
            default => null,
        };
    }

    /**
     * @param list<string> $short
     * @param list<string> $long
     */
    private static function nameIndex(string $token, string $value, array $short, array $long): int
    {
        if (strlen($token) < 3) {
            return (int) $value;
        }
        $list = 3 === strlen($token) ? $short : $long;
        foreach ($list as $i => $name) {
            if (0 === strcasecmp($name, $value)) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * @param array{year: int, month: int, day: int, hour: int, minute: int, second: int, millisecond: int,
     *              weekday: int, ordinal: int} $c
     */
    private static function formatToken(string $token, array $c, int $offset, Zone $zone, int $ms): string
    {
        $hour12 = 0 === $c['hour'] % 12 ? 12 : $c['hour'] % 12;

        return match ($token) {
            'y' => (string) $c['year'],
            'yy' => sprintf('%02d', (int) substr((string) $c['year'], -2)),
            'yyyy' => sprintf('%04d', $c['year']),
            'M', 'L' => (string) $c['month'],
            'MM', 'LL' => sprintf('%02d', $c['month']),
            'MMM', 'LLL' => self::MONTHS_SHORT[$c['month'] - 1],
            'MMMM', 'LLLL' => self::MONTHS_LONG[$c['month'] - 1],
            'd' => (string) $c['day'],
            'dd' => sprintf('%02d', $c['day']),
            'o' => (string) $c['ordinal'],
            'ooo' => sprintf('%03d', $c['ordinal']),
            'E', 'c' => (string) $c['weekday'],
            'EEE', 'ccc' => self::WEEKDAYS_SHORT[$c['weekday'] - 1],
            'EEEE', 'cccc' => self::WEEKDAYS_LONG[$c['weekday'] - 1],
            'H' => (string) $c['hour'],
            'HH' => sprintf('%02d', $c['hour']),
            'h' => (string) $hour12,
            'hh' => sprintf('%02d', $hour12),
            'a' => $c['hour'] < 12 ? 'AM' : 'PM',
            'm' => (string) $c['minute'],
            'mm' => sprintf('%02d', $c['minute']),
            's' => (string) $c['second'],
            'ss' => sprintf('%02d', $c['second']),
            'S' => (string) $c['millisecond'],
            'SSS' => sprintf('%03d', $c['millisecond']),
            'Z' => Zone::formatOffset($offset, 'narrow'),
            'ZZ' => Zone::formatOffset($offset, 'short'),
            'ZZZ' => Zone::formatOffset($offset, 'techie'),
            'z' => $zone->name,
            'X' => (string) intdiv($ms - self::mod($ms, 1000), 1000),
            'x' => (string) $ms,
            default => $token,
        };
    }
}
