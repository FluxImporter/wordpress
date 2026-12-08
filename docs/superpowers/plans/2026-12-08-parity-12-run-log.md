# Parity slice 12 — run log with CSV export Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** `GET flux-importer/v1/jobs/<id>/log.csv` streams a job's records in EmDash's `LOG_COLUMNS` order, every cell
escaped as EmDash's `csvCell`, as `fluximporter-<id>.csv`; the admin downloads it where EmDash does; the Run log
dialog shows a schedule's last 10 runs and says so.

**Architecture:** `LogCsv` (`src/Jobs/`) writes the header and the rows a page at a time to a stream.
`JobsEndpoint::logCsv` returns a `CsvResponse`, which a `rest_pre_serve_request` filter streams to the client after
WordPress has checked the nonce and capability and sent the headers. The admin reads it with `apiFetch` and saves the
`Blob`.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite.

**Spec:** `docs/superpowers/specs/2026-12-08-parity-12-run-log-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- The shared fixtures pass unchanged; `csv-cell-cases.json` comes from emdash PR #129, synced with
  `bin/sync-shared-fixtures.sh 3ee7274abf31e32b1b43a143fe60756ebde58410`.
- No database change (version 19 stays). No new admin styles: theme classes and components only. Stay out of the
  wizard's Map step files (Task 16's review owns them).
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` on WordPress 7.1.5, `--filter LogCsvTest` on both suites, the shared-fixtures
  check, and the browser walk. Actions is off (Ruling 48): the results go in the PR body.

## Review Focus

1. **Formula injection.** Every cell goes through `LogCsv::cell`, which matches EmDash on all 88 shared cases,
   whitespace that JavaScript trims included.
2. **Streaming.** No step holds more than one page of rows; a big log never builds in memory.
3. **Access.** The route is the plugin's usual GET: the capability check and WordPress's cookie nonce apply before
   anything is written.

## Task 1: Spec and plan

- [x] This plan and the spec, committed on `parity-12-run-log`.
- [x] The emdash fixture PR (#129, `3ee7274`) merged first; the fixtures synced.

## Task 2: Failing tests

**Files:** `tests/Unit/Jobs/LogCsvTest.php`, `tests/WordPress/Jobs/LogCsvTest.php`.

- [x] `LogCsvTest::test_matches_emdash_csv_cells`, `test_formula_prefixes_quoted`,
  `test_streams_without_loading_all_rows`, plus the route, a rollback's numbers and the served body.
- [x] Run them: they fail (no `LogCsv`, no route).

## Task 3: The CSV and the route

**Files:** `src/Jobs/LogCsv.php`, `src/Jobs/RecordRepository.php`, `src/Jobs/Journal.php`, `src/Api/CsvResponse.php`,
`src/Api/Endpoints/JobsEndpoint.php`, `src/Plugin.php`.

**Interfaces:** spec §3.

- [x] `LogCsv::cell` (D5), `cells` (D2), `line` (D1), `write` (D3, D4, D6).
- [x] `RecordRepository::logPage`, `Journal::seqs`.
- [x] `CsvResponse` and its `rest_pre_serve_request` filter (D7); the route and its `status` enum (D8).

## Task 4: Admin

**Files:** `assets/admin/js/imports/api.js`, `assets/admin/js/imports/home/jobs/api.js`,
`assets/admin/js/imports/home/jobs/JobsTab.jsx`, `assets/admin/js/imports/wizard/run/RunStep.jsx`,
`assets/admin/js/imports/home/schedules/RunLog.jsx`, `assets/admin/js/imports/home/templates/api.js`, their tests.

- [x] `downloadLog` and `saveBlob` (D9).
- [x] Jobs rows and the Run step offer the downloads (D10).
- [x] The Run log sentence (D11).
- [x] The browser walk downloads a scheduled run's log from its Jobs row.

## Task 5: Verify and merge

- [x] The Definition of done and the filtered runs.
- [x] PR "Parity slice 12: run log" with the acceptance list and the results; rebase on `origin/main` right before
  merging; merge with `--merge`.
