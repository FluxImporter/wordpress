<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * The job option and schedule setting `minRecords` (EmDash Task 30; spec "Platform notes", item 2): a whole number from
 * 1 to `MAX`. Before any write, a job counts the records its template's filter keeps; below the minimum it fails with
 * `TOO_FEW_RECORDS` and EmDash's message (`engine/batch.ts` `tooFewMessage`). The name, the limit and the code are
 * shared with EmDash as written.
 */
final class MinRecords
{
    /** The largest `minRecords` (EmDash's `MIN_RECORDS_MAX`). */
    public const MAX = 1000000;

    /** The job error below the minimum (EmDash's `TOO_FEW_RECORDS`), in capitals on both platforms. */
    public const CODE = 'TOO_FEW_RECORDS';

    /** Why an option is refused (`invalid_options`; EmDash's `checkMinRecords`). */
    public const RULE = 'minRecords must be a whole number from 1 to 1,000,000';

    /**
     * The job's error when `$count` records are below `$min`; null when there is no minimum or the count reaches it.
     *
     * @return ?array{code: string, message: string}
     */
    public static function check(int $count, ?int $min): ?array
    {
        if (null === $min || $count >= $min) {
            return null;
        }

        return [
            'code' => self::CODE,
            'message' => sprintf(
                'The source has %s %s; this import needs at least %s',
                number_format($count),
                1 === $count ? 'record' : 'records',
                number_format($min),
            ),
        ];
    }

    /**
     * Why `$value` is no `minRecords` (`RULE`), or null when it is one. A whole number written as a float (`7.0`)
     * counts, as JSON doesn't tell them apart.
     */
    public static function problem(mixed $value): ?string
    {
        return null === self::of($value) ? self::RULE : null;
    }

    /**
     * `$value` as a `minRecords`, or null when it isn't one.
     */
    public static function of(mixed $value): ?int
    {
        if (is_float($value) && floor($value) === $value && abs($value) <= self::MAX) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 1 && $value <= self::MAX ? $value : null;
    }
}
