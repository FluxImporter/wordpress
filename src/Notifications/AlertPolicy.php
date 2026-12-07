<?php

declare(strict_types=1);

namespace FluxImporter\Notifications;

/**
 * Which email a schedule's recipients get, and when (WordPress Task 27; EmDash `plugin/notify.ts`, spec "Platform
 * notes", item 1). An alert of a kind goes on the first failure of that kind after a success, and again when the
 * schedule pauses itself; never on a retry that fails the same way. A run's summary goes as the schedule's `summary`
 * says: after every run, only after a problem run, or never.
 */
final class AlertPolicy
{
    public const SUMMARY = 'summary';

    public const FETCH_FAILED = 'fetch_failed';

    public const SOURCE_SYNTAX = 'source_syntax';

    public const TOO_FEW_RECORDS = 'too_few_records';

    public const SCHEDULE_PAUSED = 'schedule_paused';

    /** Every kind, the summary first (EmDash `NotificationKind`). */
    public const KINDS = [
        self::SUMMARY,
        self::FETCH_FAILED,
        self::SOURCE_SYNTAX,
        self::TOO_FEW_RECORDS,
        self::SCHEDULE_PAUSED,
    ];

    /** The reader codes of a source that could not be parsed (EmDash `SOURCE_SYNTAX_ERRORS`). */
    public const SOURCE_SYNTAX_CODES = ['csv_syntax', 'source_syntax'];

    /**
     * First failure of a kind after a success, or a pause; never a repeat (EmDash `shouldAlert`). `$lastLaunch` is the
     * most recent failed launch in the schedule's current run of failures, or null when there is none.
     *
     * @param array<string, mixed>|null $lastLaunch
     */
    public static function shouldAlert(?array $lastLaunch, string $kind, bool $pausing): bool
    {
        if ($pausing) {
            return true;
        }
        if ('failed' !== ($lastLaunch['outcome'] ?? null)) {
            return true;
        }

        return self::launchKind($lastLaunch) !== $kind;
    }

    /**
     * The alert kind a failed launch was (EmDash `launchKindOf`): a source the reader could not parse, else a fetch
     * failure. The reader's code is kept on the launch as `sourceCode` (WordPress's launch code for it is the
     * runner's `SOURCE_ERROR`); an older launch's code is read as it is.
     *
     * @param array<string, mixed> $launch
     */
    public static function launchKind(array $launch): string
    {
        foreach (['sourceCode', 'errorCode'] as $key) {
            $code = $launch[$key] ?? null;
            if (is_string($code) && self::syntax($code)) {
                return self::SOURCE_SYNTAX;
            }
        }

        return self::FETCH_FAILED;
    }

    /**
     * The alert kind of a failed launch (EmDash `launchAlertKind`): a source the reader could not parse, else the
     * schedule pausing itself, else a fetch failure (any transient failure counts as one).
     */
    public static function launchAlertKind(?string $sourceCode, bool $pausing): string
    {
        if (null !== $sourceCode && self::syntax($sourceCode)) {
            return self::SOURCE_SYNTAX;
        }

        return $pausing ? self::SCHEDULE_PAUSED : self::FETCH_FAILED;
    }

    /**
     * Whether `$code` is a reader's syntax error, in any case.
     */
    public static function syntax(string $code): bool
    {
        return in_array(strtolower($code), self::SOURCE_SYNTAX_CODES, true);
    }

    /**
     * "Problems" (spec item 1): the job failed, any record failed, or the missing phase refused.
     *
     * @param array<string, mixed> $job The job, as `JobRepository` reads it.
     */
    public static function isProblemRun(array $job, string $outcome): bool
    {
        return 'failed' === ($job['status'] ?? null)
            || (int) ($job['counters']['failed'] ?? 0) > 0
            || 'missing_refused' === $outcome;
    }

    /**
     * What a finished scheduled job's recipients are told (EmDash `runNoticeKind`): an alert (it replaces the summary,
     * which its text holds), a summary as `notify.summary` says, or nothing (null). `$outcome` is the run's
     * (`RunVerdict`), and `$pausing` whether the run pauses the enabled schedule.
     *
     * @param array<string, mixed>                                  $job
     * @param array{recipients: list<string>, summary: string}|null $notify
     * @param array<string, mixed>|null                             $lastLaunch
     */
    public static function runNoticeKind(
        array $job,
        ?array $notify,
        ?array $lastLaunch,
        string $outcome,
        bool $pausing
    ): ?string {
        if (null === $notify || [] === $notify['recipients']) {
            return null;
        }
        $code = $job['error']['code'] ?? null;
        $alert = match (true) {
            self::TOO_FEW_RECORDS === $outcome => self::TOO_FEW_RECORDS,
            'failed' === ($job['status'] ?? null) && is_string($code) && self::syntax($code) => self::SOURCE_SYNTAX,
            $pausing => self::SCHEDULE_PAUSED,
            default => null,
        };
        if (null !== $alert && self::shouldAlert($lastLaunch, $alert, $pausing)) {
            return $alert;
        }
        if ('always' === $notify['summary']) {
            return self::SUMMARY;
        }
        if ('problems' === $notify['summary'] && self::isProblemRun($job, $outcome)) {
            return self::SUMMARY;
        }

        return null;
    }
}
