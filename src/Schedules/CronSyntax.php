<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * The schedule expressions Flux Importer accepts (spec C3, C4): EmDash's `plugin/cron-syntax.ts`, and the next runs
 * EmDash computes for them with croner in UTC (`nextCronTime`). Five fields or one of five aliases; every field
 * checked, and a day of month that none of the listed months has refused, so an accepted expression always has a next
 * run. `cron-cases.json` (the shared fixtures) pins both.
 */
final class CronSyntax
{
    public const CRON_MAX_LENGTH = 256;

    public const CRON_ALIASES = ['@hourly', '@daily', '@weekly', '@monthly', '@yearly'];

    public const CRON_RULE = 'Use five cron fields (minute, hour, day of month, month, day of week) or @hourly, '
        . '@daily, @weekly, @monthly or @yearly; times are UTC';

    /** The aliases as croner expands them. */
    private const EXPANDED = [
        '@hourly'  => '0 * * * *',
        '@daily'   => '0 0 * * *',
        '@weekly'  => '0 0 * * 0',
        '@monthly' => '0 0 1 * *',
        '@yearly'  => '0 0 1 1 *',
    ];

    /** JavaScript's `\s`. */
    private const SPACE = '[\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
        . '\x{3000}\x{FEFF}]';

    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    private const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    /** The most days of each month; February has 29 in a leap year. */
    private const MONTH_DAYS = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    /** How far a next run is looked for: past any run of non-leap years (2097-2103). */
    private const SEARCH_DAYS = 366 * 9;

    /**
     * Null when `$cron` is a schedule Flux Importer accepts, else what is wrong with it, in EmDash's words.
     */
    public static function problem(string $cron): ?string
    {
        if ('' === $cron) {
            return 'The schedule is empty';
        }
        if (! mb_check_encoding($cron, 'UTF-8')) {
            return 'The schedule is not valid UTF-8';
        }
        if (self::utf16Length($cron) > self::CRON_MAX_LENGTH) {
            return sprintf('The schedule is longer than %d characters', self::CRON_MAX_LENGTH);
        }
        if (self::trim($cron) !== $cron) {
            return 'The schedule starts or ends with a space';
        }
        if (str_starts_with($cron, '@')) {
            return in_array($cron, self::CRON_ALIASES, true) ? null : $cron . ' is not an accepted alias';
        }
        $parts = self::split($cron);
        if (5 !== count($parts)) {
            return sprintf('Expected 5 fields, found %d', count($parts));
        }
        foreach ($parts as $i => $part) {
            $field = self::field($i);
            foreach (explode(',', $part) as $item) {
                $problem = self::itemProblem($item, $field);
                if (null !== $problem) {
                    return $problem;
                }
            }
        }
        $never = self::neverDay($parts[2], $parts[3]);

        return null === $never ? null : sprintf('Day %d never occurs in the listed months', $never);
    }

    /**
     * The first run strictly after `$after` (Unix seconds; the fraction is dropped, as croner works to the second),
     * in Unix seconds; null when the expression is refused.
     */
    public static function next(string $cron, float $after): ?int
    {
        if (null !== self::problem($cron)) {
            return null;
        }
        $parts = self::split(self::EXPANDED[$cron] ?? $cron);
        $sets = [];
        foreach ($parts as $i => $part) {
            $values = [];
            foreach (explode(',', $part) as $item) {
                foreach (self::itemValues($item, self::field($i)) as $v) {
                    $values[4 === $i && 7 === $v ? 0 : $v] = true;
                }
            }
            $sets[$i] = $values;
        }
        [$minutes, $hours, $doms, $months, $dows] = $sets;
        $starDom = '*' === $parts[2];
        $starDow = '*' === $parts[4];

        // Croner adds a second, then looks from the next whole minute.
        $start = (int) floor($after) + 1;
        $start += (60 - $start % 60) % 60;
        $day = intdiv($start, 86400) * 86400;
        $fromMinute = intdiv($start - $day, 60);
        for ($d = 0; $d < self::SEARCH_DAYS; $d++, $day += 86400, $fromMinute = 0) {
            [$month, $dom, $dow] = array_map('intval', explode(' ', gmdate('n j w', $day)));
            if (! isset($months[$month])) {
                continue;
            }
            $domMatch = isset($doms[$dom]);
            $dowMatch = isset($dows[$dow]);
            $match = $starDow ? $domMatch : ($starDom ? $dowMatch : $domMatch || $dowMatch);
            if (! $match) {
                continue;
            }
            for ($m = $fromMinute; $m < 1440; $m++) {
                if (isset($hours[intdiv($m, 60)]) && isset($minutes[$m % 60])) {
                    return $day + 60 * $m;
                }
            }
        }

        return null;
    }

    /**
     * @return array{name: string, min: int, max: int, names: list<string>, first: int}
     */
    private static function field(int $i): array
    {
        return [
            ['name' => 'minute', 'min' => 0, 'max' => 59, 'names' => [], 'first' => 0],
            ['name' => 'hour', 'min' => 0, 'max' => 23, 'names' => [], 'first' => 0],
            ['name' => 'day of month', 'min' => 1, 'max' => 31, 'names' => [], 'first' => 0],
            ['name' => 'month', 'min' => 1, 'max' => 12, 'names' => self::MONTHS, 'first' => 1],
            // 0 and 7 are both Sunday, as EmDash's parser reads them.
            ['name' => 'day of week', 'min' => 0, 'max' => 7, 'names' => self::DAYS, 'first' => 0],
        ][$i];
    }

    /**
     * The field's value for `$text`: a number in its range or one of its names; else null.
     *
     * @param string                                                                   $text The item's text.
     * @param array{name: string, min: int, max: int, names: list<string>, first: int} $field
     */
    private static function fieldValue(string $text, array $field): ?int
    {
        if (1 === preg_match('/^[0-9]{1,2}$/D', $text)) {
            $n = (int) $text;
            return $n >= $field['min'] && $n <= $field['max'] ? $n : null;
        }
        $i = array_search(strtolower($text), $field['names'], true);

        return false === $i ? null : $i + $field['first'];
    }

    /**
     * @param string                                                                   $item One item of the field.
     * @param array{name: string, min: int, max: int, names: list<string>, first: int} $field
     */
    private static function itemProblem(string $item, array $field): ?string
    {
        $bad = sprintf(
            '%s: "%s" is not a value from %d to %d, a range or a step',
            $field['name'],
            $item,
            $field['min'],
            $field['max'],
        );
        $pieces = explode('/', $item);
        if (count($pieces) > 2 || '' === $pieces[0]) {
            return $bad;
        }
        [$range, $step] = [$pieces[0], $pieces[1] ?? null];
        if (null !== $step) {
            $n = 1 === preg_match('/^[0-9]{1,2}$/D', $step) ? (int) $step : 0;
            if ($n < 1 || $n > $field['max']) {
                return sprintf('%s: the step in "%s" must be from 1 to %d', $field['name'], $item, $field['max']);
            }
        }
        if ('*' === $range) {
            return null;
        }
        $ends = explode('-', $range);
        if (count($ends) > 2) {
            return $bad;
        }
        $a = self::fieldValue($ends[0], $field);
        if (! isset($ends[1])) {
            if (null === $a) {
                return $bad;
            }
            return null === $step
                ? null
                : sprintf('%s: a step needs * or a range before it, not "%s"', $field['name'], $item);
        }
        $b = self::fieldValue($ends[1], $field);

        return null === $a || null === $b || $a > $b ? $bad : null;
    }

    /**
     * The values one accepted item matches, as croner reads it: `*`, a value or a range, each with an optional step.
     *
     * @param  string                                                                   $item One item of the field.
     * @param  array{name: string, min: int, max: int, names: list<string>, first: int} $field
     * @return list<int>
     */
    private static function itemValues(string $item, array $field): array
    {
        $pieces = explode('/', $item);
        $range = $pieces[0];
        $step = isset($pieces[1]) ? max(1, (int) $pieces[1]) : 1;
        $ends = explode('-', $range);
        if ('*' === $range) {
            [$a, $b] = [$field['min'], $field['max']];
        } else {
            $a = self::fieldValue($ends[0], $field) ?? 0;
            $b = isset($ends[1]) ? (self::fieldValue($ends[1], $field) ?? 0) : $a;
        }

        $values = [];
        for ($v = $a; $v <= $b; $v += $step) {
            $values[] = $v;
        }

        return $values;
    }

    /**
     * The first day of a day-of-month item none of whose days occurs in any listed month: a listed day on its own, a
     * range or a step only when every day it holds never occurs.
     */
    private static function neverDay(string $days, string $months): ?int
    {
        $longest = 0;
        foreach (explode(',', $months) as $item) {
            foreach (self::itemValues($item, self::field(3)) as $m) {
                $longest = max($longest, self::MONTH_DAYS[$m - 1] ?? 31);
            }
        }
        foreach (explode(',', $days) as $item) {
            $values = self::itemValues($item, self::field(2));
            if ([] !== $values && min($values) > $longest) {
                return $values[0];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function split(string $cron): array
    {
        $parts = preg_split('/' . self::SPACE . '+/u', $cron);

        return false === $parts ? [] : $parts;
    }

    private static function trim(string $text): string
    {
        return (string) preg_replace('/^' . self::SPACE . '+|' . self::SPACE . '+$/uD', '', $text);
    }

    private static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
