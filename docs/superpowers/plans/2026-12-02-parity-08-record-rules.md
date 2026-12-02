# Parity slice 8 — record rules and missing entries Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** EmDash's record rules (`mode`, `updateFields`, `protectEdited`, `owner`) and missing entries (`rules.missing`,
the job option, the schedule setting) on WordPress, pinned by the shared `rules-cases.json`.

**Architecture:** `Rules` ports `engine/rules.ts`'s pure functions; `RecordPlanner` applies them as it plans a record
and reports the written state; `Owner` keeps the owner, source, job, written-state and mark meta; `Missing` is the
phase (count, then act) that `JobRunner::run()` steps after a completed first pass, journalling each act with slice 7's
`remove` kind. Part 2 adds the schedule setting and pauses.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-02-parity-08-record-rules-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- `rules-cases.json` is synced with `bin/sync-shared-fixtures.sh b8988b18f4576026c08909810931dd76679a1913`, never edited.
- Database version 13 (part 2) adds `fluximporter_schedules.missing` and the records key `(job_id, source_key(191))`.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp`, CI green, `--filter 'Rules|Missing|RecordRules'` in both suites, and the browser
  walk twice when a screen changes.

## Review Focus

1. **An empty source never empties the site** (`test_empty_source_refuses_missing_phase`).
2. **An unchanged feed from a schedule writes nothing** (`test_scheduled_run_writes_nothing_on_unchanged_feed`).
3. **Kept means kept:** edited, locked, pending and foreign-owned posts are never removed.

## PRs

1. "Parity slice 8: record rules": this spec and plan, the fixture sync, Tasks 1-5.
2. "Let a schedule remove missing entries" (stacked on 1): Task 6.

## Task 1: Failing tests

**Files:** `tests/Unit/Jobs/RulesTest.php`, `tests/WordPress/Jobs/RecordRulesTest.php`, `tests/WordPress/Jobs/MissingTest.php`.

- [x] `RulesTest::test_matches_emdash_rules_cases` over every list of `rules-cases.json`.
- [x] `RecordRulesTest`: `test_create_only_conflicts_on_existing`, `test_update_only_conflicts_on_missing`,
  `test_update_fields_limit`, `test_protect_edited_skips_after_manual_edit`.
- [x] `MissingTest`: `test_trash_and_unpublish`, `test_empty_source_refuses_missing_phase`, `test_delete_action_invalid`,
  `test_missing_trashed_conflict`, `test_scheduled_run_writes_nothing_on_unchanged_feed`,
  `test_missing_phase_fires_record_removed`, `test_refused_phase_fires_nothing`.
- [x] Run them: all fail.

## Task 2: `Rules` and the planner

**Files:** `src/Jobs/Rules.php`, `src/Jobs/RecordPlanner.php`.

- [x] `Rules`: `modeSkip`, `narrow`, `edited`, `sameFields`, `protect`, `missingLimit`, the messages (spec M1, M2, M4, M7).
- [x] `RecordPlanner::decide()`: EmDash's skip messages; `updateFields` narrowing with carried fingerprints;
  `protectEdited` from the written state; `missing_trashed`; the republish of an unpublished post; `written()` reads the
  written state after a write.

## Task 3: Owners and the runner's writes

**Files:** `src/Jobs/Owner.php`, `src/Importer/RecordWriter.php`, `src/Jobs/JobRunner.php`.

- [x] The owner only on insert; `Owner::stamp()` (source, job, written state, mark cleared) after each write and
  refresh; `Owner::drop()` for any real record that reaches a foreign stamp (spec M3, M5, M18).

## Task 4: The missing phase

**Files:** `src/Jobs/Missing.php`, `src/Jobs/JobRunner.php`, `src/Jobs/RecordRow.php`, `src/Jobs/JobCounters.php`,
`src/Jobs/RecordRepository.php`, `src/Api/Endpoints/JobsEndpoint.php`, `src/Template/TemplateValidator.php`,
`src/Sources/Readers/XlsxReader.php`, `docs/hooks.md`.

- [x] `rules.missing` for posts only (M6); the job option and `stats.missingLimit` (M7); `unkeyed` and XLSX skipped rows
  (M8); `Missing::enter`, `wholeFeed`, the count and act stages, the threshold, the verdicts, the journal, the mark,
  `record_removed`, the rows and the `removed` counter (M9-M16).

## Task 5: Jobs tab and verification

**Files:** `assets/admin/js/imports/home/jobs/words.js` and its tests.

- [x] The `removed` counter and the phase's rows read in the Jobs tab and the plan.
- [x] Definition of done, the filters, the browser walk twice; open and merge PR 1.

## Task 6: Schedules (part 2)

**Files:** `src/Storage/Database/Migrator.php` (version 13), `src/Schedules/ScheduleRepository.php`,
`src/Api/Endpoints/SchedulesEndpoint.php`, `src/Schedules/Scheduler.php`, `assets/admin/js/imports/home/schedules/`.

- [x] Failing tests: `SchedulesApiTest` (`missing_required`, above the template's, refused without `rules.missing`),
  `SchedulerTest` (the option passed, `empty_feed`, `missing_refused`), the dialog's Jest test.
- [x] The column and the records key, the checks, the launch option, the pauses, the select.
- [x] Definition of done, the browser walk twice; open PR 2, branched from PR 1, against `main` once PR 1 merged.
