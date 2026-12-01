# Parity slice 1 — template format and migration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** WordPress reads, validates and runs template v1 as EmDash does, and every importer becomes a template.

**Architecture:** A pure-PHP format layer (`src/Template/`, `src/Sources/Readers/`) ports EmDash's validator,
engine, conversions and readers, and is tested against the shared fixtures. A thin WordPress layer stores templates
(`fluximporter_templates`), migrates importers into them, writes mapped records into posts, users and terms, and
runs jobs through the existing chunk queue from REST and WP-CLI. The old importer screens and routes go.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, `league/commonmark` 2,
`fluximporter/jsonata-php` 0.2.2, `@wordpress/env` for the WordPress suite, Jest for the admin helper.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-01-template-format-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case` (`RECREATE_PROMPT.md` §15, §16, §18).
- The shared contract is binding: `docs/shared/template-format.md` (emdash `cd40617` plus PR #81) and the fixtures in
  `tests/Fixtures/shared/` (pinned in `SOURCE`). A WordPress difference goes to the contract first.
- Records reach the expression engine only in `JsonValue::decode` form. An evaluation may take about 1 s.
- Database version 6 belongs to this slice; the migration creates `fluximporter_templates` and drops only
  `fluximporter_importers`.
- No AI attribution in commits or PRs. Stage files by name. Commit messages are written to a file and committed with
  `-F`. `source ~/.nvm/nvm.sh && nvm use 20` before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp`, CI green, and `vendor/bin/phpunit --filter 'Template|Readers|Migration|RoundTrip'`.

## Review Focus

1. **A conversion that differs from EmDash's.** `value-cases.json` and `readers/` pin them; a case that passes by a
   special case in the test, not in the code, hides a difference.
2. **A migrated importer that imports records it used to filter out.** A `regex` rule or an over-long filter must
   leave the template refusing jobs (`filter_rewrite_needed`), never a template without a filter that runs.
3. **A rule dropped silently by the migration.** Every key of `source_config` and `field_mapping` lands in the
   template or in a note (spec §3).
4. **Meta values.** `json` arrays serialised by WordPress, numbers as JavaScript text, booleans `"1"`/`"0"`, as the
   contract now says.

## Part 1 (first PR): the format

### Task 1: Failing parity tests

**Files:** `tests/Unit/Template/{ValueCasesTest,TemplateValidatorTest,FilterMigrationTest}.php`,
`tests/Unit/Sources/Readers/ReaderCasesTest.php`, `tests/Fixtures/templates/emdash-page/*.json`.

**Interfaces:** consumes `tests/Fixtures/shared/`; produces the test names of Task 4's brief.

- [ ] Copy the EmDash page's JSON examples into `tests/Fixtures/templates/emdash-page/` (a fragment is wrapped in the
  smallest template that holds it).
- [ ] Write the four test classes and run them: every test fails (classes missing).

### Task 2: Values, dates and the engine

**Files:** `src/Template/{Problem,Template,MapContext,MappedRecord,ValueConverters,LuxonFormat,TemplateEngine,
PortableTextHtml,FieldTarget}.php`, `src/Destination/{DestinationRegistry,PrefixedFieldInterface}.php`.

**Interfaces:**
```php
final class ValueConverters { /** @return \Closure(mixed): array{ok: true, value: mixed}|array{ok: false, code: string, message: string} */
    public static function forMapping(array $mapping, ?string $targetType, string $siteTimezone): \Closure;
    public static function slugify(string $s): string; public static function text(mixed $v): ?string; }
final class LuxonFormat { public static function problem(string $format): ?string;
    public static function parse(string $text, string $format, string $zone): ?array; public static function format(int $ms, string $format, string $zone): string; }
final class TemplateEngine { public function map(Template $t, mixed $record, MapContext $ctx): MappedRecord; }
```

- [ ] `ValueCasesTest` green.
- [ ] Unit tests for `LuxonFormat`, `TemplateEngine`, `PortableTextHtml` (P8 codes) and `FieldTarget`.

### Task 3: The validator

**Files:** `src/Template/TemplateValidator.php`, `src/Sources/Readers/SourcePaths.php`.

**Interfaces:** `validate(mixed): list<Problem>`, `checkSite(Template): list<Problem>`, `warnings(Template):
list<string>`.

- [ ] `TemplateValidatorTest` green, with zod 4's messages and EmDash's paths.

### Task 4: Readers

**Files:** `src/Sources/Readers/{ReaderInterface,ReaderError,ReaderFactory,CsvReader,JsonReader,JsonlReader,
XmlReader,XmlRecordParser,ByteSource}.php`.

- [ ] `ReaderCasesTest` green; unit tests for limits (4 MiB, nesting) and the delimiter.

### Task 5: Filter migration and the step budget

**Files:** `src/Template/FilterMigration.php`, `src/Importer/StepBudget.php`.

**Interfaces:** `FilterMigration::convert(list<array> $rules, string $logic, bool $jsonSource): array{filter: ?string,
warnings: list<string>, rewriteNeeded: bool, notes: list<string>}`; `StepBudget::seconds(): float`.

- [ ] `FilterMigrationTest` green; `StepBudgetTest`.
- [ ] Definition of done; open "Parity slice 1 (part 1 of 2): template format", merge.

## Part 2 (second PR): templates, jobs and the migration

### Task 6: Storage and the migration

**Files:** `src/Storage/Repositories/TemplateRepository.php`, `src/Storage/Database/{Migrator,ImporterMigration}.php`,
`fluximporter.php` (DB version 6), `uninstall.php`.

- [ ] `MigrationTest::test_v5_importer_rows_become_templates` (WordPress suite) red, then green;
  `ImporterMigrationTest` covers every row of spec §3.

### Task 7: Writing records

**Files:** `src/Importer/{RecordWriter,TermResolver,JobRunner,ChunkedProcessor,ImportBudget}.php`.

- [ ] The writer: core fields, meta values (spec S10), `acf:`, prefixes, taxonomies (S9), `publishAt` (S11), keys
  and owners (S12), `rules.mode`.
- [ ] Chunks run on `StepBudget::seconds()`.

### Task 8: Routes, CLI and removals

**Files:** `src/Api/Endpoints/{TemplatesEndpoint,JobsEndpoint}.php`, `src/Cli/ImportCommand.php`, `src/Plugin.php`,
`src/Admin/*`, `assets/admin/js/imports/api.js`, deletions of spec S15.

- [ ] `RoundTripTest::test_emdash_csv_posts_template_imports_and_runs` red, then green.
- [ ] `listOrNone` reads `{ items, total? }`; tab tests updated.
- [ ] Definition of done, `tests/e2e/run.mjs` walk; open "Parity slice 1 (part 2 of 2): templates, jobs and
  migration", merge.
