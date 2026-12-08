# Parity slice 11 — references, authors and core-field values Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** the `reference` mapping type runs on WordPress (posts of the template's post type, by ID, slug or import
key), and `post_author`, `post_parent`, term `parent` and `role` follow the value rules of the WordPress track's Task 16.

**Architecture:** `ValueConverters::reference` ports EmDash's `referenceConverter`, and `TemplateEngine` runs it.
`LinkResolver` (`src/Importer/`) looks up every reference and core-field value of a mapped record before
`RecordPlanner` plans it, replacing each with what is written and failing the record on a miss. `TemplateValidator`
drops the P6 refusal and checks where a reference may go. The wizard offers the type with its two settings.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite.

**Spec:** `docs/superpowers/specs/2026-12-08-parity-11-references-authors-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- The shared fixtures pass unchanged. No contract change: `template-format.md` names the core fields and leaves
  their lookups to this slice.
- No database change (version 19 stays).
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only. No admin CSS change (a parallel design follow-up owns it).
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` on WordPress 7.1.5, `npm run test:wp:multisite`, and
  `--filter 'References|Authors|Users|Terms'`. Actions is off (Ruling 48): the results go in the PR body.

## Review Focus

1. **No privilege from a feed.** `role` never grants `manage_options` or `promote_users`; `post_author` never creates
   a user and never credits a network user who isn't on this site.
2. **Dry run equals real run.** Every lookup runs before the plan, so a dry run fails the records a real run would,
   except the documented `id`/`slug` forward references (spec D6).
3. **Unchanged stays unchanged.** A second run of the same feed plans `unchanged` for references, authors and parents.

## Task 1: Spec and plan

- [x] This plan and the spec, committed on `parity-11-references-authors`.

## Task 2: Failing tests

**Files:** `tests/WordPress/Jobs/ReferencesTest.php`, `tests/WordPress/Jobs/AuthorsTest.php`,
`tests/WordPress/Jobs/UsersTest.php`, `tests/WordPress/Jobs/TermsTest.php`,
`tests/WordPress/Multisite/NetworkAuthorsTest.php`.

- [x] `ReferencesTest::test_reference_by_key_slug_id`, plus misses, ambiguity, the dry run's planned key, `post_parent`
  from text, an unchanged re-run and the template problems.
- [x] `AuthorsTest::test_author_by_id_login_email_never_created`, plus `author_not_found`.
- [x] `UsersTest::test_role_administrator_refused`, plus `role_not_found` and an allowed role.
- [x] `TermsTest::test_parent_by_slug_name_id`, plus `parent_not_found` and `ambiguous_term`.
- [x] `NetworkAuthorsTest`: a network user who isn't a member of the site is `author_not_found`.
- [x] Run them: they fail.

## Task 3: Conversion and template checks

**Files:** `src/Template/ValueConverters.php`, `src/Template/TemplateEngine.php`, `src/Template/TemplateValidator.php`,
`tests/Unit/Template/ValueConvertersReferenceTest.php`, `tests/Unit/Template/TemplateEngineTest.php`,
`tests/Unit/Template/TemplateValidatorSiteTest.php`.

**Interfaces:** `ValueConverters::reference(array $o, bool $single): Closure` (spec D1).

- [x] The converter (split, trim, dedupe, 50 or 1, 200 or 256 characters, `not_scalar`).
- [x] The engine converts `reference` mappings; `blocks` stays the only later type.
- [x] `checkSite()`: no `not_supported_yet`; a reference on a user or term target, or into a core field other than
  `post_parent`, is a problem at `fields.<key>`.

## Task 4: The resolver

**Files:** `src/Importer/LinkResolver.php`, `src/Jobs/JobRunner.php`, `src/Jobs/RecordRepository.php`,
`src/Jobs/RecordPlanner.php`, `tests/WordPress/Importer/LinkResolverTest.php`.

**Interfaces:** `LinkResolver::resolve(Template, MappedRecord, ?Closure $plannedKey): void`;
`RecordRepository::plannedCreate(int $jobId, int $beforeSeq, string $key): bool`.

- [x] References by `id`, `slug`, `key`; `ambiguous_source_id`, `ambiguous_reference`; the dry run's planned key.
- [x] `post_author` (D7), `post_parent` (D8), term `parent` (D9), `role` (D10).
- [x] `JobRunner::decide()` resolves after mapping, before media and the plan.
- [x] `RecordPlanner::current()` compares a planned key as text, not as `0`.

## Task 5: Wizard

**Files:** `assets/admin/js/imports/wizard/fields.js`, `assets/admin/js/imports/wizard/map/Fields.jsx`,
`assets/admin/js/imports/wizard/__tests__/fields.test.js`.

- [x] `typesFor()` offers `reference` for `post_parent` and post custom fields; `typeLabel('reference')`.
- [x] Details: **Match by** and **Separator** for a reference, with existing components only.
- [x] The browser walk's block layout import leaves Author unmapped: its `author` column is a byline for the layout,
  which name matching proposes for Author and which now fails as `author_not_found`.

## Task 6: Verify and merge

- [x] The Definition of done, the filtered runs, the multisite suite.
- [x] PR "Parity slice 11: references and authors" with the acceptance list and the results; rebase on
  `origin/main` right before merging; merge with `--merge`.

## Fix round 1 (review of #102)

- [x] I1 (Ruling 58, spec D13): `post_author`, `post_parent` and `role` leave name matching and the AI answer; the Map
  step's one-line note; the walk checks Author stays unmapped. `fields.js` `LOOKUPS`, `suggestable()`, `lookupNote()`;
  `__tests__/suggest.test.js`.
- [x] I2 (spec D14): `RecordPlanner::parentLoop()`; `ReferencesTest` and `TermsTest` loop tests (self and two-node, dry
  run and real run).
- [x] I3: the contract records WordPress's `reference` (emdash PR "Record how WordPress writes references").
- [x] M1: key references compare exactly. M2 (part): lookups stop priming meta and term caches. M4: Parent's Match by
  starts at Import key.
- [x] Ruling 59 (M3): `role_not_allowed` also for `edit_users`, `create_users`, `delete_users` and any `manage_network*`;
  `capability_meta` for `<prefix>[<site>_]capabilities|user_level` at job creation (`SiteInterface::isCapabilityMeta`)
  and in `RecordWriter::write()` (spec D10a).

## Fix round 2 (re-review of #103, #104; Ruling 60)

- [x] Keys judged as stored (`FieldTarget::storedKey`, `metaKeyProblem`): `meta_key_backslash`; `capability_meta` also
  for registered destinations on users; the database compares exact keys only (spec D10a).
- [x] Roles that can run code are refused too (spec D10).
- [x] `parent_loop` in a dry run reads its earlier records' planned parents (`RecordRepository::parentChanges`,
  `JobRunner::plannedParents`, `RecordPlanner::decide(..., $parents)`; spec D14).

## Fix round 3 (re-review 2; Ruling 62)

- [x] User meta keys are plain ASCII (`FieldTarget::USER_KEY`, `meta_key_invalid`); the database backstop compares
  every site's keys under the column's collation (spec D10b).
- [x] Minors: `parentChanges()` pages two columns (m-a); declared destination keys judged at job creation (m-b); the
  backslash rule for every destination (m-c); `install_themes` refused (m-e); m-d and m-f documented.
