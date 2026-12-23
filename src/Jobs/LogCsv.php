<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Vendor\Jsonata\JsNumber;

// The log is written to the stream it is given (the response body), which WP_Filesystem doesn't cover.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_read_fwrite

/**
 * A job's log as CSV (parity slice 12; EmDash `engine/log.ts`): a header of `COLUMNS`, then one line per record row in
 * order, each cell written by `cell()`, every line ended by CRLF. The rows are read a page at a time and each page is
 * written before the next is read, so a log of any size is sent without holding its rows.
 */
final class LogCsv
{
    /**
     * EmDash's `LOG_COLUMNS`. `record` is the source record's number (seq + 1), empty on a row of the missing phase,
     * and on a rollback's row the number of the import record it reverts; a child's row gives its parent record's.
     * `entry_id` is the post, user or term ID. `map` and `parent_key` name a child's map and its parent's key
     * (template-format.md §13.3), empty on a record's row; they come last, so a reader of the earlier columns by
     * position reads them as before.
     */
    public const COLUMNS = [
        'record',
        'status',
        'source_key',
        'entry_id',
        'action',
        'error_code',
        'error_field',
        'message',
        'warnings',
        'map',
        'parent_key',
    ];

    /** The rows read at a time (EmDash's `PAGE`). */
    public const PAGE = 100;

    /**
     * What JavaScript's `String.prototype.trim()` removes: its white space (tab, VT, FF, space, no-break space, the
     * byte order mark, Unicode space separators) and line terminators (LF, CR, U+2028, U+2029). Written as code
     * points: PCRE's `\v` is every vertical space, NEL (U+0085) among them, which JavaScript keeps.
     */
    private const JS_SPACE = '\x{09}-\x{0D} \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
        . '\x{3000}\x{FEFF}';

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly Journal $journal,
        private readonly int $page = self::PAGE
    ) {
    }

    /**
     * The job's row as the repository stores it, or null when there is no such job.
     *
     * @return array<string, mixed>|null
     */
    public function job(int $id): ?array
    {
        return $this->jobs->find($id);
    }

    /**
     * How many rows `write()` writes for the job and status, as counted now: the `X-Flux-Log-Rows` header, which lets
     * the admin tell a log cut off part-way from a whole one.
     */
    public function rows(int $jobId, ?string $status): int
    {
        return $this->records->count($jobId, $status);
    }

    /**
     * Writes the job's log to `$out`: all its rows, or those of one status (EmDash `buildLogCsv`). `$paged` runs after
     * each page is written, to push it on to the client.
     *
     * @param array<string, mixed>  $job    As `job()` reads it.
     * @param string|null           $status Only the rows of this status; null for all.
     * @param resource              $out    Where the CSV goes.
     * @param (Closure():void)|null $paged  Called after each page.
     */
    public function write(array $job, ?string $status, $out, ?Closure $paged = null): void
    {
        $id = (int) $job['id'];
        $rollback = 'rollback' === ($job['kind'] ?? null);
        $stats = is_array($job['stats'] ?? null) ? $job['stats'] : [];
        // The missing phase's rows read no record, so their record cell is left empty (EmDash `jobLogCsv`), and so are
        // the child step's (parity slice 15), which follow them.
        $missingFrom = $stats['missing']['fromSeq'] ?? $stats['childMissing']['readEnd'] ?? null;
        $missingFrom = ! $rollback && null !== $missingFrom ? (int) $missingFrom : null;
        // A job of a template with children keeps `childSlots` row seqs a record: a child's row is its parent's record.
        $slots = max(1, (int) ($stats['childSlots'] ?? 1));
        $importMissingFrom = null;
        if ($rollback) {
            $import = $this->jobs->find((int) ($job['sourceRef'] ?? 0));
            $slots = max(1, (int) ($import['stats']['childSlots'] ?? 1));
            // A rollback's row of a missing-phase or child-step removal read no record either (review Minor 8).
            $from = $import['stats']['missing']['fromSeq'] ?? $import['stats']['childMissing']['readEnd'] ?? null;
            $importMissingFrom = null === $from ? null : (int) $from;
        }
        fwrite($out, self::line(self::COLUMNS));
        $after = -1;
        do {
            $rows = $this->records->logPage($id, $after, $this->page, $status);
            $seqs = $rollback ? $this->journal->seqs(array_map(static fn (RecordRow $r): int => $r->seq, $rows)) : [];
            $lines = '';
            foreach ($rows as $row) {
                if ($rollback) {
                    $seq = $seqs[$row->seq] ?? null;
                    $missing = null !== $seq && null !== $importMissingFrom && $seq >= $importMissingFrom;
                    $record = null === $seq || $missing ? null : intdiv($seq, $slots) + 1;
                } else {
                    $record = null !== $missingFrom && $row->seq >= $missingFrom ? null : intdiv($row->seq, $slots) + 1;
                }
                $lines .= self::line(self::cells($row, $record));
                $after = $row->seq;
            }
            fwrite($out, $lines);
            fflush($out);
            if (null !== $paged) {
                $paged();
            }
            $full = count($rows) === $this->page;
        } while ($full);
    }

    /**
     * One row's cells, in `COLUMNS` order (EmDash `recordsToCsvLines`): the first error's code and field, every
     * error's message joined by "; ", and each warning as `field: code: message` (its parts that are set), joined by
     * "; ".
     *
     * @return list<mixed>
     */
    public static function cells(RecordRow $row, ?int $record): array
    {
        $first = $row->errors[0] ?? null;
        $warnings = array_map(
            static fn (array $w): string => implode(': ', array_filter(
                [$w['field'] ?? null, $w['code'], $w['message']],
                static fn (mixed $part): bool => null !== $part,
            )),
            $row->warnings,
        );

        return [
            $record,
            $row->status,
            $row->sourceKey,
            $row->entityId,
            $row->action,
            $first['code'] ?? null,
            $first['field'] ?? null,
            [] === $row->errors ? null : implode('; ', array_map(
                static fn (array $e): string => $e['message'],
                $row->errors,
            )),
            [] === $warnings ? null : implode('; ', $warnings),
            $row->childMap,
            $row->parentKey,
        ];
    }

    /**
     * The cells as one CSV line, CRLF included.
     *
     * @param list<mixed> $cells
     */
    public static function line(array $cells): string
    {
        return implode(',', array_map([self::class, 'cell'], $cells)) . "\r\n";
    }

    /**
     * One cell (EmDash `csvCell`; the shared `csv-cell-cases.json`): the value as JavaScript's `String()` writes it;
     * a `'` first when it starts with `=`, `+`, `-`, `@`, a tab or a CR, so a spreadsheet shows it rather than running
     * it as a formula; then quoted, its quotes doubled, when it holds a quote, comma, CR or LF, or starts or ends with
     * what JavaScript's `trim()` removes.
     */
    public static function cell(mixed $value): string
    {
        $s = self::text($value);
        if (1 === preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'" . $s;
        }
        // Text that isn't UTF-8 can't be matched against Unicode spaces: it is quoted, which is always safe.
        $padded = preg_match('/^[' . self::JS_SPACE . ']|[' . self::JS_SPACE . ']\z/u', $s);
        if (0 !== $padded || 1 === preg_match('/[",\r\n]/', $s)) {
            $s = '"' . str_replace('"', '""', $s) . '"';
        }

        return $s;
    }

    /**
     * JavaScript's `String(value)`: null as empty, numbers as JavaScript writes them, booleans as `true` and `false`,
     * a list as its items joined by commas (a null item empty), any other array or object as `[object Object]`.
     */
    private static function text(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => JsNumber::toString($value),
            is_array($value) && array_is_list($value) => implode(',', array_map(
                static fn (mixed $item): string => null === $item ? '' : self::text($item),
                $value,
            )),
            default => '[object Object]',
        };
    }
}
