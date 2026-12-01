# Parity slice 6 — jobs, records and the dry run Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** EmDash's jobs on WordPress: a job streams its records in resumable steps and keeps a row per record; a dry
run plans every record with its changes and writes nothing; a real run starts from a finished dry run, never rewrites
a record after a killed step, and finds an unchanged feed unchanged from cron as from the admin.

**Architecture:** The readers resume from a byte offset. `JobRepository` and `RecordRepository` keep the rows.
`JobRunner` creates a job (template snapshot, source, XLSX converted once), and `step()` reads from the cursor under a
lease, hands each record to `RecordPlanner` (map, find, fingerprints and `Diff`, plan, write), writes the row and the
cursor after every record, and fires `Hooks`. `JobsEndpoint`, the CLI and the scheduler drive it; the Jobs tab shows
imports, dry runs and a dry run's plan.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-06-dry-run-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- `docs/shared/fixtures/diff-cases.json` is binding (synced into `tests/Fixtures/shared/`).
- Database version 10 creates `fluximporter_jobs` and `fluximporter_records` and drops `fluximporter_logs` only.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` (wp-env on 8892/8893), CI green, `vendor/bin/phpunit --filter 'Jobs|DryRun|Diff'`
  in both suites, and the browser walk `tests/e2e/run.mjs`, extended to a dry run followed by a real run.

## Review Focus

1. **Unchanged from cron as from the wizard** (plan Review Focus 1).
2. **A killed step** (plan Review Focus 2): no record written twice, the hook again only for the record in flight.
3. **Memory**: one record at a time, whatever the file's size.

## PRs

1. "Parity slice 6: dry run": this spec and plan, the fixture, `Diff`, `Fingerprints`, the resumable readers and the
   XLSX conversion (Tasks 1-3).
2. "Parity slice 6, part 2: jobs, records and the runner": the tables, repositories, runner, hooks, routes, CLI and
   scheduler, with the old job path removed (Tasks 4-6).
3. "Parity slice 6, part 3: the Jobs tab": the admin and the browser walk (Task 7).

Each merges into `main` before the next is opened from it.

## Task 1: Shared fixture

**Files:** emdash `packages/emdash/scripts/shared-fixtures.mjs`, `docs/shared/fixtures/diff-cases.json`; here
`tests/Fixtures/shared/` and its `SOURCE`.

- [x] Generate `diff-cases.json` from `engine/diff.ts` `same()` (emdash PR #104), and sync it.

## Task 2: Failing tests

**Files:** `tests/Unit/Jobs/*`, `tests/Unit/Sources/Readers/*`, `tests/WordPress/Jobs/*`.

- [x] `DiffTest::test_matches_emdash_same_cases`, `FingerprintsTest`, `ResumeTest` (each reader resumes from every
  record's end), then the WordPress suite: `DryRunTest` (`test_writes_nothing`, `test_plan_create_update_unchanged_with_changes`,
  `test_real_run_needs_finished_dry_run`, `test_unchanged_source_is_unchanged_from_cron_as_from_wizard`),
  `JobRunnerTest::test_killed_chunk_resumes_without_rewriting_records`, `HooksTest` (the amendment's five) and
  `JobRunnerMemoryTest`. Run them: all fail.

## Task 3: Diff, fingerprints and resumable readers

**Files:** `src/Jobs/{Diff,Fingerprints}.php`, `src/Sources/Readers/*`.

**Interfaces:**
```php
final class Diff { public static function same(mixed $before, mixed $after, string $how): bool; }
final class Fingerprints { public static function of(array $mappedFields): array; /* name => 16 characters */ }
interface ReaderInterface { public function records(string $path, array $source, array $options): Generator;
    /** @return array{offset: int, seq: int} */ public function position(): array; }
final class XlsxReader { public function convert(string $path, array $source, string $to): array; }
```

- [x] `Diff` (J9) against the fixture, `Fingerprints` (J9), `startOffset`/`startSeq` and `position()` for every
  reader (J5), `XlsxReader::convert()` (J6).

## Task 4: Tables and repositories

**Files:** `src/Storage/Database/Migrator.php` (version 10), `src/Jobs/{JobRepository,RecordRepository,RecordRow,JobSource,JobProgress}.php`,
`uninstall.php`.

**Interfaces:**
```php
final class RecordRepository { public function put(int $jobId, int $seq, RecordRow $row): void;
    /** @return list<RecordRow> */ public function page(int $jobId, int $afterSeq, int $limit, ?string $status = null): array; }
```

- [x] J1, J2, J12 (`usesStaged`), J19.

## Task 5: The runner and hooks

**Files:** `src/Jobs/{JobRunner,RecordPlanner,Hooks}.php`, `src/Importer/{RecordWriter,TermResolver}.php`,
`docs/hooks.md`; removed: `src/Importer/{JobRunner,ChunkedProcessor,ChunkResult}.php`,
`src/Core/Exceptions/ChunkFailedException.php`, `src/Queue/*`, `src/Storage/Repositories/LogRepository.php`,
`src/Schedules/SliceOneJobs.php`. `ImportBudget` and `Importer\ImportResult` stay: the new step checks the budget, and
the destinations return `ImportResult`.

**Interfaces:**
```php
final class JobRunner { public function create(string $templateId, JobSource $source, array $options): int;
    public function step(int $jobId, ?float $seconds = null): JobProgress; public function start(int $dryRunId): int; }
final class Hooks { public static function recordWritten(int $objectId, array $context): ?array; /* … */ }
```

- [x] J3, J4, J6-J10, J13, J14.

## Task 6: Routes, CLI and the scheduler

**Files:** `src/Api/Endpoints/JobsEndpoint.php`, `src/Cli/ImportCommand.php`, `src/Schedules/{Scheduler,ScheduleJobs,RunnerJobs}.php`,
`src/Plugin.php`.

- [x] J11, J15, J16, J12 (the tick clears dry runs).

## Task 7: Admin

**Files:** `assets/admin/js/imports/home/jobs/*`, `assets/admin/css/imports.css`, `tests/e2e/run.mjs`; the Settings
screen's General and Advanced tabs, `src/Settings/{SettingsSchema,SettingsStore}.php`.

- [ ] J17: the imports table, Run, Resume, Cancel, the dry runs and the plan with Run import; the browser walk makes a
  dry run, opens its plan and runs the import.
- [ ] The Chunk size and Redis queue settings go: nothing reads them once the chunk queue is removed (part 2).

## Task 8: Verify

- [ ] Definition of done, the filter, the browser walk, screenshots of the plan and the Jobs tab in the Default and
  Midnight colour schemes at 1280 and 390 px.
