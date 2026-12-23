# Parity slice 15 — child records Implementation Plan

Status: implemented
Spec authority: `docs/superpowers/specs/2026-12-23-parity-15-child-records-design.md`; WordPress track plan Task 34;
`template-format.md` §13 and `children-cases.json` at emdash `7306e2b` (PR #181), with the Task 41 review's C1, I1, I2
and I3.
Predecessor: the add-on presets (WordPress `36bc857`)

> **For agentic workers:** Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** The free plugin imports nested records as posts of their own, linked to their parent, fingerprinted,
journaled, rolled back and removed per child, as EmDash does, and the wizard maps and previews them.

**Architecture:** A child map becomes a `Template` of its own (`Template::child`). `JobRunner` writes a parent's
children right after the parent, at seqs in the parent's slot; `Missing` cascades a removed parent to its children;
`ChildMissing` removes the children that left their parents. The wizard's `ChildRecords` section edits `children`.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, `@wordpress/env`, React with
`@wordpress/components`, Jest.

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- The shared fixtures pass unchanged, synced with `bin/sync-shared-fixtures.sh 7306e2b…`; re-pin to main when #181
  merges.
- Children are free core: no licence check.
- No `__experimental` components; admin copy translatable with plural forms.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. A free wp-env port pair, stopped afterwards.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp`.

## Numbered decisions

The spec's §3 decisions 1-12 are binding. In short:

1. A child is a template of its own, without the source filter (C1) and without an owner.
2. Row seqs in slots of 1,024: `record × 1024`, children `+ i + 1`.
3. `Journal::next()` orders by `seq DESC, id DESC`.
4. The missing phase decides a parent before its children (I1), in blocks of `slots²`, and resumes a cut cascade.
5. The cascade takes the milder action.
6. `ChildMissing` counts, then acts, per removing map, bounded by the budget (I2); only unseen children that still
   exist are candidates (I3).
7. Child keys are unique per map in a job; moved children warn.
8. A dry run plans a new parent's link as its key.
9. Child counters count apart.
10. WordPress-only template problems.
11. Database version 21.
12. Map's Child records section and Preview's child rows.

## Tasks

### Task 1: Fixtures and failing tests

- [x] Sync the shared fixtures from #181 (now `7306e2b`), which carries the presets too.
- [x] `tests/Support/ChildCases.php`: translate the fixture's collections to post types and its fields to WordPress
  targets.
- [x] `tests/Unit/Template/ChildCasesTest.php::test_children_case` (arrays, keys, template problems).
- [x] `tests/WordPress/Jobs/ChildCasesTest.php::test_children_case` (runs, refusals, locks, rollbacks).
- [x] `tests/WordPress/Jobs/ChildRecordsTest.php`: `test_children_written_as_posts_linked_to_parent`,
  `test_changed_child_updates_only_that_child`, `test_child_leaving_feed_trashed_scoped_to_parent`,
  `test_rollback_restores_children`, `test_more_than_1000_children_fails_record`, `test_child_hooks_carry_parent_id`,
  plus C1, I1, the rollback order and I3.

### Task 2: Template, engine and validator

- [x] `Template::children/child/childMap/parentField`; `CompiledExpression` bindings and `readsParent`.
- [x] `TemplateEngine::children()` with the fixture's messages; `$parent` bound in child expressions.
- [x] `TemplateValidator`: the `children` schema, `$parent` outside a child map, WordPress-only problems, `checkSite`
  of each map; `Problem`'s `alwaysPrefixed`.

### Task 3: Storage

- [x] Migration 21: record and journal columns, the `job_seq` index; `FLUX_IMPORTER_DB_VERSION = 21`.
- [x] `RecordRow`, `RecordRepository`, `Journal`, `Owner`, `EntitySnapshot` and `JobCounters` carry children.

### Task 4: Writing children

- [x] `JobRunner`: slots, `children()` after a parent that wrote, `decide()` with the parent link, repeated keys and
  moves, the budget checked between children and the cursor resumable mid-parent.
- [x] Hooks carry `parent_id`; `docs/hooks.md`.

### Task 5: Removing children

- [x] `Missing`: block seqs, the parent first, the cascade with the milder action, saved per child and repaired.
- [x] `ChildMissing`: the count and act stages, the keyless and empty-map warnings, the threshold, `missing_refused`.
- [x] `RunVerdict`, `LogCsv`, `Notifier`, `SummaryMessage`: refusals, record numbers and child counts.

### Task 6: Screens

- [x] `wizard/map/children.js` and `ChildRecords.jsx`; `childrenChanged` in `state.js`; three lines in `MapStep.jsx`.
- [x] `Plan.jsx`: child tiles, child rows under their parent, record numbers in slots; `RecordCounts` child counts;
  the job view's `childSlots`.
- [x] Jest tests.

### Task 7: Verify and open the PR

- [x] Run the Definition of done; `vendor/bin/phpunit --filter 'Child'` and `npm run test:wp -- --filter 'Child'`.
- [x] Rebase on `origin/main`, open "Parity slice 15: child records" with the acceptance list as its checklist.

### Task 8: Fix round 1

- [x] I1: `Revert::builtOn()` leaves out child posts the rollback removed or plans to remove;
  `test_rollback_removes_parent_linked_by_post_parent`.
- [x] I2: `rollback_parent_removed` on a kept child's row; `test_kept_child_says_its_parent_is_removed`.
- [x] I3: the link lookup meta key and its sync hooks; the act stage's budget check per parent;
  `test_child_links_are_found_through_the_meta_key_index` (100,000 links, `EXPLAIN`),
  `test_child_step_checks_the_budget_after_each_parent`.
- [x] Crash repair: `test_cascade_resumes_after_a_step_that_died_without_saving`.
- [x] Minors 2-10; re-pin to `7306e2b`.
