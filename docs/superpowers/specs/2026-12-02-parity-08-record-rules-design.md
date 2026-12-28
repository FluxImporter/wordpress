# Parity slice 8 — record rules and missing entries: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 11,
its 2026-12-01 amendment (`record_removed` from the missing phase), the Global Constraints, and WordPress Rulings 35-37
(2026-12-02); `docs/shared/template-format.md` §1, §3 and §9 D3; the shared fixture `rules-cases.json` (emdash `b8988b1`);
the site pages `emdash/guides/record-rules.md` and `emdash/guides/missing-entries.md` (fluximporter-site `main`); EmDash
`engine/rules.ts`, `engine/owner.ts`, `engine/missing.ts`, `engine/batch.ts`, `engine/jobs.ts`, `plugin/schedules.ts`,
and the specs `2026-11-04-flux-import-m5b-record-rules-design.md` and `2026-11-12-flux-import-m5c-missing-entries-design.md`
(emdash `3532187`).
Predecessor: parity slice 7 (WordPress `ce08dea`)

---

## 1. What this slice delivers

The record rules a template carries take full effect, and a template can say what happens to the entries its import
created when a later feed no longer lists them.

- **`rules.mode`** keeps EmDash's skip (`unchanged`, a warning) with EmDash's messages.
- **`rules.updateFields`** narrows every update to the listed mappings.
- **`rules.protectEdited`** keeps each mapping an editor changed since the import last wrote it.
- **Owners.** A create stamps the template's owner; any record of another owner, or of none, removes a foreign stamp.
- **The missing phase.** After a completed first pass of an import whose template has `rules.missing`, the owner's
  posts whose keys no record had are counted against `maxPercent`, then moved to the Trash or unpublished, each one
  journalled so a rollback brings it back, and each one announced through `flux_importer/record_removed`.
- **Job option** `missing: false | { maxPercent }`.
- **Part 2** (stacked PR "Let a schedule remove missing entries", Ruling 37): a schedule's `missing` setting, its REST
  checks, the pauses `missing_refused` and `empty_feed`, the schedule dialog's select, and database version 13.

Out of this slice: the wizard's Options step (Task 15 owns the wizard, so `mode`, `updateFields`, `protectEdited`,
`owner` and `missing` are set through the template's JSON, REST and template files until then), paging and its
`partial_feed` refusal (Task 28), `minRecords` (Task 26), `onlyKey` and `reuseStaged` (Task 30), agent imports (Task 19).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| M1 | **Mode skips are EmDash's** (Ruling 35). In `create` mode an existing entity, and in `update` mode a missing one, gives the record `unchanged` (a dry run: `planned` with action `unchanged`) and the warning `exists` ("Skipped: the entry exists and the import only creates entries (mode create)") or `not_found` ("Skipped: no entry has this key and the import only updates entries (mode update)"), without a `field`. The record's own entity (its earlier row `writing`, or naming that entity) is never skipped by `create`. The brief's "`conflict`" contradicts EmDash, the guide and slice 6; its test names stay (`test_create_only_conflicts_on_existing`, `test_update_only_conflicts_on_missing`) and assert this. | `rules.ts` `modeSkip`, `EXISTS_MESSAGE`, `NOT_FOUND_MESSAGE`; `batch.ts:984-990`; `rules-cases.json` `modeSkip`. |
| M2 | **`updateFields`** (`Rules::narrow`): an update of an existing entity plans, compares, writes and fingerprints only the listed mapping names (a field target, `slug`, `taxonomies.<name>`); `publishAt` always stays, as EmDash keeps it. A create writes every mapping. The unlisted names keep their stored fingerprints and written state, so widening the list later compares them again. This removes slice 6's §4 difference ("read only for `user_pass`"). | `rules.ts` `narrowRecord`; `rules-cases.json` `narrowRecord`. |
| M3 | **Written state.** After every write the runner keeps, in the meta `_flux_importer_written`, the fingerprint (`Fingerprints::of`) of each written mapping's value **as the entity holds it**, read back the way `RecordPlanner` reads it for a comparison (the post's text after kses, the term paths, the meta value), plus, for a post, `@status` (`post_status`) and `@modified` (`post_modified_gmt`). A create keeps every mapping's; an update the changed ones, the others carried; a fingerprint refresh (stored value equal to the feed's) the refreshed ones. `_flux_importer_fp` keeps meaning "what the feed sent", as in slice 6. | EmDash keeps both in the link (`fields`, `writtenRev`); WordPress has no `_rev`, so the written state stands in for it (§4). |
| M4 | **`protectEdited`** (`Rules::edited`, `Rules::protect`), per mapping as EmDash's: a mapping whose written-state fingerprint is missing or differs from the fingerprint of what the entity holds now is edited; an edited mapping the plan would change is dropped from the plan with the warning `field_edited` ("Not updated: the value was changed outside the import since the import last wrote it"), `slug` first, then the record's order; the record's other changes are written, and an update left without changes is `unchanged`. A mapping with no written state counts as edited (EmDash's reading for a moved entry; WordPress has no revision to vouch for an unmoved one). Protection lifts once the feed's value equals the entity's again (the refresh keeps the new written state), or when a run without `protectEdited` writes it. *Amended 2026-12-28:* the plan reaches every mapping an editor changed, since the planner skips a mapping by its fingerprint only while the entity holds its written state; so an edit the feed didn't change is written over without `protectEdited`, and warned `field_edited` with it, as on EmDash. A mapping with no written state on a post nobody saved since the import's last write (its `post_modified_gmt` is still the written `@modified`, WordPress's stand-in for EmDash's `unmoved`) isn't edited: the import left it out then (a blank slug, an empty date) or the template gained it, so it is written and its state kept. *Fix round 2:* every stamp resets `@modified`, so a stamp marks such a name `!unconfirmed` (`Owner::UNCONFIRMED`, EmDash's `unconfirmed`) when the plan protected it, or when the post had been saved since the last write and this write didn't keep it; an unconfirmed name stays edited until a write or a refresh keeps its fingerprint. The missing phase reads `@modified`, not unconfirmed names, and keeps its own unpublish's `@status` and `@modified`, as EmDash keeps the rev. Users and terms keep no modified time, so there such a mapping still counts as edited. A change a plugin makes after the import's write counts as an edit too. *Fix round 3:* a name `current()` can't read back (`RecordPlanner::readable()` false: a prefixed destination, a user's `role`, a password, an ACF field without ACF, a key that no longer parses) is never guarded nor marked unconfirmed, since it reads as `null` and so could never hold its state and would warn forever: it is written when the feed's fingerprint moves (template-format.md §1). A mapped `post_status` isn't guarded while the missing phase's unpublish mark holds and the post is a draft: the record publishes it again, as M18 does an unmapped one. | `rules.ts` `editedMappings`, `protectPlan`, `FIELD_EDITED_MESSAGE`; `rules-cases.json` `editedMappings`, `protectPlan`. |
| M5 | **Owners** (`Owner`). The owner stays in `_flux_importer_id` (slice 1 S12, Ruling 36), stamped only as a new entity is inserted (no longer on every write). A create from a saved source also gets `_flux_importer_owner_source` (the source id). Every write keeps `_flux_importer_job` (the job id). A real run's record that reaches an entity stamped with another owner (its template's owner differs, or it has none) removes `_flux_importer_id` and `_flux_importer_owner_source`, whatever the record's outcome: written, unchanged, skipped by its mode, protected, or failed after its key was read (then the entity is looked up by key once). A dry run removes nothing. **Difference from EmDash's "no adoption":** the slice 1 migration gave the old importers' entries their template's owner on purpose, so a migrated template's missing phase covers them. | `owner.ts` `ownership`, `foreignStamp`; M5c Rulings 2, 21, 30; Ruling 36. |
| M6 | **`rules.missing` is for posts only.** A `user` or `term` target with `rules.missing` is a template problem at `rules` ("rules.missing applies only to a post target"). `rules.owner` stays valid for every target. `delete` stays invalid (D3: `rules.missing.action` is `trash` or `unpublish`, as template v1 has it), so `{"action": "delete"}` is refused by the schema at `rules.missing.action`. | `template-format.md` §3 (emdash #112), §9 D3; M5c "Delete: not offered". |
| M7 | **The job option `missing`** (`POST jobs`): `false` (the phase is off for this run) or `{ maxPercent }` (an integer 0-100, replacing the template's). It is `invalid_options` (400) on a template without `rules.missing`, or of any other shape. The resolved limit (`missingLimitOf`: `false`, else the option's, the template's, or 25) is kept on the job (`stats.missingLimit`) and carried from the dry run to its real run. | `jobs.ts` `missingLimitOf`; `rules-cases.json` `missingLimit`. |
| M8 | **When the phase runs** (`Missing::entry`): after a real or dry import's first pass completes (the reader reached the end), when `stats.missingLimit` is set and not `false`. It is skipped, with EmDash's job warning, when any first-pass record had no readable key ("Missing entries were not checked: <n> records had no readable key (or were skipped by the reader), so their entries may be in the feed"; `unkeyed` counts failed rows without a key, plus XLSX rows of unreadable cells the conversion skipped), or when no record had a key ("Missing entries were not checked: the import read no record with a key"). An empty source (a header-only CSV, a 0-byte JSON Lines file) is that second case, so nothing is removed. Rollbacks never run it. | `missing.ts` `enterMissing`; `rules-cases.json` `enterMissing`. |
| M9 | **The whole-feed seam** (`Missing::wholeFeed(array $job): ?string`): asked before the phase starts; a non-null answer skips the phase with that warning. It answers the job's `stats.partialFeed`, which nothing sets today, so null. Task 28 (paging) makes it answer for a paged template whose file wasn't fetched with that paging (EmDash `PARTIAL_FEED`; on WordPress `partial_feed`, refused at job creation as EmDash does); Task 26 (`minRecords`) fails such a job before the pass completes, so it never gets here; Task 30's `onlyKey` turns the phase off. | `template-format.md` §10 "A missing-entries phase never runs on a partial feed". |
| M10 | **Candidates.** Posts of the template's post type with `_flux_importer_id` = the owner, in any status but `auto-draft` and `inherit`, without the phase's mark `_flux_importer_missing`, and whose `_flux_importer_job` is not a later job than this one, paged by id, 100 at a time. A candidate whose key a first-pass row of this job has (any status, a failed record with its key included; a filtered record is not) is **seen**. | M5c "Candidates", Rulings 4, 11, 24. |
| M11 | **Count, then act** (`stats.missing` `{stage, fromSeq, cursor, owned, found, rows, removed, verdict}`, saved after each page). The count stage tallies `owned` (candidates) and `found` (unseen candidates whose post exists outside the Trash). A candidate stamped from another saved source than the job's (`_flux_importer_owner_source`) stops it at once: `refused`, "Missing entries were left alone: owner <owner> also has entries created from another saved source (<id>); give each feed its own owner". Then the threshold, EmDash's: `found × 100 > maxPercent × base`, `base` = `owned` less the job's creates on a real run, `owned` on a dry run; `found` 0 is `act` with nothing to do. Over it a real run is `refused` with "Missing entries were left alone: <found> of the <base> entries owner <owner> created before this import are not in the feed (<p>%), more than the limit of <maxPercent>%. Check the feed, then import it again with the job option missing: { maxPercent: <p> } to apply it (with force: true for an unchanged URL source)." (`p` rounded up) and completes with nothing changed and nothing fired; a dry run gets the "…, so a real run would leave them alone. …" form and still plans the rows. | `missing.ts` `countStage`, `finishCount`; `rules-cases.json` `count`. |
| M12 | **Verdicts** (act stage, in this order): gone (no post, or in the Trash without the mark) `unchanged` `missing_gone`, not counted in `found`; edited (any written-state fingerprint, `@status` or `@modified` differs, or no written state) `unchanged` `missing_edited`, whatever `protectEdited` says; `future` or `pending` `unchanged` `missing_pending`; `unpublish` of a post that isn't `publish` `unchanged` `missing_not_live`; once `removed` reaches `found`, `unchanged` `missing_over_count`; another user's edit lock `locked` `locked`. EmDash's messages. `missing_has_translations` never applies (WordPress has no translations). | `missing.ts` `MISSING_MESSAGES`; M5c "Verdicts", Rulings 8, 9, 20. |
| M13 | **Acting** (real run): `Journal::begin()` with kind `remove` (the snapshot holds `post_status` and `post_name`), the row `writing` with its action, then `wp_trash_post()` or a status change to `draft` (`wp_update_post()` sending only `ID` and `post_status`, with the text kept as slice 6's update keeps it), then the mark `_flux_importer_missing` `{jobId, action, at}`, `Journal::wrote()`, `flux_importer/record_removed` (`trash` or `unpublish`; `delete` when `wp_trash_post()` deleted the post for good), and the row `removed`. A refused call (`pre_trash_post`, a failed update) is `failed` `missing_blocked` ("Not changed: a plugin refused: <message>"). A dry run plans `planned` rows with action `trash` or `unpublish` and the change `{field: "status", before: <status>, after: "trashed" \| "draft"}`. | M5c "Act stage"; the 2026-12-01 amendment; Rulings 30, 33. |
| M14 | **Trash turned off.** With `EMPTY_TRASH_DAYS` 0, `wp_trash_post()` deletes for good, which can't be rolled back (D3's reason). A `trash` phase is then refused before the count: `refused`, "Missing entries were left alone: the site's Trash is turned off (EMPTY_TRASH_DAYS is 0), so moving them to the Trash would delete them for good". A post `wp_trash_post()` still deletes (a plugin's filter) fires `record_removed` `delete` with the row's warning `missing_deleted`. | Task 10 report, Ruling 33. |
| M15 | **Rows and counters.** The phase's rows follow the import's (`seq` from `fromSeq`, the first-pass record count). `removed` is a new row status and a new counter; a planned row with action `trash` or `unpublish` counts `removed`. Left-alone rows count `unchanged`, locked `locked`, refused `failed`. The job view gains `missing` (the phase's state). | M5c "Rows and counters", Ruling 17. |
| M16 | **Resuming.** Each act decision saves its row, then the job's `stats.missing` with `cursor` (the last post decided) and `rows`. A step killed between them finds the row at the next `seq`: a final row naming the candidate is counted; a `writing` one is finished when the post shows its action (in the Trash, or `draft`) and decided again otherwise. The count stage saves its tallies with its cursor, so a killed page is counted again, once. | M5c "Crash repair", simplified: a WordPress step holds the job's lease. |
| M17 | **Rollback** needs nothing new: a `remove` journal row is slice 7's `recover` (untrash, then the snapshot's status and slug back, `record_written` `restore`), counted "to bring back". | Slice 7 R7. |
| M18 | **Keys that come back.** A record whose key finds no active post, but a post in the Trash carrying the mark with action `trash`, is `conflict` `missing_trashed` ("Not imported: the import moved this entry to Trash because it was missing from an earlier feed (job <id>); restore it from Trash, or roll that job back, then retry"), in a dry run too; the lookup runs only when the normal one misses. A post carrying the mark with action `unpublish` that is still a draft is republished (`wp_publish_post()`, so no kses) by a run with `publish` on, as an update with the change `post_status: draft → publish`. Any write removes the mark. | `batch.ts` `trashedByImport`, `MISSING_TRASHED_MESSAGE`; M5c Ruling 15. |
| M19 | **Part 2: schedules** (Ruling 37). A schedule of a template with `rules.missing` must set `missing`: `false`, `"template"` or `{ maxPercent }` no higher than the template's; without it `missing_required` (400, "The template removes missing entries (rules.missing); set missing to false, \"template\" or { maxPercent }"), above it `invalid_options`; a template without `rules.missing` refuses any `missing` (`invalid_options`). Each launch passes it as the job option. A scheduled job that read no record pauses the schedule `empty_feed`; one whose phase was refused pauses it `missing_refused`. Database version 13 adds `fluximporter_schedules.missing`, and the records key `(job_id, source_key(191))` the seen query uses. The dialog gets "Entries missing from the feed": As the template sets, Off, A lower threshold; it reads each template's rule from the template list, which now shows `missing` (`{ action, maxPercent }` or null). An update checks the setting against the template the schedule will run (a move, or Active taking up a newer revision) and whenever `missing` is sent. | `schedules.ts:55`, `checkMissing` `:626-650`, `runVerdict` `:525-542`; `missing-entries.md` "On a schedule". |

## 3. Interfaces

```php
final class Rules {
    public const EXISTS_MESSAGE, NOT_FOUND_MESSAGE, FIELD_EDITED_MESSAGE;
    public const MAX_PERCENT_DEFAULT = 25;
    /** @return array{code: string, message: string}|null */
    public static function modeSkip(string $mode, int|string|null $entity, ?string $priorStatus, int|string|null $priorEntity): ?array;
    /** @param list<string> $names @param list<string>|null $listed @return list<string> */
    public static function narrow(array $names, ?array $listed): array;
    /** @return list<string> */ public static function edited(array $names, ?array $stored, array $current): array;
    public static function sameFields(?array $a, array $b): bool;
    /** @return array{plan: array{action: string, changes: list<array>}, protected: list<string>, warnings: list<array>} */
    public static function protect(array $plan, array $names, array $guarded): array;
    /** @return array{maxPercent: int}|false|null */ public static function missingLimit(?array $rule, mixed $option): array|false|null;
}
final class Owner { META_SOURCE, META_JOB, META_WRITTEN, META_MISSING; drop(), stamp(), written(), mark(), setMark() }
final class Missing {
    /** @return array{enter: bool, warning: ?string} */
    public static function entry(array|false|null $limit, int $unkeyed, array $counters): array;
    public static function threshold(int $found, int $owned, int $created, bool $dryRun, int $maxPercent, string $owner): array;
    public static function wholeFeed(array $job): ?string;                   // the seam (M9)
    /** Steps the count and act stages within the budget; `$save` keeps `stats.missing` and the counters. */
    public function run(array $job, Template $t, array $m, array $counters, ImportBudget $budget, Closure $save): array;
}
```

## 4. Errors and warnings

| Code | Where | Status |
| --- | --- | --- |
| `exists`, `not_found` | record warning (mode skip) | `unchanged` |
| `field_edited` | record warning (`protectEdited`) | the record goes on |
| `missing_trashed` | record error | `conflict` |
| `missing_gone`, `missing_edited`, `missing_pending`, `missing_not_live`, `missing_over_count` | missing row warning | `unchanged` |
| `locked` | missing row error | `locked` |
| `missing_blocked` | missing row error | `failed` |
| `missing_deleted` | missing row warning | `removed` |
| `invalid_options` | `POST jobs` `missing`; schedule `missing` | 400 |
| `missing_required` | schedule without `missing` (part 2) | 400 |

## 5. Differences from EmDash that remain

- **Edited since** is decided by the written state's fingerprints (M3), not by `_rev`: an editor's change to a field the
  template doesn't map is seen only through a post's `@modified`, and for protection not at all (EmDash's `_rev` moves
  for any field). A `future` post that WordPress's cron published reads as edited (its `@status` moved), so the phase
  leaves it, which fails safe.
- **Verdict order** follows EmDash (edited before pending), and a status an editor set counts as an edit, so a post an
  editor made `pending` is `missing_edited`; `missing_pending` is for a `future` post the import itself scheduled.
- **No adoption** differs (M5): migrated importers' entries are owned. An owned post with no written state (written
  before this slice, or a migrated entry no feed has listed since) is left alone as `missing_edited`.
- **Users and terms** have no missing phase (M6).
- **The act stage's crash repair** is the lease's simpler form (M16); EmDash recounts rows written after a lost batch.
- **A refused real run** still completes, as EmDash's does; WordPress keeps no `Job.missing` outside `stats`.
- **`missing_trashed`** is found by the mark on the trashed post itself; EmDash reads it from the link row.
- **`delete`** never happens by choice (M14); it can only come from a plugin that empties the Trash early.

## 6. Review focus

1. **An empty source never empties the site** (Review Focus 5): `MissingTest::test_empty_source_refuses_missing_phase`.
2. **An unchanged feed from a schedule writes nothing** (Review Focus 1): `MissingTest::test_scheduled_run_writes_nothing_on_unchanged_feed`.
3. **Kept means kept:** an edited or locked post, or one of another owner, is never trashed or unpublished.
4. **Rollback brings back what the phase removed:** `MissingTest::test_trash_and_unpublish`.
