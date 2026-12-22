<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * The rules of `publishedAt`, the entry's original published date (template-format.md §11.1, D13, D15-D17): which
 * text is a WordPress zero date, the whole-second truncation, the year floor, the 60-second future rule, when
 * `publishAt` schedules the record instead, and whether a value named its timezone.
 */
final class PublishedAt
{
    /** The earliest date WordPress's `DATETIME` column holds: 1000-01-01T00:00:00.000Z, in milliseconds. */
    public const FLOOR_MS = -30610224000000;

    /** A date this far ahead of now, or more, is in the future (WordPress's own one-minute rule). */
    public const FUTURE_MS = 60000;

    public const FLOOR_MESSAGE = 'The published date is before the year 1000';

    public const FUTURE_MESSAGE = 'The published date is in the future; use publishAt to schedule';

    public const SCHEDULED_CODE = 'published_date_scheduled';

    public const SCHEDULED_MESSAGE = 'The entry is scheduled, so its date was left as it is';

    public const NO_TIMEZONE_CODE = 'published_date_no_timezone';

    public const NO_TIMEZONE_WARNING = 'Some publishedAt values had no timezone and were read as UTC. Set '
        . 'publishedAt.tz to the source\'s timezone, or to UTC if that is right.';

    /** WordPress's "no date yet" (D13): empty, whatever the format. */
    private const ZERO_DATES = ['0000-00-00 00:00:00', '0000-00-00T00:00:00', '0000-00-00'];

    public static function isZeroDate(mixed $raw): bool
    {
        return is_string($raw) && in_array(ValueConverters::jsTrim($raw), self::ZERO_DATES, true);
    }

    /**
     * Milliseconds of a UTC ISO instant as `LuxonFormat::iso()` writes it (`yyyy-MM-ddTHH:mm:ss.SSSZ`), or null.
     */
    public static function ms(string $iso): ?int
    {
        if (1 !== preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)\.(\d{3})Z$/D', $iso, $m)) {
            return null;
        }
        $days = LuxonFormat::daysFromCivil((int) $m[1], (int) $m[2], (int) $m[3]);

        return $days * 86400000 + (int) $m[4] * 3600000 + (int) $m[5] * 60000 + (int) $m[6] * 1000 + (int) $m[7];
    }

    /** The instant's whole second, toward the past (D16), in milliseconds. */
    public static function truncate(int $ms): int
    {
        $rest = $ms % 1000;

        return $ms - ($rest < 0 ? $rest + 1000 : $rest);
    }

    /** Whether the truncated date is 60 seconds or more after now, also truncated (§11.1). */
    public static function inFuture(int $truncatedMs, int $nowMs): bool
    {
        return $truncatedMs - self::truncate($nowMs) >= self::FUTURE_MS;
    }

    /**
     * Whether the record's `publishAt` schedules it (D15): a time after now, by the test `RecordWriter::writePost()`
     * makes before it writes the post `future`.
     */
    public static function scheduledBy(?string $publishAt, int $nowMs): bool
    {
        if (null === $publishAt) {
            return false;
        }
        $at = strtotime($publishAt);

        return false !== $at && $at > intdiv($nowMs, 1000);
    }

    /**
     * Whether text read for `publishedAt` named no timezone (D17): ISO 8601 text with no `Z` or offset after its time,
     * or a date-only value, or text read with a format that has no unquoted `Z` or `z` token. Unix times name an
     * instant, and `"rfc2822"` text names one when it ends in a zone (§12.1).
     */
    public static function namesNoTimezone(string $text, ?string $format, int $nowMs): bool
    {
        if ('unix' === $format || 'unixMs' === $format) {
            return false;
        }
        if (Rfc2822::FORMAT === $format) {
            $read = Rfc2822::parse(ValueConverters::jsTrim($text));

            return null !== $read && null === $read['offsetMinutes'];
        }
        if (null === $format) {
            $zone = Zone::named('UTC');
            $parsed = null === $zone ? null : LuxonFormat::parseIso(ValueConverters::jsTrim($text), $zone, $nowMs);

            return null !== $parsed && null === $parsed['offset'];
        }
        foreach (LuxonFormat::split($format) as $part) {
            if (! $part['literal'] && 1 === preg_match('/^[Zz]+$/D', $part['text'])) {
                return false;
            }
        }

        return true;
    }
}
