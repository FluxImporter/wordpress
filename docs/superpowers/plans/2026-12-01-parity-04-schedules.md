# Parity slice 4 — schedules Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A saved template runs on a saved source on EmDash's cron timetable, from WP-Cron or a real cron, with one job
per run however many requests tick at once, as the user who scheduled it.

**Architecture:** `CronSyntax` checks an expression and computes its next run as EmDash does. `ScheduleRepository`
keeps the rows, written by compare-and-set. `Scheduler::tick()` sweeps part files, marks due schedules, then advances
launches one unit at a time under a per-schedule `OptionLock`, within the step budget: the pins and owner check, the
fetch steps (`FetchRunner`), the unchanged check and slice 1's job (`ScheduleJobs`). `SchedulesEndpoint` and
`CronEndpoint` expose them; the Schedules tab lists them and creates them.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-04-schedules-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- `docs/shared/fixtures/cron-cases.json` is binding (synced into `tests/Fixtures/shared/`).
- The cron token appears once, in the answer that makes it; never in a log, a list or an error.
- Database version 8 creates `fluximporter_schedules` only.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` (wp-env on 8892/8893), CI green, `vendor/bin/phpunit --filter 'Schedule|Cron'`,
  and the browser walk `tests/e2e/run.mjs`, which creates a schedule.

## Review Focus

1. **Two ticks at once** (plan Review Focus 4): one job, each post written once.
2. **The step budget**: a tick never starts a unit after its budget, and work left goes on 10 s later.
3. **The token**: constant-time, hashed, shown once.

## Task 1: Shared fixture

**Files:** emdash `packages/emdash/scripts/shared-fixtures.mjs`, `docs/shared/fixtures/cron-cases.json`; here
`tests/Fixtures/shared/` and its `SOURCE`.

- [x] Generate `cron-cases.json` from `cron-syntax.ts` and croner (emdash PR #97), and sync it.

## Task 2: Failing tests

**Files:** `tests/Unit/Schedules/*`, `tests/WordPress/Schedules/*`, `tests/Unit/Sources/*`.

- [x] Write the brief's tests (spec §5), plus the web step (C15) and the sweep (C16), and run them: all fail.

## Task 3: Cron syntax and the row

**Files:** `src/Schedules/{CronSyntax,ScheduleRepository}.php`, `src/Storage/Database/Migrator.php` (version 8).

**Interfaces:**
```php
final class CronSyntax { public const CRON_MAX_LENGTH = 256; public static function problem(string $cron): ?string;
    public static function next(string $cron, float $after): ?int; }
final class ScheduleRepository { public function create(array $row): ?array; public function find(string $id): ?array;
    public function all(): array; public function write(string $id, int $version, array $patch): ?array;
    public function delete(string $id, int $version): bool; public function usingSource(string $id): array; }
```

- [x] `CronSyntax` (C3, C4), `ScheduleRepository` (C1, C2).

## Task 4: The scheduler

**Files:** `src/Schedules/{Scheduler,OptionLock,LockInterface,ScheduleJobs,SliceOneJobs,LaunchError}.php`,
`src/Sources/StagedFiles.php` (sweep), `src/Sources/Provider/{FetchLimits,FetchRunner}.php` and
`src/Sources/Url/UrlProvider.php` (web steps).

**Interfaces:**
```php
final class Scheduler { public const HOOK = 'flux_importer_tick'; public const LAUNCH_FAILURES_TO_PAUSE = 3;
    public function tick(): bool; /* true when work is left */ }
interface ScheduleJobs { public function create(string $templateId, string $path, array $options): int;
    public function step(int $jobId): string; /* the job's status after one chunk */ }
```

- [x] `OptionLock` (C7), `Scheduler` (C5, C6, C8-C12), web steps (C15), the sweep (C16).

## Task 5: Routes, the cron endpoint, CLI and wiring

**Files:** `src/Api/Endpoints/{SchedulesEndpoint,SourcesEndpoint}.php`, `src/Schedules/{CronEndpoint,CronToken}.php`,
`src/Cli/CronTokenCommand.php`, `src/Plugin.php`, `fluximporter.php`, `uninstall.php`.

- [x] Routes (C13), `source_in_use`, the cron endpoint and token (C14), the events (C19).

## Task 6: Admin

**Files:** `assets/admin/js/imports/home/schedules/*`, `assets/admin/css/imports.css`, `tests/e2e/run.mjs`.

- [x] The table, New schedule and its dialog, Edit, Active, Run now, Delete (C17, C18).

## Task 7: Verify

- [x] Definition of done, the filter, the browser walk, screenshots of the tab and the dialog in both themes at 1280
  and 390 px.
