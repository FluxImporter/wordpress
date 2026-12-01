# Parity slice 6 — jobs, records and the dry run: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 9,
its 2026-12-01 hooks amendment (spec `2026-12-01-generic-gaps-design.md` item 5), Decisions P2 and P5, Review Focus 1
and 2, and the Global Constraints; controller Ruling 25 (2026-12-01); the site pages `emdash/reference/job-states.md`
and `emdash/guides/wizard.mdx` "Preview" (fluximporter-site `main`); EmDash `engine/jobs.ts`, `engine/batch.ts`,
`engine/diff.ts`, `engine/fingerprints.ts`, `engine/types.ts`, `plugin/dry-runs.ts`, `plugin/agent.ts`
(`startFromDryRun`) and `admin/home/jobs/*` (emdash `4b9dc0c`); the shared fixture `docs/shared/fixtures/diff-cases.json`
(emdash PR #104). Carried here: the job path's memory (Task 5 review, Minor 5), the Jobs count from the paged total
(Task 14 review), the scheduler's launch marker, `template_needs_remap` and one step budget per tick (Tasks 7 and 8),
`lastImport` for a job kept after a crash and Run and Cancel for an orphan job (Task 7 report).
Predecessor: parity slice 5 (WordPress `9564a27`)

---

## 1. What this slice delivers

EmDash's jobs: a **job** is one run of a template over one source file. It reads the records in order, one at a time,
in steps, and keeps a **record row** for each record it read, with what happened to it. A **dry run** decides every
record exactly as a real run would and writes nothing; its rows are the plan (`create`, `update`, `unchanged`, with each
field's value before and after). Over REST and in the admin, a real run starts only from a finished dry run.

- Tables `fluximporter_jobs` and `fluximporter_records` (database version 10), replacing `fluximporter_logs`.
- `src/Jobs/`: `JobRepository`, `RecordRepository`, `RecordRow`, `JobSource`, `JobProgress`, `JobCounters`, `JobRunner`,
  `RecordPlanner`, `Diff`, `Fingerprints`, `Hooks`. Slice 1's `JobRunner`, `ChunkedProcessor`, `ChunkResult`, chunk
  queue (`src/Queue/`), `LogRepository` and `SliceOneJobs` are removed. `ImportBudget` stays: the new runner's step
  checks it after each record. The Settings screen's Chunk size and Redis queue settings no longer do anything; removing
  them (the screen, the schema and the settings tests built on them) is left to a follow-up.
- The readers resume from a byte offset, as EmDash's do, so a job streams its records and never holds them.
- REST: `jobs` (list, create a dry run), `jobs/{id}` (get), `jobs/{id}/run` (one step), `jobs/{id}/start` (the real
  run of a dry run), `jobs/{id}/pause`, `/resume`, `/cancel`, `jobs/{id}/records` (the rows, paged).
- WP-CLI: `wp flux-importer import` runs a real job directly, or a dry run with `--dry-run`.
- The scheduler runs launches' jobs through the new runner.
- Hooks for other plugins: `flux_importer/record_written`, `flux_importer/record_removed` (fired from slice 8),
  `flux_importer/job_finished`, documented in `docs/hooks.md`.
- Admin: the Jobs tab's table (imports, with Run, Resume and Cancel for an unfinished one), its dry runs, and a dry
  run's plan with **Run import**.

Out of this slice: the journal and rollback (Task 10), record rules and the missing phase (Task 11, which fires
`record_removed`), media (Task 12), `minRecords` (Task 26), notifications (Task 27), Retry failed records, the run log
(Task 17), the New import wizard (Task 15).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| J1 | **The job row** (`fluximporter_jobs`): `id` (auto-increment), `kind` (`import`), `template_id`, `template_revision`, `template` (the template as the job runs it, a snapshot taken at creation), `origin` (`wizard`, `schedule`, `cli`, `api`), `schedule_id`, `dry_run`, `dry_run_of`, `started_as`, `publish`, `force_run` (`force` is a reserved word in MySQL; it reads as `force`), `source_kind` (`upload`, `source`, or `file` for WP-CLI's path), `source_ref` (the upload's or the source's id; empty for a path), `path` (an upload's file), `staged_id` (the staged file read, for a source or a converted workbook), `sha256` (of the fetched file, for `lastImport`), `converted`, `format`, `status`, `cursor_offset`, `cursor_seq`, `record_total`, `counters`, `warnings`, `error` (`{code, message}`), `stats` (what has no column: the launch marker, the CSV delimiter), `lease_holder`, `lease_expires`, `version`, `created_by`, `created_at`, `updated_at`, `started_at`, `finished_at`. | EmDash's `Job`, with what WordPress runs today. |
| J2 | **The record row** (`fluximporter_records`): primary key `(job_id, seq)`, `status`, `source_key`, `entity_id`, `action`, `changes`, `errors`, `warnings`, `updated_at`. `RecordRepository::put()` writes it with `INSERT … ON DUPLICATE KEY UPDATE`, so a step that writes a row twice leaves one. `page()` reads rows after a `seq`, optionally of one status. A row keeps at most 50 errors and 20 warnings, the last saying how many more there were (EmDash's `MAX_RECORD_*`). | EmDash's `RecordRow`; the brief's interface, plus `seq` (Ruling 25). |
| J3 | **Statuses** are EmDash's: a job is `created`, `running`, `paused`, `completed`, `cancelled` or `failed`; a record row `writing`, `created`, `updated`, `unchanged`, `failed`, `filtered` or `planned` (with `action` `create`, `update` or `unchanged`). `locked`, `conflict` and `removed` keep their counters, at 0 until later slices produce them. **Counters** are EmDash's `Counters` (`created`, `updated`, `unchanged`, `locked`, `conflict`, `failed`, `filtered`); a planned row counts toward its action's counter. **Transitions** are EmDash's `ALLOWED`: pause from `created`/`running`, resume from `paused`/`failed`, cancel from `created`/`running`/`paused`/`failed`; any other is `invalid_transition` (409, "Cannot resume a completed job"). | `engine/types.ts`, `engine/jobs.ts`, job-states.md. |
| J4 | **Creating a job** (`JobRunner::create(string $templateId, JobSource $source, array $options)`, options `dryRun`, `publish`, `force`, and WordPress's `delimiter`, `origin`, `scheduleId`, `launch`) checks, before any write: the template (`template_not_found` 404, `template_needs_remap` 409, `invalid_template` 422, `template_not_runnable` 422, `filter_rewrite_needed` 409), `publish: false` with `publishAt` (`invalid_options` 400), the delimiter (`invalid_options` 400), the source (`file_not_found` 404, `source_not_found` 404, `not_fetched` 409), the format (`unsupported_format` 422), and for a real run one unfinished real job per template (`job_in_progress` 409; dry runs don't count, so an abandoned Preview never blocks an import). That check is made again, and the job inserted, under a lock per template (`OptionLock`, waited on for up to a second), which `start()` takes too, so two creates or starts of one template at once leave one real job (fix round 1). The template is checked and snapshotted on the job; the job then reads only its snapshot. `force` is kept on the job and changes nothing else: WordPress's unchanged check is the schedule's (slice 4 C8), which passes `due.force` through (Ruling 25). | EmDash's `createJob`; slice 1's codes. |
| J5 | **Reading in steps.** A job's cursor is `{offset, seq}`: the byte just past the last record it read, and the next record's number. Each step opens the file and reads from the cursor: `ReaderInterface::records()` takes `startOffset` and `startSeq` options, and the readers say each record's end (`ReaderInterface::position()`), as EmDash's `read(stream, {startOffset, startSeq})` does. CSV resumes at a row with the header read again from the file's first row; JSON in the records array after a record, a comma after it allowed; XML with the records path's parents open; JSON Lines at a line. No step holds more than one record. | P5; Task 5 review Minor 5: the old job kept every record in memory (244 MB of 256M for a near-limit workbook). |
| J6 | **XLSX** is converted once, at creation, into a staged JSON Lines file written line by line (`XlsxReader::convert()`), which the job then reads by offset as JSON Lines; the conversion's warnings and row count go on the job (`record_total`). A real run started from a dry run reads the dry run's converted file. The conversion still runs whole in the creating request (EmDash converts at creation too); only its memory is bounded here. | Bounded memory; EmDash's `uploadId` is the converted JSON Lines. |
| J7 | **A step** (`JobRunner::step(int $jobId, ?float $seconds = null): JobProgress`) runs for at most `StepBudget::seconds()`, or the `$seconds` a scheduler tick has left (Ruling 25), checked after each record (and against 85% of `memory_limit`). A step holds the job's lease (`lease_holder`, `lease_expires`, taken by compare-and-set): a second step while it is held returns the job without doing anything, as EmDash's batch does. The lease is released when the step returns, and from a shutdown function when PHP stops the request (`max_execution_time`, `exit`); a lease that nothing released expires after the step's time plus 30 s. The job row is written after every record (cursor and counters), so a step killed at any point loses at most the record in flight. | P5; Review Focus 2: "the job never stays `running` with nothing advancing it". |
| J8 | **One record** (`RecordPlanner`): the template maps it (`filtered` or `failed` with its errors, as before); the entity is found by its key within the target; `rules.mode` refuses (`create` and it exists, `update` and it doesn't) as `unchanged` with a warning, as EmDash reads a skip; otherwise the plan is `create`, or `update` with changes, or `unchanged`. A dry run puts the row `planned` and writes nothing: no entity, meta, term (a term it would create shows as `new term <path>` in the changes) or fingerprint. A real run puts `unchanged` as is (refreshing the stored fingerprints without writing the entity when only they differ), and for `create`/`update` puts the row `writing` with its action and changes, writes the entity, its fields, meta, terms and fingerprints, fires `record_written`, then puts the row `created` or `updated`. | EmDash `batch.ts`; brief "Statuses and counters". |
| J9 | **Unchanged by fingerprint** (Review Focus 1). After a write the entity keeps, in meta `_flux_importer_fp`, one fingerprint per mapping name (each field's target, `slug`, `publishAt`, `taxonomies.<name>`) of the value the template **mapped**, not of what WordPress stored. A name whose mapped fingerprint equals the stored one is unchanged, whatever kses or `wp_unique_post_slug` did to the stored value, and whoever runs the job (an administrator, or user 0 under `DOING_CRON`). A name without a stored fingerprint, or with another, compares the entity's value with what the mapping would write (`Diff::same`), with the comparison chosen by the target: `post_date` and `publishAt` by instant (`post_date_gmt`); a core field plain, against the text the writer would store (`RecordWriter::text`, numbers for `post_author`, `post_parent`, `menu_order` and `parent`); meta plain, or deep when either side is an array, against the stored form (`RecordWriter::metaValue`); ACF deep; a taxonomy deep, as a set of term paths. Only a prefixed destination or an unparsable target falls back to the mapping's type (`Diff::comparisonOf`: `date` instant, `boolean` boolean, `multiSelect` and `json` deep, else plain), and there `before` is unknown. A change lists `{field, before, after}`. Without a stored fingerprint (the first run over entities another tool or an older version wrote), ACF numbers and booleans (`"12"` against `12`) and a local-time `post_date` read as changed once; the write that follows keeps the fingerprints, and they settle. `Fingerprints::of(array $mappedFields)` is EmDash's `fingerprint`: SHA-256 of the value's JSON with sorted keys, cut to 12 bytes, base64url, 16 characters. The plan said "16 hex characters"; Ruling 25 settled EmDash's form. Taxonomy paths are compared as a set. | Brief "Unchanged"; `engine/fingerprints.ts`. |
| J10 | **Resuming.** A step reads from the cursor. A record whose row is already final (the step was killed after the row and before the job row) is counted and passed over, with no hook. A row in `writing` is repaired: the record is mapped again and its entity found; if the entity's stored fingerprints equal the mapped ones, the write landed and the row is finished with its action; otherwise the write is done again, and the row keeps its first action (a create that landed without its fingerprints finishes `created`). The row's own entity is never skipped by `rules.mode: "create"` (EmDash's `modeSkip`). Every new entity gets its key and owner as it is inserted: a post and a user through `meta_input`, a term from the first `create_term` listener; a user or term inserted before even that (a kill inside `wp_insert_user`) is adopted on repair by its `user_login`, or its slug or name in the taxonomy, when it has no key (fix round 1). Either way `record_written` fires, so delivery is at least once, and only for that record. A dry run has no `writing` rows. | Brief "Resuming"; Review Focus 2. |
| J11 | **Dry runs first** (Ruling 25). `POST jobs` creates dry runs only: `dryRun: false` is `dry_run_required` (409, WordPress-only), checked after the request's own shape (`invalid_options` 400 first). `POST jobs/{id}/start` is EmDash's `startFromDryRun`: `job_not_found` 404, `not_a_dry_run` 400, `dry_run_incomplete` 409 with `jobStatus` (the error's `status` is WordPress's HTTP status), `dry_run_empty` 409 (WordPress-only: a finished dry run that read no record), `template_changed` 409 when the template's revision moved since, `job_in_progress` 409. It claims the dry run with `started_as`, so a repeated call returns the same job; the real job reads the dry run's file with its template snapshot, `publish` and delimiter, and knows its `record_total`. Schedules and WP-CLI create real jobs directly, as EmDash's launches do; `wp flux-importer import --dry-run` runs a dry run and prints its plan's counts. | Brief "Dry runs come first"; `plugin/agent.ts`. |
| J12 | **Clearing dry runs.** A dry run untouched for an hour (`DRY_RUN_IDLE_MS`, 3,600,000 ms, by `updated_at`) and holding no live lease is deleted with its rows by the scheduler's tick; the delete checks the row again as it is then (idle, no live lease, not started), and the rows and file go only when it deleted it. A converted file goes with it unless another job still reads it. A staged file a dry run, an unfinished job or a failed job (it may be resumed) reads is never deleted by a new fetch of its source (`SourceRepository::usesStaged` asks the jobs too), and a failed job keeps its converted file; a completed or cancelled one lets go of it. | `plugin/dry-runs.ts`. |
| J13 | **Hooks** (amendment): `Hooks::RECORD_WRITTEN` `flux_importer/record_written` (`int $objectId, array $context`), after each create (`action` `create`) or update (`update`), once the entity, its meta, terms and fingerprints are written and before the row turns final (Ruling 25; Task 10 adds the journal row before it); `Hooks::RECORD_REMOVED` `flux_importer/record_removed` (Task 11 fires it); `Hooks::JOB_FINISHED` `flux_importer/job_finished` (`int $jobId, array $summary`) once per real job, when it first reaches `completed`, `failed` or `cancelled` (`stats.announced` marks it, set by compare-and-set on `version`): a failed job then cancelled, or resumed to its end, fires nothing more (fix round 1, Ruling 26), `kind` `import`. Context: `entity`, `action`, `job_id`, `template_id`, `schedule_id`, `owner` (`rules.owner`, `''` without one), `key`, `changes`. Summary: `status`, `counters`, `template_id`, `schedule_id`, `origin`, `kind`. `schedule_id` is `?string`: schedule ids are UUIDs; the plan said `?int` (Ruling 25). Dry runs fire nothing. A listener that throws gives the record the warning `hook_failed` (`{code, message}`, EmDash's warning shape); the write stands and the job goes on. `recordWritten()` and `recordRemoved()` return that warning, or null (Ruling 25). Names and argument shapes are stable from 1.0.0: a context key may be added, none removed. | Amendment; `docs/hooks.md`. |
| J14 | **The old hooks go.** Slice R's `flux_importer/before_import`, `flux_importer/after_import` and `flux_importer/import/{started,record_created,record_updated,record_skipped,chunk_completed,completed,failed}` are removed with the engine that fired them; the filters (`find_existing_post`, `field_prefixes` and the rest) stay. | Amendment: "the rewrite's old engine hooks go away with this slice". |
| J15 | **The scheduler** creates its launch's job with `JobRunner::create()` (`origin` `schedule`, the schedule id, `publish`, `force` from `due.force`, and the launch marker `<schedule id>:<claim token>` in the job's `stats`); `active()` returns the marker, and a launch adopts a template's unfinished job only when it carries its own marker. A template in the remap state is refused `template_needs_remap` before any write. Each job unit is `step($jobId, $left)`, the tick's time left, so a tick still does one `StepBudget` of work. A launch that kept its job after a crash (no `lastImport`) records `lastImport` from the job (its `sha256` and staged id) when the job completes. | Carried from Tasks 7 and 8. |
| J16 | **Routes**, under `manage_options`: `GET jobs` (`{items, hasMore, total}`, `?dryRun=1` for dry runs, `limit` 1-100 (20), `cursor` the last id seen; `total` counts every row of that kind, so the tab's count is never the page's length); `POST jobs` (`templateId`, `fileId` or `sourceId`, `dryRun: true`, `publish`, `delimiter`; 201 with the job); `GET jobs/{id}`; `POST jobs/{id}/run` (one step, the job after it); `POST jobs/{id}/start` (J11; 201, or 200 for a repeated call); `POST jobs/{id}/pause`, `/resume`, `/cancel` (J3); `GET jobs/{id}/records` (`after`, `limit` 1-200 (50), `status`, or `filter=change` for rows that create or update). A job reads as `{id, kind, status, dryRun, dryRunOf, startedAs, templateId, templateRevision, templateName, origin, scheduleId, publish, force, source: {kind, id}, format, counters, recordTotal, read, sourceStored, warnings, error, createdAt, updatedAt, startedAt, finishedAt}`; `sourceStored` says whether the file it reads is still stored, so the admin offers Resume or Run only when they can work. | EmDash's `jobs/*`, WordPress's lower-case codes. |
| J17 | **The admin.** The Jobs tab lists imports (real runs): template, status (EmDash's words: "Waiting to start", "Running", "Paused", "Completed", "Failed", "Cancelled"), the record counts (`RecordCounts`), when it started, and, for one that hasn't ended (an orphan job from an old claim included), **Run** (steps it from the page until it ends or is left) and **Cancel** (confirmed: "Records already written stay."), with **Resume** for a paused or failed one. Below, **Dry runs** lists the dry runs; **View plan** opens one: its counts ("What the import would do"), the records table (Key, Action, Changes, each field before → after, or why it would fail), **Show records** (All, Will change, Failed, Filtered out), **Load more**, and **Run import**, enabled once the dry run finished with at least one record. The tab's count and summary come from `total`. | Brief; EmDash `JobsTab`, `DryRuns`, `PreviewStep`; Task 7 report. |
| J18 | **Memory** is bounded by one record, whatever the file's size: `JobRunnerMemoryTest` runs a 20 MB CSV and a near-limit XLSX in a fresh PHP process and asserts the peak a run adds stays under 8 MiB. A workbook's conversion holds the archive's bytes once (the reader's `ZipParts`, as EmDash's reader holds the workbook), so it is bounded by the 10 MiB workbook limit plus 4 MiB, never by the expanded sheet or the records. Measured: a 21 MB CSV adds 1.07 MB; a 9.4 MB workbook adds 10.5 MB converting and 1.16 MB running. | Task 5 review Minor 5. |
| J19 | **Uninstall** drops both tables; the migration drops `fluximporter_logs` (there are no users of it: P3). | Global Constraints. |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Step | `StepBudget::seconds()` (20 s, less on short hosts), or a tick's time left | `budgetMs` (4,000 ms) per batch |
| Records per step | as many as fit the step | `batchSize` (50, at most 500) |
| Lease | the step's time plus 30 s, released on shutdown | the batch's lease |
| Dry run kept | 1 hour idle | `DRY_RUN_IDLE_MS` (1 hour) |
| Errors and warnings per record row | 50 and 20 | 50 and 20 |
| Characters per row message | 1,000 | `MAX_RECORD_MESSAGE_LENGTH` (1,000) |
| Bytes of a change's `before` or `after` in a row | 65,536 (`RecordRow::MAX_CHANGE_BYTES`), then `…` | not limited |
| Unfinished real jobs per template | 1 | not limited |

## 4. Differences that remain

- A real run starts only from a dry run over REST and in the admin (J11); EmDash's `jobs/create` also takes `dryRun: false`.
  `dry_run_required` and `dry_run_empty` are WordPress-only codes.
- One unfinished real job per template (J4), as slice 1 had.
- A step is time-bounded only; there is no `batchSize`.
- Unchanged is decided by fingerprints of what was mapped; there is no `writtenRev` to tell an editor's change apart
  (EmDash marks such a field unconfirmed and compares it). An editor's change to a field the feed didn't change is
  overwritten only when another mapped value changes.
- No `locked`, `conflict` or `removed` rows yet; no planned-terms memory across records in a dry run (each record
  shows a term it would create as new).
- `schedule_id` is a UUID string (J13); the plan said `?int`, but schedules' ids are UUIDs (Ruling 25).
- Fingerprints are EmDash's (SHA-256 of the canonical JSON, 12 bytes, base64url, 16 characters); the plan said hex
  (Ruling 25).
- Unchanged compares by the target (J9): core fields and meta against the form WordPress stores, ACF deep, taxonomies
  as sets, dates by instant; only a prefixed destination falls back to the mapping's type, since WordPress's meta has
  no field types. EmDash compares by the target field's type.
- `Diff::parseDate` reads what V8's `Date.parse` reads on workerd (clock zone UTC, so a date-time without a zone is
  UTC) for the ECMA-262 format and the other forms imports commonly carry: a space for `T`, `UTC`/`GMT` and offsets
  without a colon, `2026/12/01`, `12/01/2026` (month first), English month names and the `toUTCString` form, with a
  day past the month's end rolling over. Other forms V8 guesses at (two-digit years, AM/PM, zone names such as `EST`,
  leading spaces) are read as no date here, so such a value compares as changed. The shared `diff-cases.json` pins the
  forms both read.
- Fingerprints are taken over the mapped values (`RecordPlanner::canonical`: each mapping name's value as the template
  mapped it), not over EmDash's `canonicalData` and sent forms, so the same record's fingerprints differ between the
  platforms and can't be carried from one to the other. The canonical JSON sorts object keys by byte (`strcmp`), not
  by UTF-16 code unit as JavaScript does; the two orders differ only for keys mixing characters above U+FFFF with
  ones in U+E000-U+FFFF.
- A record row's change keeps at most 64 KiB of each `before` and `after` (§3), so one huge field can't make the row
  larger than MySQL's `max_allowed_packet`; a row the database refuses fails its record `record_not_saved`.
- `start()` inserts the real job, then claims the dry run (EmDash claims, then creates). A crash between the two
  leaves an unclaimed `created` real job that holds the template (`job_in_progress`) until it is run or cancelled from
  the Jobs tab as an orphan.
- `force` is kept on the job only (J4).

## 5. Review focus

1. **Unchanged from cron as from the wizard** (Review Focus 1): `DryRunTest::test_unchanged_source_is_unchanged_from_cron_as_from_wizard`.
2. **A killed step** resumes without rewriting a record and fires the hook again only for the one in flight (Review Focus 2):
   `JobRunnerTest::test_killed_chunk_resumes_without_rewriting_records`, `HooksTest::test_killed_step_fires_again_only_for_the_unfinished_record`.
3. **Memory**: `JobRunnerMemoryTest`.
4. **The scheduler** still starts one job for two ticks (`SchedulerTest::test_concurrent_ticks_start_one_job`), now through the new runner.
