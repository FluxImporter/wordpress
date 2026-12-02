# Parity slice 7 — run journal and rollback Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** EmDash's journal and rollback on WordPress: every real import journals what each entity held before its
first write; a rollback (dry or real) deletes what the import created, restores what it updated, brings back what it
removed, and keeps whatever changed since; retention prunes jobs, record rows and journal rows after 30 days.

**Architecture:** `Journal` keeps one row per job and entity in `fluximporter_journal`; `JobRunner` calls `begin()`
before a record's write and `wrote()` after it. `EntitySnapshot` reads an entity's journalled values (core fields, the
template's meta keys, its taxonomies' terms), fingerprints them and puts them back. A rollback is a job (`kind`
`rollback`) that `JobRunner::step()` drives like an import, handing each journal row to `Revert`. `Rollback` creates
rollback jobs (`plan()`, `start()`); `Retention` prunes from the scheduler's tick. The Jobs tab gets Roll back and its
dialog.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-07-journal-rollback-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- Database version 12 creates `fluximporter_journal` only.
- `user_pass` is never journalled, and a rollback never changes a password or sends a password-changed email.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` (wp-env on 8892/8893), CI green, `--filter 'Rollback|Journal|Retention'` in both
  suites, and the browser walk `tests/e2e/run.mjs`, extended to a dry rollback and a rollback, run twice in a row.

## Review Focus

1. **Kept means kept:** an entity changed since the import is never overwritten or deleted.
2. **The dry rollback predicts the real one**, count for count.
3. **A killed rollback step** resumes without undoing anything twice.

## PRs

1. "Parity slice 7: run journal and rollback": this spec and plan, the table, journal, rollback, retention, routes
   (Tasks 1-5).
2. "Parity slice 7, part 2: the rollback dialog" (if part 1 is over about 5,000 lines): the admin, the focus fix and
   the browser walk (Task 6).

## Task 1: Failing tests

**Files:** `tests/WordPress/Jobs/RollbackTest.php`, `tests/WordPress/Jobs/{Journal,Retention,EntitySnapshot}Test.php`,
`tests/Unit/Jobs/RollbackPlanTest.php`, `assets/admin/js/imports/home/jobs/__tests__/*`.

- [x] `RollbackTest`: `test_deletes_created_restores_updated`, `test_keeps_entries_edited_since`,
  `test_dry_rollback_counts_match_real_rollback`, `test_restores_meta_and_terms`,
  `test_rollback_resumes_after_killed_step`, `test_retention_prunes_after_30_days`,
  `test_rollback_fires_restore_and_delete_hooks`, `test_dry_rollback_fires_no_hook`. Run them: all fail.
- [x] Jest: the stale failed read keeps Load more's focus; the rollback dialog. Run them: they fail.

## Task 2: Table and journal

**Files:** `src/Storage/Database/Migrator.php` (version 12), `fluximporter.php`, `uninstall.php`,
`src/Jobs/{Journal,EntitySnapshot}.php`, `src/Jobs/JobRunner.php`.

**Interfaces:**
```php
final class Journal {
    public function begin(int $jobId, int $seq, Template $t, string $key, ?int $objectId, bool $mayHaveWritten,
        string $kind = 'update'): ?array; // journal_too_large
    public function wrote(int $jobId, Template $t, string $key, int $objectId): void;
    public function attachment(int $jobId, int $seq, int $attachmentId): void;
}
final class EntitySnapshot {
    public static function scope(Template $t): array;
    public static function read(string $entity, int $id, array $scope): ?array;
    public static function fingerprints(string $entity, array $snapshot, bool $created): array;
}
```

- [x] R1-R5; the runner journals real imports (`stats.journal`).

## Task 3: Rollback

**Files:** `src/Jobs/{Revert,Rollback,RollbackPlan}.php`, `src/Jobs/{JobRunner,JobRepository,JobCounters,RecordRow}.php`.

**Interfaces:**
```php
final class Rollback { public function plan(int $jobId): RollbackPlan; public function start(int $jobId): int; }
final class RollbackPlan { public function __construct(public readonly int $toDelete, public readonly int $toRestore,
    public readonly int $toBringBack, public readonly int $kept, public readonly int $gone = 0); }
```

- [x] R6-R12, R14.

## Task 4: Retention

**Files:** `src/Jobs/Retention.php`, `src/Schedules/{Scheduler,ScheduleJobs,RunnerJobs}.php`, `tests/Support/FakeScheduleJobs.php`.

- [x] R13.

## Task 5: Routes

**Files:** `src/Api/Endpoints/JobsEndpoint.php`, `src/Api/Endpoints/SchedulesEndpoint.php`, `src/Plugin.php`.

- [x] R15; the `rolled_back` pause message.

## Task 6: Admin

**Files:** `assets/admin/js/imports/home/jobs/*`, `assets/admin/css/imports.css`, `tests/e2e/run.mjs`.

- [x] R16, R17; the browser walk makes a dry rollback, then a rollback, and checks the import's posts are gone.

## Task 7: Verify

- [ ] Definition of done, the filter, the browser walk twice, screenshots of the rollback dialog in the Default and
  Midnight colour schemes at 1280 and 390 px.
