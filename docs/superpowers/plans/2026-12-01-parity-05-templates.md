# Parity slice 5 — templates as files, with revisions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A template moves between sites and platforms as EmDash's template file, and every write to a saved
template compares the revision the caller read.

**Architecture:** `TemplateFiles` writes and reads the file, keeps an imported template that needs re-mapping in the
remap state, and saves and deletes by compare-and-set on `revision`. `Remap` says what an imported template needs on
WordPress and applies the answers, `rules.updateFields` included. `TemplatesEndpoint` exposes them; jobs and schedules
refuse a template in the remap state; the Templates tab lists templates and imports, exports and deletes them.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-05-templates-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class with logic, named `test_snake_case`.
- Error codes are EmDash's in lower case (`template_changed`, `template_in_use`, `invalid_file`,
  `unsupported_file_version`, `unsupported_template_version`, `remap_update_fields`, `validation_error`); the one
  WordPress-only code is `template_needs_remap` (Ruling 23).
- The shared fixtures are binding: `templates/emdash-posts-csv.json` is compared key by key, and
  `templates/wordpress-posts-csv.json` must equal this plugin's export.
- Database version 9 alters `fluximporter_templates` only.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` (wp-env on 8892/8893), CI green, `vendor/bin/phpunit --filter
  'TemplateFiles|TemplateRoundTrip'` and `npm run test:wp -- --filter 'TemplateFiles|TemplateRoundTrip'`, Jest, and
  the browser walk `tests/e2e/run.mjs`, with screenshots in Default and Midnight at 1280 and 390 px.

## Review Focus

1. **A stale revision never writes** (spec T7, T8).
2. **The round trip** keeps everything both platforms have (T3, T4).
3. **A template in the remap state never runs** (T6).

## Task 1: Failing tests

**Files:** `tests/Unit/Template/{TemplateFilesTest,RemapTest}.php`, `tests/WordPress/Template/TemplateRoundTripTest.php`,
`tests/WordPress/Template/TemplatesApiTest.php`.

**Interfaces:** the brief's tests: `TemplateFilesTest::test_export_matches_emdash_file_shape`,
`test_import_over_max_bytes_refused`, `test_stale_revision_refused`; `TemplateRoundTripTest::test_emdash_file_round_trips`,
`test_updateFields_rewritten_with_remap`, `test_wordpress_export_fixture_written`.

- [ ] Write them, with the route tests (update size cap, delete in use, `template_needs_remap` from jobs and
  schedules), and run both suites: all fail (no classes, no routes).

## Task 2: Storage

**Files:** `src/Storage/Database/Migrator.php` (version 9), `fluximporter.php`, `src/Storage/Repositories/TemplateRepository.php`,
`src/Schedules/ScheduleRepository.php`.

**Interfaces:**
```php
TemplateRepository::create(string $name, string $description, mixed $template, ?string $id = null,
    ?array $notes = null, bool $needsRemap = false): ?array;   // rows gain 'needs_remap' => bool
TemplateRepository::update(string $id, int $revision, array $patch): ?array; // patch may set 'needs_remap'
TemplateRepository::validName(string $name): bool;
ScheduleRepository::usingTemplate(string $templateId): array;
```

- [ ] `needs_remap tinyint(1) NOT NULL DEFAULT 0`, through `dbDelta` at version 9.

## Task 3: Remap

**Files:** `src/Template/{Remap,TemplateError}.php`.

**Interfaces:**
```php
final class Remap {
    /** @return array{target: bool, fields: list<array{key: string, type: string, reason: string}>,
     *                taxonomies: list<string>, updateFields: list<string>|null}|null */
    // The validator answers which targets and field keys the site has (fieldTargetProblem, siteHasTarget).
    public static function needs(mixed $body, bool $foreign, TemplateValidator $validator): ?array;
    public static function apply(array $body, mixed $remap, ?array $needs): array; // throws TemplateError
    public static function problems(array $needs): array; // list<Problem>, code 'remap'
}
final class TemplateError extends RuntimeException { public function __construct(string $code, string $message,
    int $status, array $data = []); public function errorCode(): string; public function status(): int;
    public function data(): array; }
```

- [ ] Port `remapNeeds`, `answerProblems`, `renamed` and `applyRemap` (spec T3, T4).

## Task 4: TemplateFiles

**Files:** `src/Template/{TemplateFiles,ImportResult}.php`.

**Interfaces:**
```php
final class TemplateFiles {
    public function __construct(TemplateRepository $templates, ScheduleRepository $schedules,
        TemplateValidator $validator, ?Closure $clock = null, ?string $version = null);
    /** @return array{filename: string, file: array<string, mixed>} */
    public function export(string $id): array;
    public function import(mixed $file, ?string $name, mixed $remap = null): ImportResult;
    /** @return array{template: array<string, mixed>, check: array{problems: list<string>, warnings: list<string>}} */
    public function save(string $id, mixed $revision, array $changes): array;
    public function delete(string $id, mixed $revision): void;
    public function forSave(mixed $template): mixed;     // T9
    public function needsOf(array $row): ?array;          // the remap state's needs
    public static function filename(string $name): string;
}
```

- [ ] T1, T2, T5, T7, T8, T9.

## Task 5: Routes, jobs and schedules

**Files:** `src/Api/Endpoints/TemplatesEndpoint.php`, `src/Importer/JobRunner.php`,
`src/Api/Endpoints/SchedulesEndpoint.php`, `src/Plugin.php`, `tests/e2e/run.mjs` (version 2 answers
`unsupported_template_version`).

- [ ] T6, T10. The brief's tests and the route tests pass.

## Task 6: Shared fixture

**Files:** emdash `packages/emdash/scripts/shared-fixtures.mjs`, `docs/shared/fixtures/templates/wordpress-posts-csv{,.remap}.json`,
`docs/shared/fixtures/README.md`, `packages/emdash/tests/unit/template-files.test.ts`; here `tests/Fixtures/shared/`
and its `SOURCE`, `.gitignore` (`tests/Fixtures/out/`).

- [ ] Write the export, add it to the generator (emdash PR "Add the WordPress-exported template fixture"), merge,
  sync, and make `test_wordpress_export_fixture_written` compare with the synced copy (T12).

## Task 7: Templates tab

**Files:** `assets/admin/js/imports/home/templates/{TemplatesTab,ImportTemplateDialog,api}.js(x)`,
`assets/admin/js/imports/home/templates/__tests__/Templates.test.jsx`, `assets/admin/js/imports/home/Home.jsx`,
the admin stylesheet, `tests/e2e/run.mjs`.

- [ ] T11; Jest first (RED against the old tab), then the tab; a walk step imports, exports and deletes a template.

## Task 8: Verify and merge

- [ ] Definition of done; the filters; screenshots; PR "Parity slice 5: templates as files"; merge.
