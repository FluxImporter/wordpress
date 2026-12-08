# Parity slice 12 — run log with CSV export: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 17, its Global Constraints and Decision P10; the shared fixture `docs/shared/fixtures/csv-cell-cases.json`
(emdash `3ee7274`, PR #129); EmDash `engine/log.ts`, `plugin/service.ts` (`jobLogCsv`), `plugin/routes.ts`
(`jobs/log.csv`), `admin/api.ts` (`downloadLog`), `admin/home/jobs/JobRow.tsx`, `admin/wizard/run/RunStep.tsx`,
`admin/home/schedules/RunLog.tsx` (emdash `3ee7274`); the design handoff `admin/RunLog.dc.html`.
Predecessor: parity slice 11 (WordPress `fc77ea4`); run notifications (Task 27), which built the Run log dialog and
`GET schedules/<id>/runs`

---

## 1. What this slice delivers

- **`GET flux-importer/v1/jobs/<id>/log.csv`** answers a job's record rows as CSV, in EmDash's `LOG_COLUMNS` order,
  each cell escaped as EmDash's `csvCell`, saved as `fluximporter-<id>.csv`. `?status=<status>` keeps one status.
- **Downloads in the admin**, where EmDash has them: on each Jobs row (Download log, and Download failed records when
  records failed) and on the wizard's Run step.
- **The Run log dialog** (Task 27) already shows a schedule's last 10 runs, newest first (`RUNS_SHOWN`). Its sentence
  now also says how many it shows, as EmDash's does.
- **A shared fixture** pins `csvCell` on both platforms: `csv-cell-cases.json`, 88 cases generated from EmDash's own
  function (emdash PR #129), copied in with `bin/sync-shared-fixtures.sh`.

No database change (version 19 stays). No admin style change: the new controls are `Button`s the theme already styles.

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| D1 | **Columns.** `record,status,source_key,entry_id,action,error_code,error_field,message,warnings`, CRLF after every line, the header included; no byte order mark. `entry_id` is the post, user or term ID. | `log.ts:8-18` (`LOG_COLUMNS`); `log.ts:72` (`${LOG_COLUMNS.join(",")}\r\n`), `:50` (`` `${line}\r\n` ``). |
| D2 | **A row's cells.** `record` is `seq + 1`; the first error's `code` and `field`; `message` is every error's message joined by `"; "`; `warnings` is each warning's `field`, `code` and `message` (those set) joined by `": "`, the warnings joined by `"; "`. An empty list is an empty cell. | `log.ts:30-52` (`recordsToCsvLines`). |
| D3 | **The missing phase's rows** (`seq >= stats.missing.fromSeq`) read no record, so their `record` cell is empty. Not on a rollback job. | `service.ts:652-653` ("the missing phase's rows read no record, so their record cell is left empty"); `log.ts:3-6`. |
| D4 | **A rollback's rows.** EmDash keys a rollback's rows by the import record's `seq`; WordPress keys them by journal row id (slice 7). The log looks each page's journal rows up (`Journal::seqs`) and writes the import record's number, as EmDash's does; a journal row since deleted (retention) leaves the cell empty. The rows are listed by journal row id, which is the order the import first touched its entities, where EmDash lists them by import `seq`. | `log.ts:4` ("on a rollback job's rows the number of the import record it reverts"). |
| D5 | **`csvCell`.** The value as JavaScript's `String()` writes it (null empty; numbers as `JsNumber::toString`; `true`/`false`; a list joined by commas, a null item empty; any other array or object `[object Object]`). A `'` goes first when it starts with `=`, `+`, `-`, `@`, a tab or a CR. Then it is quoted, quotes doubled, when it holds `"`, `,`, CR or LF, or JavaScript's `trim()` would change it. That whitespace set is spelled out in code points (tab to CR, space, U+00A0, U+1680, U+2000-U+200A, U+2028, U+2029, U+202F, U+205F, U+3000, U+FEFF): PCRE's `\s`/`\v` would also take NEL (U+0085), which JavaScript keeps. Text that isn't UTF-8 is quoted. | `log.ts:22-27`; the fixture's README section. |
| D6 | **Streamed, with no size cap; a cut-off is caught, not prevented.** The rows are read 100 at a time (`RecordRepository::logPage`, seq-keyed, without the `changes` column) and each page is written, then flushed to the client, before the next is read. EmDash builds the text in memory and refuses a log over 8 MiB with `LOG_TOO_LARGE` (413); that is its platform's body cap, not a product rule, and WordPress has no such cap or error. What WordPress guarantees instead (fix round 1, Ruling 61): before the body, the time limit is lifted where the host allows it (`set_time_limit(0)`, as WooCommerce's `wc_set_time_limit`) and output buffers that are open and empty are ended, so pages don't pile up in memory; and the row count, taken with the same filter before streaming, goes in the `X-Flux-Log-Rows` header. The `200` and the headers are sent before the rows, so a host that still stops the request (a hard limit, a proxy timeout, memory) leaves a short file; the admin counts the rows it received and refuses a file with fewer than the header said ("The log was cut off. Try again, or download one status at a time."), saving nothing. More rows than counted is accepted: a running job adds rows. A client other than the admin must make the same check. | `log.ts:20` (`PAGE = 100`), `:65-93`; `service.ts:42`, `:660-668`. |
| D7 | **How it is served.** The route returns a `CsvResponse` (a `WP_REST_Response` with the CSV headers and an empty data list). WordPress has by then checked the cookie nonce (`X-WP-Nonce`) and the route's capability (`manage_options` through the plugin's filter), and sends the headers; a `rest_pre_serve_request` filter then streams the body to `php://output` and says the request is served. A `HEAD` request gets the headers only. `_fields` finds an empty list, so it can't break the answer. | The plugin's REST conventions (`BaseEndpoint`); WordPress's documented way to serve a non-JSON answer from a route. |
| D8 | **The answer.** `200`, `Content-Type: text/csv; charset=utf-8`, `Content-Disposition: attachment; filename="fluximporter-<id>.csv"`. An unknown job is `404 job_not_found`; a `status` that isn't a record status (`writing` or a final one) is WordPress's `400 rest_invalid_param`; without the capability or nonce, WordPress's `401`/`403`. | `routes.ts:955-970`; `routes.ts:140` (`RECORD_STATUSES`). WordPress adds `filtered`, `reverted` and `removed`, its own final statuses. |
| D9 | **The download in the browser** reads the route with `apiFetch` (`parse: false`, so the nonce goes in its header), checks the rows against `X-Flux-Log-Rows` (D6: the lines ended by CRLF outside quotes, less the header), and saves the text as a `Blob` under the name `Content-Disposition` gives, as EmDash's `downloadLog`. A refusal is shown in words (`refusal()`: an unknown job reads "… was deleted elsewhere."; a short file "The log was cut off. Try again, or download one status at a time."). `saveJson` (template export) shares `saveBlob`. One download at a time from a Jobs row or the Run step. | `admin/api.ts:359-390`. A plain link would need the nonce in the URL and would save an error answer, or a short file, as the file. |
| D10 | **Where it is offered.** Jobs rows: Download log on every row (imports and rollbacks), Download failed records when `counters.failed > 0` (EmDash's row menu; WordPress rows have buttons). The Run step: both, the second when records failed. The Run log dialog keeps EmDash's columns (Finished, Outcome, Records, Open); Open reaches the run's Jobs row, which offers its log. | `JobRow.tsx:97-100`; `RunStep.tsx:482-491`; `RunLog.dc.html` (no download in the dialog). |
| D11 | **The Run log sentence**: the timing, then, once runs are read, `· 1 run` or `· last <n> runs, newest first` (plural forms, the number localised). With no runs, the timing alone. The route's `RUNS_SHOWN` stays 10. | `RunLog.tsx:139-146`; `messages.ts:544-548` (`runLogSentence`); `RunLog.dc.html` ("last 10 runs, newest first"). |

## 3. Interfaces

```php
final class LogCsv {   // FluxImporter\Jobs
    public const COLUMNS = ['record', 'status', 'source_key', 'entry_id', 'action', 'error_code', 'error_field',
        'message', 'warnings'];
    public const PAGE = 100;
    public function __construct(JobRepository $jobs, RecordRepository $records, Journal $journal, int $page = self::PAGE);
    /** The job's stored row, or null. */
    public function job(int $id): ?array;
    /** Writes the header and every row (or those of `$status`) to `$out`, a page at a time (D1-D6). */
    public function write(array $job, ?string $status, $out, ?Closure $paged = null): void;
    /** The X-Flux-Log-Rows count (D6). */
    public function rows(int $jobId, ?string $status): int;
    /** @return list<mixed> One row's cells in COLUMNS order (D2). */
    public static function cells(RecordRow $row, ?int $record): array;
    public static function line(array $cells): string;
    /** EmDash's csvCell (D5). */
    public static function cell(mixed $value): string;
}

final class CsvResponse extends WP_REST_Response {   // FluxImporter\Api
    public function __construct(string $filename, Closure $write, array $headers = []);
    public function stream($out, ?Closure $sent = null): void;
    /** rest_pre_serve_request (D7): lifts the time limit, ends empty buffers, streams, flushes each page (D6). */
    public static function serve(mixed $served, mixed $result, mixed $request): mixed;
    public static function liftTimeLimit(): void;
}

RecordRepository::logPage(int $jobId, int $afterSeq, int $limit, ?string $status = null): list<RecordRow>;
Journal::seqs(list<int> $ids): array<int, int>;   // journal row id => import record seq
JobsEndpoint::logCsv(WP_REST_Request): WP_REST_Response|WP_Error;   // GET jobs/<id>/log.csv
```

```js
// assets/admin/js/imports/home/jobs/api.js
downloadLog( id, status? ): Promise<void>;   // refuses a short file with { code: 'log_cut_off' }
logRows( text ): number;
// assets/admin/js/imports/api.js
saveBlob( blob, filename ): void;
```

## 4. Tests

- `tests/Unit/Jobs/LogCsvTest`: `test_matches_emdash_csv_cells` (every case of `csv-cell-cases.json`),
  `test_formula_prefixes_quoted`, a row's cells in column order.
- `tests/WordPress/Jobs/LogCsvTest`: `test_streams_without_loading_all_rows` (250 rows: three reads of at most 100
  rows, without `changes`, each after the page before it was written; the missing phase's empty record cell), the
  route's file, filter, refusals and capability, `X-Flux-Log-Rows` for each filter, a rollback's record numbers, and
  `WP_REST_Server::serve_request` sending the CSV body and headers instead of JSON, with the time limit lifted and an
  empty buffer above ended.
- Jest: the Jobs row downloads and a refusal, a short file refused and not saved, `logRows`, the Run step's download,
  the Run log sentence.
- The browser walk: the Run log says "1 run"; its Open reaches the Jobs row, whose Download log saves
  `fluximporter-<id>.csv` with the header and the run's 2 created records.
