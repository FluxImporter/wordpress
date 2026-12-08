<?php

declare(strict_types=1);

namespace FluxImporter\Agent;

use FluxImporter\Jobs\JobCounters;
use FluxImporter\Jobs\RecordRow;

/**
 * What the agent tools answer instead of job and record rows (parity slice 14, spec D12-D15), EmDash's
 * `plugin/summaries.ts`: every field copied by name, every string from the data or the site redacted and cut. Pure:
 * the clock is an argument.
 */
final class AgentViews
{
    /** EmDash's `RECORD_PAGE`, `WARNINGS_SHOWN`, `CHANGES_SHOWN`, `ERRORS_SHOWN`, `VALUE_PREVIEW`, `TEXT_PREVIEW`. */
    public const RECORD_PAGE = 10;
    public const WARNINGS_SHOWN = 10;
    public const CHANGES_SHOWN = 20;
    public const ERRORS_SHOWN = 5;
    public const VALUE_PREVIEW = 200;
    public const TEXT_PREVIEW = 300;

    /** A wait for another request's lease, in milliseconds (EmDash's `LEASE_WAIT_MIN_MS`, `LEASE_WAIT_MAX_MS`). */
    public const LEASE_WAIT_MIN_MS = 1000;
    public const LEASE_WAIT_MAX_MS = 30000;

    public const STAGED_FILE = '[staged file]';
    public const SITE_PATH = '[site]';
    public const INTERNAL_JOB_MESSAGE = 'An unexpected error stopped the batch; the next call retries it';
    public const INTERNAL_RECORD_MESSAGE = 'An unexpected error';
    /** A call that failed in an unexpected way (EmDash's `INTERNAL_ERROR`): nothing about why reaches the agent. */
    public const INTERNAL_CALL_MESSAGE = 'An unexpected error stopped the call; calling again is safe';

    /** A staged or part file's name (`StagedFiles`): 128 random bits in hex. */
    private const STAGED_NAME = '/[0-9a-f]{32}(?:\.part)?/i';

    /**
     * A job as the tools show it (spec D13; EmDash's `summarize`).
     *
     * @param  array<string, mixed>      $view   `JobRunner::get()`.
     * @param  array<string, mixed>      $row    `JobRepository::find()`: the lease and the stats.
     * @param  array<string, mixed>|null $target The template's `target`.
     * @param  float                     $now    Unix seconds.
     * @return array<string, mixed>
     */
    public static function job(array $view, array $row, ?array $target, float $now): array
    {
        $out = [
            'id' => (int) $view['id'],
            'kind' => (string) $view['kind'],
            'status' => (string) $view['status'],
            'dryRun' => (bool) $view['dryRun'],
            'origin' => (string) $view['origin'],
            'target' => $target,
            'collection' => self::collection($target),
        ];
        if ('' !== (string) $view['templateId']) {
            $out['templateId'] = (string) $view['templateId'];
            $out['templateRevision'] = (int) $view['templateRevision'];
        }
        foreach (['dryRunOf', 'startedAs', 'rollbackOf', 'rolledBackBy'] as $link) {
            if (null !== ($view[$link] ?? null)) {
                $out[$link] = (int) $view[$link];
            }
        }
        $limit = $row['stats']['missingLimit'] ?? null;
        $out['publish'] = (bool) $view['publish'];
        $out['missing'] = is_array($limit) ? ['maxPercent' => (int) ($limit['maxPercent'] ?? 0)] : (false === $limit
            ? false
            : null);
        $out['processed'] = self::processed($view);
        $out['counters'] = JobCounters::of((array) $view['counters']);
        $phase = $view['missing'] ?? null;
        if (is_array($phase) && 'rollback' !== $view['kind']) {
            $out['missingPhase'] = array_filter([
                'stage' => (string) $phase['stage'],
                'verdict' => is_string($phase['verdict'] ?? null) ? $phase['verdict'] : null,
                'owned' => (int) $phase['owned'],
                'found' => (int) $phase['found'],
                'removed' => (int) $phase['removed'],
            ], static fn (mixed $v): bool => null !== $v);
        }
        $out['error'] = self::jobError($view['error'] ?? null);
        $warnings = array_values(array_map('strval', (array) ($view['warnings'] ?? [])));
        $out['warnings'] = array_map(
            [self::class, 'shown'],
            array_slice($warnings, 0, self::WARNINGS_SHOWN),
        );
        $out['warningCount'] = count($warnings);
        $out += self::advice($view, $row, $now);
        $out['createdAt'] = $view['createdAt'];
        $out['updatedAt'] = $view['updatedAt'];

        return $out;
    }

    /**
     * `next_batch`'s reply (spec D11; EmDash's `step`): `{id, status, next, processed, total?, busyUntil?,
     * retryAfterMs?, error?}`.
     *
     * @param  array<string, mixed> $view `JobRunner::get()`.
     * @param  array<string, mixed> $row  `JobRepository::find()`.
     * @return array<string, mixed>
     */
    public static function step(array $view, array $row, float $now): array
    {
        $processed = self::processed($view);
        $out = ['id' => (int) $view['id'], 'status' => (string) $view['status']];
        $advice = self::advice($view, $row, $now);
        $out['next'] = $advice['next'];
        $out['processed'] = $processed;
        $total = $view['recordTotal'] ?? null;
        if ('rollback' !== $view['kind'] && is_int($total)) {
            $out['total'] = $total;
        } elseif ('completed' === $view['status']) {
            $out['total'] = $processed;
        }
        unset($advice['next']);
        $out += $advice;
        $error = self::jobError($view['error'] ?? null);
        if (null !== $error) {
            $out['error'] = $error;
        }

        return $out;
    }

    /**
     * A record row as an agent sees it (spec D14; EmDash's `summarizeRecord`). A rollback's `after` is the entity's
     * former value, so its changes name the fields only.
     *
     * @return array<string, mixed>
     */
    public static function record(RecordRow $row, string $kind): array
    {
        $changes = array_map(
            static function (array $change) use ($kind): array {
                $field = ['field' => self::shown($change['field'])];
                return 'rollback' === $kind
                    ? $field
                    : $field + ['value' => self::preview($change, 'after')];
            },
            array_slice($row->changes, 0, self::CHANGES_SHOWN),
        );
        $out = ['seq' => $row->seq, 'status' => $row->status];
        if (null !== $row->action) {
            $out['action'] = $row->action;
        }

        return $out + [
            'sourceKey' => null === $row->sourceKey ? null : self::shown($row->sourceKey),
            'entryId' => $row->entityId,
            'changes' => $changes,
            'changeCount' => count($row->changes),
            'errors' => array_map(
                [self::class, 'recordError'],
                array_slice($row->errors, 0, self::ERRORS_SHOWN),
            ),
            'errorCount' => count($row->errors),
            'warningCount' => count($row->warnings),
        ];
    }

    /**
     * Redacted and cut to `TEXT_PREVIEW` characters (spec D15).
     */
    public static function shown(string $text): string
    {
        return self::cut(self::redact($text), self::TEXT_PREVIEW);
    }

    /**
     * Staged file names become `[staged file]`, and the site's own paths (ABSPATH, the content and uploads folders)
     * `[site]`, as EmDash replaces upload IDs.
     */
    public static function redact(string $text): string
    {
        $text = (string) preg_replace(self::STAGED_NAME, self::STAGED_FILE, $text);
        $paths = [];
        $values = [];
        foreach (['WP_CONTENT_DIR', 'ABSPATH'] as $constant) {
            $values[] = defined($constant) ? constant($constant) : null;
        }
        // An uploads folder moved outside them (`UPLOADS`, the `upload_dir` filter) holds the staged files too.
        $values[] = function_exists('wp_upload_dir') ? (wp_upload_dir(null, false)['basedir'] ?? null) : null;
        foreach ($values as $value) {
            $path = is_string($value) ? rtrim($value, '/\\') : '';
            if (strlen($path) > 1) {
                $paths[] = $path;
            }
        }
        // The longest first: the content folder is usually inside ABSPATH.
        usort($paths, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($paths as $path) {
            $text = str_replace($path, self::SITE_PATH, $text);
        }

        return $text;
    }

    /**
     * At most `$max` characters, and `…` when cut (EmDash's `cut`, by code point).
     */
    public static function cut(string $text, int $max): string
    {
        if (1 !== preg_match('//u', $text)) {
            $text = (string) wp_check_invalid_utf8($text, true);
        }

        return mb_strlen($text, 'UTF-8') <= $max ? $text : mb_substr($text, 0, $max, 'UTF-8') . '…';
    }

    /**
     * What a template's target imports into, by name: the post type, the taxonomy, or `user` (spec D16).
     *
     * @param array<string, mixed>|null $target
     */
    public static function collection(?array $target): ?string
    {
        $name = match ($target['entity'] ?? null) {
            'post' => $target['postType'] ?? null,
            'term' => $target['taxonomy'] ?? null,
            'user' => 'user',
            default => null,
        };

        return is_string($name) ? $name : null;
    }

    /**
     * `next`, and `busyUntil` with `retryAfterMs` while another request holds the job (spec D12; EmDash's `advice`).
     *
     * @param  array<string, mixed> $view
     * @param  array<string, mixed> $row
     * @return array{next: string, busyUntil?: string, retryAfterMs?: int}
     */
    private static function advice(array $view, array $row, float $now): array
    {
        $status = (string) $view['status'];
        if ('completed' === $status) {
            return ['next' => 'done'];
        }
        if ('created' !== $status && 'running' !== $status) {
            return ['next' => 'stopped'];
        }
        if ('agent' !== $view['origin']) {
            return ['next' => 'not_agent'];
        }
        $expires = $row['leaseExpires'] ?? null;
        if (null !== ($row['leaseHolder'] ?? null) && is_int($expires) && $expires > $now) {
            $left = (int) ceil(($expires - $now) * 1000);
            return [
                'next' => 'wait',
                'busyUntil' => gmdate('Y-m-d\TH:i:s.000\Z', $expires),
                'retryAfterMs' => min(self::LEASE_WAIT_MAX_MS, max(self::LEASE_WAIT_MIN_MS, $left)),
            ];
        }

        return ['next' => 'next_batch'];
    }

    /**
     * Records read: the import's cursor, or a rollback's rows (EmDash's `processedOf`).
     *
     * @param array<string, mixed> $view
     */
    private static function processed(array $view): int
    {
        if ('rollback' === $view['kind']) {
            return array_sum(JobCounters::of((array) $view['counters']));
        }

        return (int) ($view['read'] ?? 0);
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private static function jobError(mixed $error): ?array
    {
        if (! is_array($error)) {
            return null;
        }
        $code = (string) ($error['code'] ?? '');

        $message = 'internal' === $code ? self::INTERNAL_JOB_MESSAGE : (string) ($error['message'] ?? '');

        return ['code' => self::shown($code), 'message' => self::shown($message)];
    }

    /**
     * @param  array<string, mixed> $error
     * @return array{field?: string, code: string, message: string}
     */
    private static function recordError(array $error): array
    {
        $code = (string) ($error['code'] ?? '');
        $out = isset($error['field']) ? ['field' => self::shown((string) $error['field'])] : [];

        $message = 'internal' === $code ? self::INTERNAL_RECORD_MESSAGE : (string) ($error['message'] ?? '');

        return $out + ['code' => self::shown($code), 'message' => self::shown($message)];
    }

    /**
     * The mapped value as JSON, redacted and cut to `VALUE_PREVIEW` (EmDash's `preview`); `(none)` without one.
     *
     * @param array<string, mixed> $change
     */
    private static function preview(array $change, string $key): string
    {
        if (! array_key_exists($key, $change)) {
            return '(none)';
        }
        $json = wp_json_encode($change[$key], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::cut(self::redact(false === $json ? '' : $json), self::VALUE_PREVIEW);
    }
}
