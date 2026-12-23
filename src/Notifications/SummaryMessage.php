<?php

declare(strict_types=1);

namespace FluxImporter\Notifications;

use FluxImporter\Jobs\MinRecords;
use FluxImporter\Schedules\PauseWords;
use FluxImporter\Schedules\RunVerdict;

/**
 * The emails' plain text (WordPress Task 27; EmDash `plugin/notify.ts`, the earlier proposal's "Client-facing email
 * digest"): a run's summary, an alert that leads with the problem and holds the summary, and an alert about a launch
 * that made no job. Subjects read "Import report: <schedule> · <site> · <date>" and "Import problem: <schedule> ·
 * <site> · <problem>"; times are in UTC.
 *
 * No engine or provider message goes out but `TOO_FEW_RECORDS`', which the runner builds from two numbers: a message
 * can hold anything an exception said (a URL with a token, a host, an address), so an error is its code and a fixed
 * sentence. The source is its name and host, never its URL.
 *
 * @phpstan-type Site array{name: string, admin: string}
 * @phpstan-type Details array{
 *     failedRows?: list<array{key: ?string, seq: int, message: string}>,
 *     source?: string|null,
 *     nextRunAt?: string|null,
 *     pause?: string|null,
 *     paused?: bool
 * }
 * @phpstan-type LaunchDetails array{
 *     code: string,
 *     at: string,
 *     pause?: string|null,
 *     failures: int,
 *     failuresToPause: int,
 *     source?: string|null,
 *     nextRunAt?: string|null,
 *     paused?: bool,
 *     stopped?: bool
 * }
 */
final class SummaryMessage
{
    /** Failed rows a summary lists (EmDash `FAILED_ROWS_LISTED`). */
    public const FAILED_ROWS_LISTED = 10;

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** A code that may be echoed in an email (EmDash `SAFE_CODE`). */
    private const SAFE_CODE = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/D';

    /** `TOO_FEW_RECORDS`' message as the runner writes it (`MinRecords::check`): two numbers and fixed words. */
    private const TOO_FEW_MESSAGE = '/^The source has [\d,]+ records?; this import needs at least [\d,]+$/D';

    /**
     * A run's email: its summary (`$kind` `summary`), or an alert that leads with the problem.
     *
     * @param  string               $kind     An `AlertPolicy` kind.
     * @param  array<string, mixed> $job      The job, as `JobRepository` reads it.
     * @param  array<string, mixed> $schedule The schedule (its `name`).
     * @param  Site                 $site     The site's name and the URL of `wp-admin/admin.php`.
     * @param  Details              $details
     * @return array{subject: string, text: string}
     */
    public static function run(string $kind, array $job, array $schedule, array $site, array $details = []): array
    {
        $at = self::finishedAt($job);
        $body = self::summaryLines($job, $schedule, $site, $details);
        if (AlertPolicy::SUMMARY === $kind) {
            return ['subject' => self::subject($kind, $schedule, $site, $at), 'text' => implode("\n", $body) . "\n"];
        }
        $lines = [];
        // The summary below gives the error.
        if (AlertPolicy::TOO_FEW_RECORDS === $kind) {
            $lines[] = __(
                'The import stopped before changing anything: the source had too few records.',
                'flux-importer',
            );
        } elseif (AlertPolicy::SOURCE_SYNTAX === $kind) {
            $lines[] = __('The import stopped: the source could not be read.', 'flux-importer');
        }
        $pause = $details['pause'] ?? null;
        if (is_string($pause)) {
            $lines[] = self::pausedLine($pause);
        }

        return [
            'subject' => self::subject($kind, $schedule, $site, $at),
            'text' => implode("\n", [...$lines, '', ...$body]) . "\n",
        ];
    }

    /**
     * An alert about a launch that made no job.
     *
     * @param  string               $kind     An `AlertPolicy` kind.
     * @param  array<string, mixed> $schedule
     * @param  Site                 $site
     * @param  LaunchDetails        $details
     * @return array{subject: string, text: string}
     */
    public static function launch(string $kind, array $schedule, array $site, array $details): array
    {
        $problems = [
            AlertPolicy::FETCH_FAILED => __('the feed could not be fetched', 'flux-importer'),
            AlertPolicy::SOURCE_SYNTAX => __('the source could not be read', 'flux-importer'),
            AlertPolicy::TOO_FEW_RECORDS => __('the source had too few records', 'flux-importer'),
            AlertPolicy::SCHEDULE_PAUSED => __('the import could not be started', 'flux-importer'),
        ];
        $code = 1 === preg_match(self::SAFE_CODE, $details['code']) ? $details['code'] : 'INTERNAL_ERROR';
        $stopped = true === ($details['stopped'] ?? false);
        $lines = [
            sprintf(
                $stopped
                    /* translators: 1: the schedule's name, 2: a date and time in UTC. */
                    ? __('%1$s stopped an import at %2$s.', 'flux-importer')
                    /* translators: 1: the schedule's name, 2: a date and time in UTC. */
                    : __('%1$s could not start an import at %2$s.', 'flux-importer'),
                self::oneLine((string) ($schedule['name'] ?? '')),
                self::time($details['at']),
            ),
            sprintf(
                /* translators: 1: what went wrong, 2: its error code. */
                __('Problem: %1$s (%2$s).', 'flux-importer'),
                $stopped
                    ? __('the import stopped with an unexpected error', 'flux-importer')
                    : $problems[$kind] ?? $problems[AlertPolicy::FETCH_FAILED],
                $code,
            ),
        ];
        $pause = $details['pause'] ?? null;
        if (is_string($pause)) {
            $lines[] = self::pausedLine($pause);
        } else {
            $lines[] = sprintf(
                /* translators: 1: the failures in a row that pause a schedule, 2: the failures so far. */
                _n(
                    'It tries again at its next run. After %1$d failure in a row it pauses (%2$d so far).',
                    'It tries again at its next run. After %1$d failures in a row it pauses (%2$d so far).',
                    $details['failuresToPause'],
                    'flux-importer',
                ),
                $details['failuresToPause'],
                $details['failures'],
            );
        }
        $lines[] = '';
        array_push($lines, ...self::footer($details));
        $lines[] = sprintf(
            /* translators: %s: a link to the Schedules tab. */
            __('Open the schedules: %s', 'flux-importer'),
            $site['admin'] . '?page=flux-importer&tab=schedules',
        );

        return [
            'subject' => self::subject($kind, $schedule, $site, $details['at']),
            'text' => implode("\n", $lines) . "\n",
        ];
    }

    /**
     * A day in UTC as the digest writes it: "01 May 2026".
     */
    public static function date(string $iso): string
    {
        $at = (int) strtotime($iso);

        return gmdate('d', $at) . ' ' . self::MONTHS[(int) gmdate('n', $at) - 1] . ' ' . gmdate('Y', $at);
    }

    /**
     * One line: a name or a message never breaks the subject or the layout.
     */
    public static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * `$text` cut to `$max` characters, with "…" when it was longer (EmDash `cut`).
     */
    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text, 'UTF-8') <= $max ? $text : mb_substr($text, 0, $max, 'UTF-8') . '…';
    }

    private static function time(string $iso): string
    {
        return self::date($iso) . ' ' . gmdate('H:i', (int) strtotime($iso)) . ' UTC';
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function finishedAt(array $job): string
    {
        $at = $job['finishedAt'] ?? $job['updatedAt'] ?? null;

        return is_string($at) ? $at : gmdate('Y-m-d\TH:i:s.000\Z');
    }

    /**
     * @param string               $kind     An `AlertPolicy` kind.
     * @param array<string, mixed> $schedule
     * @param Site                 $site
     * @param string               $at       When the run finished or the launch failed.
     */
    private static function subject(string $kind, array $schedule, array $site, string $at): string
    {
        $schedule = self::oneLine((string) ($schedule['name'] ?? ''));
        $name = self::oneLine($site['name']);
        if (AlertPolicy::SUMMARY === $kind) {
            return sprintf(
                /* translators: 1: the schedule's name, 2: the site's name, 3: the day of the run. */
                __('Import report: %1$s · %2$s · %3$s', 'flux-importer'),
                $schedule,
                $name,
                self::date($at),
            );
        }
        $problems = [
            AlertPolicy::FETCH_FAILED => __('the feed could not be fetched', 'flux-importer'),
            AlertPolicy::SOURCE_SYNTAX => __('the source could not be read', 'flux-importer'),
            AlertPolicy::TOO_FEW_RECORDS => __('the source had too few records', 'flux-importer'),
            AlertPolicy::SCHEDULE_PAUSED => __('the schedule paused', 'flux-importer'),
        ];

        return sprintf(
            /* translators: 1: the schedule's name, 2: the site's name, 3: what went wrong. */
            __('Import problem: %1$s · %2$s · %3$s', 'flux-importer'),
            $schedule,
            $name,
            $problems[$kind] ?? $problems[AlertPolicy::FETCH_FAILED],
        );
    }

    private static function pausedLine(string $pause): string
    {
        return sprintf(
            /* translators: %s: why the schedule paused, such as "its source was deleted". */
            __('The schedule paused itself: %s.', 'flux-importer'),
            PauseWords::of($pause),
        ) . ' ' . __(
            'It runs again once an administrator switches it on under Flux Importer → Imports → Schedules.',
            'flux-importer',
        );
    }

    /**
     * The lines every summary has: what the run did, its failed rows, the source, the next run and the link.
     *
     * @param  array<string, mixed> $job
     * @param  array<string, mixed> $schedule
     * @param  Site                 $site
     * @param  Details              $details
     * @return list<string>
     */
    private static function summaryLines(array $job, array $schedule, array $site, array $details): array
    {
        $outcomes = [
            'completed' => __('completed', 'flux-importer'),
            'failed' => __('failed', 'flux-importer'),
            'cancelled' => __('cancelled', 'flux-importer'),
            'missing_refused' => __('stopped, too many entries were missing from the feed', 'flux-importer'),
            'empty_feed' => __('stopped, the feed was empty', 'flux-importer'),
            'too_few_records' => __('stopped, the source had too few records', 'flux-importer'),
        ];
        $outcome = RunVerdict::of($job)['outcome'] ?? 'completed';
        $lines = [sprintf(
            /* translators: 1: the schedule's name, 2: a date and time in UTC, 3: how the run ended. */
            __('%1$s finished an import at %2$s: %3$s.', 'flux-importer'),
            self::oneLine((string) ($schedule['name'] ?? '')),
            self::time(self::finishedAt($job)),
            $outcomes[$outcome] ?? $outcome,
        )];
        $error = $job['error'] ?? null;
        if ('failed' === ($job['status'] ?? null) && is_array($error)) {
            $lines[] = self::errorLine((string) ($error['code'] ?? ''), (string) ($error['message'] ?? ''));
        }
        $lines[] = '';
        $lines[] = __('Summary:', 'flux-importer');
        $counters = (array) ($job['counters'] ?? []);
        $labels = [
            'created' => __('Created', 'flux-importer'),
            'updated' => __('Updated', 'flux-importer'),
            'unchanged' => __('Unchanged', 'flux-importer'),
            'removed' => __('Removed', 'flux-importer'),
            'failed' => __('Failed', 'flux-importer'),
            'conflict' => __('Changed on the site, left alone', 'flux-importer'),
            'locked' => __('Locked', 'flux-importer'),
            'filtered' => __('Filtered out', 'flux-importer'),
            // Parity slice 15: a template with children counts them apart.
            'childrenCreated' => __('Children created', 'flux-importer'),
            'childrenUpdated' => __('Children updated', 'flux-importer'),
            'childrenRemoved' => __('Children removed', 'flux-importer'),
        ];
        $counts = [];
        foreach ($labels as $key => $label) {
            $n = (int) ($counters[$key] ?? 0);
            if ($n > 0) {
                $counts[] = sprintf('  %s: %d', $label, $n);
            }
        }
        array_push($lines, ...([] === $counts ? ['  ' . __('No changes', 'flux-importer')] : $counts));
        $rows = array_slice($details['failedRows'] ?? [], 0, self::FAILED_ROWS_LISTED);
        if ([] !== $rows) {
            $lines[] = '';
            $lines[] = __('Failed rows:', 'flux-importer');
            foreach ($rows as $row) {
                $key = null === $row['key']
                    /* translators: %d: the record's position in the source, from 1. */
                    ? sprintf(__('record %d', 'flux-importer'), $row['seq'] + 1)
                    : self::cut(self::oneLine($row['key']), 100);
                $lines[] = sprintf('  - %s: %s', $key, self::cut(self::oneLine($row['message']), 200));
            }
            $more = (int) ($counters['failed'] ?? 0) - count($rows);
            if ($more > 0) {
                /* translators: %d: how many more records failed. */
                $lines[] = '  ' . sprintf(_n('and %d more', 'and %d more', $more, 'flux-importer'), $more);
            }
        }
        $lines[] = '';
        array_push($lines, ...self::footer($details));
        $lines[] = sprintf(
            /* translators: %s: a link to the import on the Jobs tab. */
            __('Open the import: %s', 'flux-importer'),
            $site['admin'] . '?page=flux-importer&tab=jobs&job=' . (int) ($job['id'] ?? 0),
        );

        return $lines;
    }

    /**
     * The source and the next run.
     *
     * @param  array{source?: string|null, nextRunAt?: string|null, pause?: string|null, paused?: bool} $details
     * @return list<string>
     */
    private static function footer(array $details): array
    {
        $lines = [];
        $source = $details['source'] ?? null;
        if (is_string($source) && '' !== $source) {
            /* translators: %s: the source's name and host. */
            $lines[] = sprintf(__('Source: %s', 'flux-importer'), self::oneLine($source));
        }
        $next = $details['nextRunAt'] ?? null;
        if (is_string($next) && '' !== $next) {
            $when = self::time($next);
        } elseif (is_string($details['pause'] ?? null) || true === ($details['paused'] ?? false)) {
            $when = __('none while the schedule is paused', 'flux-importer');
        } else {
            $when = __('not scheduled', 'flux-importer');
        }
        /* translators: %s: when the schedule runs next, in UTC. */
        $lines[] = sprintf(__('Next run: %s', 'flux-importer'), $when);

        return $lines;
    }

    /**
     * A job error's line, chosen by its code (EmDash `errorLine`).
     */
    private static function errorLine(string $code, string $message): string
    {
        $words = [
            MinRecords::CODE => __('the source had fewer records than this import needs', 'flux-importer'),
            'csv_syntax' => __('the source could not be read', 'flux-importer'),
            'source_syntax' => __('the source could not be read', 'flux-importer'),
            'source_missing' => __('the file for this import is no longer available', 'flux-importer'),
            'invalid_template' => __('the import settings no longer fit the site', 'flux-importer'),
            'internal' => __('the import stopped after repeated unexpected errors', 'flux-importer'),
        ];
        $safe = 1 === preg_match(self::SAFE_CODE, $code);
        if (! $safe) {
            return __('Error: the import stopped with an error.', 'flux-importer');
        }
        if (! isset($words[$code])) {
            /* translators: %s: the error's code. */
            return sprintf(__('Error: the import stopped with an error (%s).', 'flux-importer'), $code);
        }
        $counts = MinRecords::CODE === $code && 1 === preg_match(self::TOO_FEW_MESSAGE, $message)
            ? ' ' . $message . '.'
            : '';

        /* translators: 1: what went wrong, 2: the error's code. */
        return sprintf(__('Error: %1$s (%2$s).', 'flux-importer'), $words[$code], $code) . $counts;
    }
}
