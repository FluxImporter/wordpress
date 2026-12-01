# Parity slice 5 — templates as files, with revisions: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 8,
the Global Constraints, preflight F12 and F22; controller Ruling 23 (2026-12-01); `docs/shared/template-format.md` §1,
§5 and §6; the site page `emdash/guides/templates.mdx`; EmDash `plugin/templates.ts`, `plugin/template-files.ts`,
`plugin/template-errors.ts`, `plugin/routes.ts:1192-1296`, `plugin/schedules.ts:947-973`, `engine/remap.ts` and
`admin/home/templates/*` (emdash `f206d04`); the M6a design `docs/superpowers/specs/2026-11-16-flux-import-m6a-templates-design.md`
(emdash). The carries into Task 8: the size check on the update route (Task 4 review), a save moves the revision the
schedules pin (Task 7), and deleting a template a schedule uses follows EmDash (Task 7).
Predecessor: parity slice 4 (WordPress `219067d`)

---

## 1. What this slice delivers

A saved template can be **exported** as EmDash's template file, **imported** from one (made on EmDash or on
WordPress), **changed** and **deleted** at the revision the caller read. A template made on EmDash is saved in a
**remap** state until its target and field targets are chosen.

- REST (`flux-importer/v1`): `PATCH templates/{id}` and `DELETE templates/{id}` with `revision`;
  `GET templates/{id}/export`; `POST templates/import`. The list and the full view gain `needsRemap`, and the full view
  gains `remap` (what the re-map step asks).
- `TemplateFiles` (`src/Template/TemplateFiles.php`) holds the rules: the file shape, import, the remap state, update
  and delete. `Remap` (`src/Template/Remap.php`) is EmDash's `engine/remap.ts` turned round: what an imported
  template needs re-mapped on WordPress, and its answers applied.
- Database version 9 adds `needs_remap` to `fluximporter_templates`.
- Jobs and schedules refuse a template in the remap state (`template_needs_remap`, 409).
- Admin: the Templates tab gets its table (Template, Target, Revision, Last change), **Import a template**, and a menu
  per row with Export and Delete. A template in the remap state shows a **Needs re-mapping** badge.
- The shared fixture `templates/wordpress-posts-csv.json`: slice 1's round-trip template, exported here, pinned in the
  emdash repo with its import into EmDash.

Out of this slice: choosing the targets of a template in the remap state in the admin (Task 15's Map step; until then
the REST `remap` answers or a whole template do it), Rename and describe in the admin, the `owner` override of
import and its `owner_in_use` refusal (Task 11, with `rules.missing`).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| T1 | **The file** is EmDash's `TemplateFile` (`template-files.ts:26-34`), keys in its order: `format` `"fluximporter.template"`, `formatVersion` 1, `exportedAt` (the clock as `2026-12-01T12:00:00.000Z`), `generator` `{plugin: "flux-importer", version: FLUX_IMPORTER_VERSION}`, `name`, `description` (left out when empty, as EmDash leaves out a missing one), `template`. The template is exported **as stored**, not validated again, so a template in the remap state, or one that no longer validates, still exports (EmDash Ruling 11). `GET templates/{id}/export` answers `{filename, file}`; the filename is EmDash's `templateFilename`: `fluximporter-template-<slug>.json`, the slug `ValueConverters::slugify(name)` cut to 80 characters without a trailing hyphen, `template` when empty. The clock and the generator version are constructor arguments, so a test writes a file that never changes. | Brief; template-format §1 (the file is shared); the fixture is byte-stable (preflight F3). |
| T2 | **The file is read by its known keys only**, as EmDash's `importTemplate` reads it (`template-files.ts:162-218`), with the same checks in the same order and lower-case codes: not an object → `invalid_file` 400 "The file is not a Flux Importer template file"; another `format` → `invalid_file`; an integer `formatVersion` other than 1 → `unsupported_file_version` 400 naming the file's format and generator; any other `formatVersion` → `invalid_file`; no `template` → `invalid_file`; a `description` that isn't text of at most 2,000 characters (UTF-16 units) → `invalid_file`; no usable name, when the request gives none → `invalid_file` ("… give one with name"). A `name` in the request replaces the file's (`invalid_name` 400 when it breaks the name rule); `name_taken` 409 is checked last, after the template. Import always creates a template. | Brief: "using EmDash's names and error codes". |
| T3 | **What the re-map step asks** (`Remap::needs`), EmDash's `remapNeeds` turned round (template-format §6, "EmDash to WordPress"): `target` when the template has none, or when a file another platform wrote (`generator.plugin` other than `"flux-importer"`) names a post type or taxonomy this site lacks; then every field (reason `remap`). With a target kept, each field key of another platform's file that is not a WordPress target of the entity (`FieldTarget::parse`) is asked (`remap`): a template that went to EmDash and back keeps `target` but maps `title`. Each key of `taxonomies` that WordPress's rule refuses (`^[a-z0-9_-]{1,32}$`) is asked. `updateFields` is given as written, or null. Nothing to ask is null. The answer is EmDash's `RemapNeeds` with `target` (a boolean) where EmDash has `collection` and `locale`. A file this plugin wrote, with a target, asks only for taxonomy names: its fields are checked like a created template's. | Symmetry with EmDash, so one reading of §6 serves both platforms. |
| T4 | **The answers** (`remap`) are EmDash's `Remap` with `target` where EmDash has `collection` and `locale`: `target` (required, an object, checked with the template), `fields` (old key → new key, `null` to drop, or `{to, mapping}` to replace), `taxonomies` (old name → new name or `null`, optional), `updateFields` (1 to 200 names, optional). `Remap::apply` is EmDash's `applyRemap`: it sets `target`, renames, replaces or drops each field and taxonomy in order, and rewrites `rules.updateFields` with them (a renamed field takes its new key, a dropped one leaves, `taxonomies.<name>` follows its taxonomy, other entries stay). `collection`, `locale`, `slug`, `bylines`, `translationOf` and the other keys carry over. Its refusals are EmDash's: an answer for a key the template doesn't map, or an asked key left unanswered, is `validation_error` 400 with `problems`; two answers that land on one key are `invalid_template` 400 with the problem at `fields.<key>` or `taxonomies.<name>`; a rewrite that leaves no `updateFields` entry, without `remap.updateFields`, is `remap_update_fields` 400 ("Choose which fields to update: every entry of rules.updateFields was dropped"). An answer of the wrong shape is `validation_error` 400, as EmDash's route schema refuses it. The re-mapped template is then checked like any saved one (T7). | Ruling 23: "Use EmDash's codes for re-map problems". |
| T5 | **The remap state (WordPress only, Ruling 23).** EmDash's import is stateless: it refuses `409 REMAP_REQUIRED` and saves nothing until the answers come. WordPress keeps the template: an import that needs re-mapping and brings no answers is saved with `needs_remap = 1` and answered 201, with `needsRemap: true`, `remap` (T3's needs) and `check.problems` holding one problem per need (`target: …`, `fields.<key>: …`, `taxonomies.<name>: …`, code `remap`). What it saves must be a template apart from what is asked: every problem `validate()` finds, less those at an asked path (`target…`, `fields.<key>`, `taxonomies.<name>`), refuses the import (`invalid_template` 400), and so does the size cap (413). An import with `remap` answers saves a template out of the remap state, as EmDash does. A save (T7) with `remap` answers ends the state. A save with a whole template ends it only when the template asks nothing of the re-map step (T3's needs are null: a target the site has and WordPress field keys); one that validates but still has no target, or EmDash's keys, stays in the state (fix round 1). A save of only the name or description keeps it. `ImportResult` is `{id, needsRemap, problems, warnings, needs, row}`. | Brief and Ruling 23: the template waits for Task 15's Map step, which asks the questions; the admin needs no second set of target pickers. |
| T6 | **`template_needs_remap` (409, WordPress only).** Creating a job (`JobRunner::create`, so REST, the CLI and a schedule's launch) and creating or switching on a schedule (`SchedulesEndpoint::checkedTemplate`) refuse a template in the remap state: "Template <name> needs re-mapping: choose its target and where each field goes, then save it". A schedule never runs one: only an import makes a template in that state, and it is a new template. | Ruling 23. EmDash has no such state. |
| T7 | **Saving** (`PATCH templates/{id}`, `TemplateFiles::save`) is EmDash's `updateTemplate` (`templates.ts:355-391`): `revision` (a whole number, required: `invalid_options` 400 otherwise) and any of `name`, `description`, `template`, `remap` (`template` and `remap` together are `validation_error` 400). A given template is checked first (T10); then the row (`template_not_found` 404); then the revision: another one is **`template_changed` 409 with the current `revision` in the data**, "Template <id> is at revision <n>, not <m>; read it again" (EmDash `TEMPLATE_CHANGED`, `template-errors.ts:19-34`; the plan's `STALE_REVISION` was an error in the plan, Ruling 23); then a new name (`invalid_name` 400, `name_taken` 409) and the description (`invalid_description` 400). Without a new template the stored one is checked again like a new one (EmDash: "Without a new template, the stored one must still pass `templateForSave`"), size included, except in the remap state, where it is kept as it is but still held to the size cap. The write is a compare-and-set on `revision` and moves it on by one; a write that lands between the read and the write is `template_changed` with the new revision, or `template_not_found` if the row went. The answer is `{template, check}` with the site's problems and the job warnings, plus EmDash's warning for each schedule pinned to another revision: "Schedule <name> (<id>) runs revision <n>; update it to run this revision" (`schedules.ts:966-973`). Saving a template whose `source.filter` differs from the stored one, removing it included, clears the migration note's `filterRewriteNeeded` (P9: "until the user saves a filter"; fix round 1). | EmDash; the size check on update is Task 4's carry; the revision is what Task 7's schedules pin, so their "template is newer" note and their pause at launch see every save. |
| T8 | **Deleting** (`DELETE templates/{id}?revision=n`) is EmDash's `templates/delete` (`routes.ts:1259-1268`): a template a schedule uses is refused first, **`template_in_use` 409** with `scheduleIds` and "Template <name> is used by schedule(s) <names>; delete or change them first" (EmDash `inUse`, `schedules.ts:956-963`): nothing is paused. Then `template_not_found` 404, a missing `revision` (`invalid_options` 400), another revision (`template_changed` 409 with `revision`). The delete is a compare-and-delete on `revision`. The answer is `{deleted: true}`. | Task 7's carry: mirror EmDash, which refuses. |
| T9 | **Template version.** A template whose `version` is an integer other than 1 is `unsupported_template_version` 400, "This template has format version <n>; this version of Flux Importer reads version 1", before its other problems, on create, save and import (EmDash `assertTemplateVersion`, called by `templateForSave`). `TemplateFiles::forSave` is EmDash's `templateForSave`: the version, then `invalid_template` 400 with `problems`, then `template_too_large` 413. Create, save and import all use it. | EmDash; one rule for every route that saves. |
| T10 | **The routes** (all under `manage_options`): `GET templates`, `POST templates`, `POST templates/import` (`{file, name?, remap?}`, 201 `{template, check}`), `GET templates/{id}`, `PATCH templates/{id}`, `DELETE templates/{id}`, `GET templates/{id}/export`. EmDash's routes are JSON POSTs named `templates/<action>`; WordPress uses REST verbs on one resource, as slices 3 and 4 do. The views gain `needsRemap` (both) and `remap` (the full view: T3's needs while in the remap state, else null). | Slices 3-4's REST style; EmDash's names and codes. |
| T11 | **The admin.** The Templates tab (Templates.dc.html, EmDash `TemplatesTab.tsx`): **Import a template** above the list; a table with Template (name, description or "No description", and the **Needs re-mapping** badge with "It can't run until its target and fields are mapped to WordPress. For now, you can export or delete it." (fix round 1: until Task 15 there is nothing to choose with)), Target ("Posts · post", "Terms · category", "Users", or "No target yet"), Revision, Last change (UTC), and a menu per row with **Export** and **Delete**. Export downloads the file as `filename` (pretty JSON, as EmDash's `saveJson`). Import opens a dialog: the file (refused in the browser over 2 MiB or not JSON, EmDash's messages), an optional new name, Import; it says "Imported <name>." or "Imported <name>. It needs re-mapping before it runs."; refusals are shown in the dialog (`name_taken` focuses the name). Delete asks "Delete <name>?" and, when refused, stays open with why: `template_in_use` names the schedules, `template_changed` reads the list again. After an action the list reads again without its loading state, and focus returns to the row's menu or to Import a template, as on the Schedules tab. "Use" and Rename and describe wait for the wizard (Task 15). | Ruling 23; Task 14 left the tab's table to this slice. |
| T12 | **The fixture.** `TemplateRoundTripTest::test_wordpress_export_fixture_written` saves slice 1's round-trip template (the EmDash posts template with WordPress targets, `RoundTripTest::remap`) under the EmDash file's name and description, exports it with the clock at `2026-11-30T12:00:00.000Z` and the generator version `0.0.0-fixture` (the shared fixtures' fixed values), writes it to `tests/Fixtures/out/wordpress-posts-csv.json` (ignored by git), checks that it validates and imports again, and checks it equals `tests/Fixtures/shared/templates/wordpress-posts-csv.json`. The emdash PR "Add the WordPress-exported template fixture" adds that file through the fixture generator, with `wordpress-posts-csv.remap.json` (what EmDash's re-map step asks, the answers, the template EmDash saves) and an EmDash test that imports it through the re-map. It merges first; this repo syncs to its merge commit. | Brief Step 4; preflight F12 (the fixture needs an EmDash consumer and the WordPress test must assert). |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Template JSON | 262,144 bytes, on create, save (given or stored), import and the remap state | 262,144 bytes, on create, update and import |
| Template name | 1-100 UTF-16 units | 1-100 UTF-16 units (`length`), NFC |
| Description | 2,000 UTF-16 units | 2,000 UTF-16 units |
| Request body (create, import, save) | 2 MiB, else `template_too_large` 413 before decoding | 2 MiB (`TEMPLATE_BODY_MAX_BYTES`), else 413 `INVALID_PLUGIN_REQUEST` |
| File in the admin | 2 MiB before any request | 2 MiB |
| Export filename slug | 80 characters | 80 characters |
| `remap.updateFields` | 1-200 names | 1-200 names |

## 4. Differences that remain

- **The remap state** (T5) and its refusal `template_needs_remap` (T6) are WordPress's; EmDash refuses the import with
  `REMAP_REQUIRED` and saves nothing until the answers come.
- `target` takes the place of `collection` and `locale` in the needs and the answers (T3, T4); WordPress keeps
  `collection` and `locale` unchanged, as §5 says.
- No `owner` override on import, and no `owner_in_use` (Task 11 brings `rules.missing` and the owner checks).
- Routes are REST verbs on `templates/{id}`, not JSON POSTs per action (T10).
- WordPress names are checked as given; EmDash normalises them to NFC first (slice 1).
- Until Task 9, a job reads its template as it is now, not a copy made when the job started: a template saved or
  deleted while its job runs changes or ends that job. EmDash's jobs keep their copy.

## 5. Review focus

1. **A stale revision never writes.** Save and delete compare and set on `revision`; a write between the read and the
   write answers `template_changed` with the new revision: `TemplateFilesTest::test_stale_revision_refused`.
2. **The round trip.** An EmDash file imported, re-mapped and exported again keeps everything both platforms have;
   only the `fields` keys and `target` differ: `TemplateRoundTripTest::test_emdash_file_round_trips`.
3. **`rules.updateFields` follows the re-map**, and a re-map that would leave it empty asks instead of widening
   updates: `test_updateFields_rewritten_with_remap`.
4. **A template in the remap state never runs**, from a job or a schedule.
