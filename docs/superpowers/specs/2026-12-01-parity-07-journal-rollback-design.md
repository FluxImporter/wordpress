# Parity slice 7 — run journal and rollback: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 10,
its 2026-12-01 hooks amendment (spec `2026-12-01-generic-gaps-design.md` item 5) and the Global Constraints; the site
page `emdash/guides/rollback.mdx` (fluximporter-site `main`); EmDash `engine/journal.ts`, `engine/rollback.ts`,
`engine/revert.ts`, `engine/rollback-values.ts`, `plugin/retention.ts` (`RETENTION_DAYS_DEFAULT` 30), the M5a spec
`2026-11-03-flux-import-m5a-journal-rollback-design.md`, and the design handoff `admin/Rollback.dc.html` (emdash
`9856622`). Carried here: the Jobs tab's stale-read focus (Task 9 round 3 re-review), record rows pruned with their
job (Task 9 review), and the admin lessons of the earlier reviews.
Predecessor: parity slice 6 (WordPress `ab88bb8`)

---

## 1. What this slice delivers

Every real import keeps a **journal**: before its first write to an entity, the importer stores what the entity held
(or that it did not exist yet). A **rollback** walks that journal backwards, newest first: it deletes the entities the
import created, gives back the values of the ones it updated, brings back the ones it removed (slice 8), and leaves
alone, and counts as **kept**, any entity changed since the import wrote it. A **dry rollback** decides every entity the
same way and writes nothing; its counts are the four tiles of `Rollback.dc.html`.

- Table `fluximporter_journal` (database version 12).
- `src/Jobs/`: `Journal` (the table and the write-ahead), `EntitySnapshot` (an entity's journalled values, their
  fingerprints, and putting them back), `Revert` (one journal row of a rollback), `Rollback` (`plan()`, `start()`),
  `RollbackPlan`, `Retention`.
- The runner journals every real import's writes, and steps rollback jobs as it steps imports.
- REST: `POST jobs/{id}/rollback`; job views gain `journal`, `rollbackOf`, `rolledBackBy` and, for a rollback, `plan`.
- Retention: finished jobs older than 30 days go, with their record rows and journal rows, from the scheduler's tick.
- Admin: the Jobs tab's **Roll back** action and the rollback dialog (check, summary, progress), rollback rows in the
  imports table with **Continue the rollback**, and the stale-read focus fix.

Out of this slice: the missing phase that trashes or unpublishes entities (slice 8, Task 11; it journals with this
slice's `remove` kind and fires `record_removed` itself), media (Task 12; it journals each attachment it creates with
`Journal::attachment()`), Retry failed records, the run log (Task 17).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| R1 | **Journal storage: a table of its own.** `fluximporter_journal`: `id` (auto-increment), `job_id`, `seq` (the record that first touched the entity), `row_key` (MD5 of the entity type and the record key, unique per job), `kind` (`create`, `update`, `remove`, `attachment`), `entity` (`post`, `user`, `term`, `attachment`), `object_id` (null until a create returns), `source_key`, `scope` (JSON: the meta keys and taxonomies journalled), `prior` (JSON snapshot, null for a create), `written` (JSON fingerprints of the entity as the job's last write left it), `created_at`, `updated_at`; keys `UNIQUE (job_id, row_key)`, `(job_id, id)` and `(entity, object_id)`. Task 9's `fluximporter_records` was the other candidate: a record row could have carried its entity's pre-image. It was not chosen because a record row is per record, not per entity (a feed that names one key twice has two rows and one pre-image), is rewritten whole on every `put()` (so every write would have to carry the pre-image again), and is read by the plan's pages, which have no use for megabytes of old post content. The journal keeps EmDash's shape (one row per job and entity, first touch wins, `seq` for order) and is pruned with the record rows (R13). | EmDash's `journal` collection; the brief's "check what the journal should build on". |
| R2 | **What is journalled.** An entity's **core fields**: a post's `post_title`, `post_content`, `post_excerpt`, `post_status`, `post_name`, `post_date`, `post_date_gmt`, `post_author`, `post_parent`, `menu_order`; a user's `user_email`, `user_nicename`, `display_name`, `first_name`, `last_name`, `description`, `user_url` and roles; a term's `name`, `slug`, `description`, `parent`. **Every meta key the template writes**: each `meta:` target, each `acf:` field's value and `_<field>` reference keys, and the importer's own `_flux_importer_key`, `_flux_importer_id` and `_flux_importer_fp`, each as the list of raw stored values (serialised as the database holds them, so a value comes back byte for byte, and a key that was absent is deleted again). **Terms**: the term ids of every taxonomy the template maps. A user's password (`user_pass`) is never read or journalled, and a rollback never sends one, so it never changes a password or sends a password-changed email; the email-changed notice is held back too. Prefixed destinations' fields (`<prefix>:<name>`) are not journalled: their storage is the destination's own (§4). | Brief acceptance; Task 9 ("`user_pass` is write-only"). |
| R3 | **Write-ahead.** For a real import, before a record's row is saved `writing`, `Journal::begin()` stores the entity's row: a `create` row with no object, or an `update` row with the snapshot. A row already there is kept when the job may have written the entity (an earlier record of this job did, it is a `create` row, or the record's row was `writing`); otherwise (an attempt that saved the row and then wrote nothing) its snapshot is taken again. After the write, and before `record_written` and the row turning final, `Journal::wrote()` stores the object id and the `after` fingerprints. A crash before `begin` leaves nothing changed; between `begin` and the write, a row whose entity still matches its `before` (R6); after the write and before `wrote()`, a `writing` record row that the resumed job repairs, which calls `wrote()`. Dry runs and rollbacks journal nothing. | EmDash's write-ahead put-if-absent and first touch wins. |
| R4 | **Size.** A row is at most `Journal::MAX_BYTES` (1 MiB, EmDash's `MAX_JOURNAL_BYTES`) of JSON. A record whose snapshot is larger fails before any write with `journal_too_large`. WordPress has no `journal: false` escape (§4). | EmDash. |
| R5 | **Fingerprints** (`EntitySnapshot::fingerprints()`) are one 16-character hash (`Fingerprints::of`) per part: `core.<field>`, `meta.<key>` (all but `_flux_importer_fp`, which a later unchanged run may refresh), `terms.<taxonomy>`, and for a created post `modified` (`post_modified_gmt`), so an editor's save of a post the import created is seen even when it touches nothing in scope. | EmDash compares `_rev`; WordPress keeps no revision of meta or terms. |
| R6 | **Kept: EmDash's semantics.** A row is **kept** when its entity changed since the import wrote it (`conflict`, `rollback_changed`: a part's fingerprint differs from `after`), another user holds the post's edit lock (`locked`), the write fails or a hook refuses it (`failed`), or a created user still authors posts (`conflict`, `rollback_has_content`). An entity that is gone, or that the import never wrote (no `after`, and it still matches `before`), is **gone** (`unchanged`, warning `nothing_to_roll_back`). A row without `after` whose entity no longer matches `before` is `conflict`: the stopped write may have landed, or someone edited it. A created entity whose create never returned its id is found by key: a post is moved to Trash (`rollback_trashed`), a user or term is kept (`rollback_changed`), since the import cannot show it made it. | EmDash `planOf`: kept = conflict + failed + locked, gone = unchanged. |
| R7 | **Rolling back** (`Revert`), per journal row, newest first (`id` descending; a slice 8 `remove` row is newer than every record's), then the run's attachments: a `create` row deletes the entity (`wp_delete_post(…, true)`, `wp_delete_user()`, `wp_delete_term()`) and fires `Hooks::RECORD_REMOVED`, `action` `delete`; an `update` row puts back its snapshot (meta, then terms, then the core fields in one `wp_update_post()`, `wp_update_user()` or `wp_update_term()`, with the post's text put back exactly through `wp_insert_post_data` as slice 6's kept text, so kses does not filter it again) and fires `Hooks::RECORD_WRITTEN`, `action` `restore`; a `remove` row takes the post out of Trash (`wp_untrash_post()`) and puts back its snapshot, firing `record_written` `restore` too. A former `future` status whose time has passed comes back as `draft` with the warning `rollback_schedule_passed`. A term no longer there is left out with `rollback_link_missing`. The context is `record_written`'s, with `job_id` the rollback job, `rollback_of` the import, and `changes` each part's value now and the value put back. | Brief and amendment. |
| R8 | **Created attachments** (`kind` `attachment`, `Journal::attachment()`, written by Task 12) are deleted at the end of the rollback, after every entity row, when nothing else uses them: no post's `_thumbnail_id` names them, and no post's content holds `wp-image-<id>` or their file. A post the rollback deletes does not count, and one it restores counts only if its restored values use the attachment, so the dry rollback counts the same. One in use is kept (`conflict`, `attachment_in_use`). | Brief acceptance; EmDash keeps media (it cannot see usage). |
| R9 | **Rollback jobs** are jobs (`kind` `rollback`): `source_kind` `rollback`, `source_ref` the import's id, the import's template id, revision and snapshot for display, `record_total` the journal's rows, `stats.undo` `{deleted, restored, recovered}`, `stats.phase` (`entities`, then `media`) and `cursor_offset` the last journal row done, `cursor_seq` the rows done. Each journal row gets a record row keyed by its journal `id`: `planned` (dry) or `writing` then `reverted`, `unchanged`, `conflict`, `locked` or `failed`, with `action` `delete`, `restore` or `recover`, the changes, errors and warnings. Counters gain `reverted`; a planned rollback row counts toward it. `JobRunner::step()` steps a rollback under the same lease, budget and shutdown release as an import, and a resumed `writing` row is finished: a delete whose entity is gone is done; a restore whose entity shows, part by part, either the import's `after` or the snapshot is finished (a restore is idempotent); anything else is `rollback_changed`. | EmDash `createRollback`, `rollbackPass`. |
| R10 | **Which imports** (`Rollback::refusal`, `invalid_transition` 409 with `reason`): a real `import` with a journal (`stats.journal`, set on every real import from this version), `completed`, `failed` or `cancelled`, with no live lease, not already rolled back, not being pruned. A dry run, a rollback, an unfinished import ("cancel it first") and an import from before this version are refused. A real rollback marks the import `stats.rolledBackBy` by compare-and-set on `version` after it creates the rollback job, and deletes that job if it loses; the import can then no longer be resumed. A rollback can be paused and resumed but not cancelled ("a half-done rollback can't be undone cleanly; continue it"). Rollbacks don't count as a template's unfinished job, so an unfinished rollback never blocks an import; an import that writes the same entities meanwhile only makes them kept. | EmDash `rollbackRefusal`. |
| R11 | **`Rollback::plan(int $jobId): RollbackPlan`** creates a dry rollback and steps it to its end; `Rollback::start(int $jobId): int` creates the real rollback job, which the caller steps. `RollbackPlan { int $toDelete; int $toRestore; int $toBringBack; int $kept; int $gone }`: the four tiles, plus the entities already gone ("N entries are already gone"). `RollbackPlan::ofJob()` reads it from a rollback job's counters and `undo`. | Brief interface; EmDash `planOf` (`gone`). |
| R12 | **Hooks** (amendment): `record_written` `restore` and `record_removed` `delete` as R7, after the change and before the row turns `reverted`; a listener that throws gives the row `hook_failed` and the rollback goes on. A trashed unconfirmed create fires `record_removed` `trash`. The rollback job ends with `job_finished`, `kind` `rollback`, once each time a run ends (Ruling 27). A dry rollback fires nothing. | Amendment. |
| R13 | **Retention** (`Retention::prune()`, `DAYS` 30, EmDash's `RETENTION_DAYS_DEFAULT`): from the scheduler's tick, at most hourly, finished jobs (`completed`, `failed`, `cancelled`) created more than 30 days ago go with their **record rows and journal rows**, rollback jobs first, a page of 20 jobs and at most 20,000 rows a run. A job with a live lease, or an import a rollback job still names, stays; once both have expired they go in the same run, so the rollback window is the retention period. The job is marked `stats.purging` by compare-and-set before any row goes; `Rollback` refuses a purging import, a running rollback whose import is gone or purging fails `rollback_original_gone`, and a purging job can't be resumed. Unfinished jobs are never pruned. | Brief; Task 9 review (record rows too); EmDash `purgeExpired`. |
| R14 | **Schedules.** A real rollback of a scheduled import pauses its schedule (`pause.reason` `rolled_back`, "an import it ran was rolled back") and clears the schedule's `lastImport` when it names the import, so the next run imports the feed again instead of skipping it as unchanged. | EmDash Ruling 32 and the guide's "Scheduled imports". |
| R15 | **Routes**, under `manage_options`: `POST jobs/{id}/rollback` (`dryRun` boolean, false by default): 201 with the rollback job; `job_not_found` 404, `invalid_transition` 409 with `reason`. A job view adds `journal`, `rollbackOf`, `rolledBackBy` and, on a rollback, `plan`. `GET jobs` lists imports and rollbacks; `?dryRun=1` lists import dry runs only (dry rollbacks are the dialog's). | EmDash `jobs/rollback`. |
| R16 | **The admin** (`Rollback.dc.html`): **Roll back** on an import that can be rolled back opens the dialog. It says "Checking what a rollback would change…" while it drives a dry rollback (Close and a disabled Roll back), then "A dry rollback found N entries. M will change.", the tiles to delete, to restore, to bring back and kept (zero counts hidden, "No changes" when every count is zero), "N entries are already gone.", the kept warning, and "Its schedule will be paused." for a scheduled import; **Keep the import** or **Roll back N entries** (a ref guard against a second submit, `aria-disabled`). Then "Rolling back {name}", a meter "8 of 13 entries" and each kind's progress, and "Rollback finished.". Errors are announced in an always-mounted alert region; the status region says the start and the end; focus stays in the dialog, which never remounts a skeleton, and returns to the row's name when it closes. The imports table shows a rollback as "Rollback of {name}" with **Continue the rollback** while it is unfinished, and a rolled-back import as "Rolled back". | Brief; Task 7-9 review lessons. |
| R17 | **Jobs tab focus fix.** `readExtra()` returns null, without throwing, when a read that failed was already superseded by a later one, so an older poll read's failure never clears the pending focus of a Load more that took over. | Task 9 round 3 re-review. |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Journal row | 1 MiB of JSON | `MAX_JOURNAL_BYTES` (1 MiB) |
| Rollback step | `StepBudget::seconds()` | `budgetMs` per batch, 3 rows on Workers |
| Retention | 30 days, from the hourly tick, 20 jobs and 20,000 rows a run | `RETENTION_DAYS_DEFAULT` 30, hourly, 150 storage calls a run |
| Rollbacks per import | 1 real; dry ones unlimited, cleared after an hour idle | 1 real |

## 4. Differences that remain

- WordPress has no `journal: false` job option: a record whose snapshot is over 1 MiB fails `journal_too_large`.
- "Edited since" compares fingerprints of the journalled parts (R5), not a revision. An editor's change to something the
  template doesn't write (a featured image, an unmapped meta key) doesn't keep an updated entity, and the rollback
  doesn't touch it either. A created post is kept for any save (`post_modified_gmt`). A post a cron run published from
  `future` reads as changed.
- After a rollback restores an entity, the journal row of the import before it gets the new `post_modified_gmt`
  when the entity is again as that import left it, so rolling back newest first chains (EmDash's link hand-over).
- Attachments the run created are deleted when nothing uses them (R8); EmDash keeps media. Terms a taxonomy mapping
  created stay, as in EmDash.
- Prefixed destinations' fields aren't journalled; ACF repeater and group sub-fields aren't either (only the field's
  own value and reference keys).
- A created user who authors posts is kept (`rollback_has_content`); EmDash has no users.
- Rollbacks don't block a template's imports (R10).
- Retention is a constant 30 days; EmDash's `retentionDays` setting has no WordPress screen yet.
- `RollbackPlan` has `gone` beside the brief's four counts.

## 5. Review focus

1. **Kept means kept:** `RollbackTest::test_keeps_entries_edited_since`.
2. **The dry rollback predicts the real one:** `RollbackTest::test_dry_rollback_counts_match_real_rollback`.
3. **A killed step:** `RollbackTest::test_rollback_resumes_after_killed_step`.
4. **Passwords:** a user rollback never touches `user_pass` (`RollbackTest::test_restores_meta_and_terms` covers users).
