# New import wizard: design

**Status:** approved (WordPress track, Task 15)
**Date:** 2026-12-07
**Branch:** `new-import-wizard`
**Depends on:** slices 1, 3, 5, 6, 7, 8, 9 and 10, Task 14 (Imports home); `main` at `38b3c66`
**Spec authority:** the WordPress track plan's Task 15; `docs/shared/template-format.md` §2-§4 and §6 in the emdash
repo; the design handoff `admin/Wizard.dc.html`, `StepSource`, `StepMap`, `StepPreview`, `StepRun` and `Copy.dc.html`;
EmDash's wizard (`packages/emdash/src/admin/wizard/**`) and the site guide `emdash/guides/wizard.mdx` for behaviour.

## 1. What this is

`admin.php?page=flux-importer&view=new` is the **New import wizard**: Source, Map, Preview, Run. It is the only place
in the admin that builds an import. Until now imports ran from WP-CLI and REST (plan P3), and the Imports home hid
New import. The home's New import, the Templates tab's Use and its "Needs re-mapping" badge now open it.

The wizard's state is a template plus a source reference (`state.js`):

```js
{ step, template, source, dryRunJobId, base, sample, remap, save, meta, suggestion, generation, dirty, runJobId }
```

- `template` is the draft in the shared template format (WordPress keys: `target`, `fields` keyed by field targets),
  edited in place by Source (its `source` block) and Map (everything else). What Preview runs is exactly this object.
- `source` is `{ kind: 'upload' | 'saved', id, label, bytes?, delimiter? }`: an upload's file id or a saved source's
  id. The dry run reads it; the real run reads the dry run's copy (`jobs/{id}/start`).
- `dryRunJobId` is the dry run Preview made, or null. **Any change to `template`, `source` or the save choice after
  Preview discards it** (EmDash: "Any change after Preview discards the dry run"); `generation` counts those changes
  and a dry run started under an older one is dropped.
- `base` is the saved template the draft started from (`{id, name, revision, template}`), or null.

## 2. Look and feel

Native wp-admin (plan P12, `assets/admin/js/imports/ui/COMPONENTS.md`, which gains the wizard's rows):

```
[mark] New import                                   [Cancel]   ← h1 + tertiary link back to the Imports home
 (1) Source ─ (2) Map ─ (3) Preview ─ (4) Run                  ← ol.flux-wizard-steps, a button per reached step
 Source                                     [Back] [Next: Map]  ← h2 (focused on step change) + summary + buttons
 Choose a file, a URL or a saved source.
 (the step)
```

- The step bar is an `<ol>`; the current step has `aria-current="step"`; a step reached earlier is a button, one not
  reached yet is plain text. On a narrow screen only the current step's label shows; the others show their number.
- Next names the next step ("Next: Map", "Next: Preview") and on Preview reads "Run import" (Copy.dc.html). When
  something blocks it, it is disabled and the reason shows beside it ("Choose the data to import").
- Run's exit reads "See all imports"; every other step's reads "Cancel". A dirty draft asks the browser before the
  page unloads.

## 3. Source

Three tabs (`TabPanel`): **Upload a file**, **From a URL**, **Saved source**. Below them, once data is in: **How to read
it**, the **Sample**, and **Start from a template · optional**.

- **Upload a file.** "Choose a file" (then "Choose another file") opens the picker. CSV, JSON, JSON Lines (`.jsonl`,
  `.ndjson`), XML and XLSX; any other extension, or a file over the upload limit (`wp_max_upload_size()`, sent to the
  page), is refused before anything is uploaded. `POST files` now accepts `.xlsx`, `.jsonl` and `.ndjson` (carry from
  slice 2: XLSX jobs were CLI-only).
- **From a URL.** Address, Name (prefilled from the host and path), Credential (the saved credentials, or None),
  then Fetch: `POST sources` then `POST sources/{id}/fetch` until `done`. A name already taken by a source with the
  same address offers "Use the saved source"; with another address, "Choose another name".
- **Saved source.** The URL sources, each with its address, marked "Last fetch failed" or "Never fetched". Use fetches
  it again now, then reads it.
- **How to read it.** Format (detected from the extension or the address, else CSV with a note); Delimiter for CSV
  (a source setting, plan P13: a saved source keeps it, `PATCH sources/{id}` on each change and on `POST sources`
  when it is already chosen, so its scheduled runs read the file the same way); Records path for JSON; **Records path (XPath)** for XML, which takes element names from
  the root and accepts the XPath form `/feed/item` (stored as `feed/item`, the reader's form; any other XPath is refused
  with "Use element names from the root, such as /feed/item."), a WordPress-only option the spec exempts; Sheet and
  Header row for XLSX; Row filter (JSONata, `source.filter`). Each change reads the sample again.
- **Sample.** `POST sample` (new, §7) reads up to 20 records with the draft's `source` block; the table lists each key,
  what its values look like (Text, Number, Date) and its first five values, up to 200 keys.
- **Start from a template.** A select of the saved templates and Load template. Loading fills Map from the template
  and its `source` block, re-reads the sample, and goes to Preview, unless the template needs re-mapping (§4.4), which
  goes to Map. `?template=<id>` preselects it.

Next is blocked by: no data ("Choose the data to import"), no record ("Choose data with at least one record"), a
sample still loading, or a sample that failed.

Dropped from the old wizard (slice 1 removed its screens): the API source with headers (a URL source with a credential
replaces it), the filter-rules editor (the Row filter is JSONata; migrated importers carry their notes), the content
template editor (`portableText`, `blocks` and expressions replace it) and per-field transforms (mapping types and
expressions replace them). Paste is not offered (the brief names upload, URL and saved source). Records-path
auto-detection without AI (`detect-record-path`) is not offered either: JSON and XML take the path typed, or the one
Detect with AI proposes on Map (EmDash has none). Run has no Download log: there is no log route; the record list
stays in Jobs.

## 4. Map

### 4.1 Target, at the top

**Import as**: one select of every public post type ("Posts", "Pages", …), Users, and every public taxonomy ("Terms:
Categories", …), written to `template.target`. Changing it clears the field rows that the new entity can't write.
**Detect with AI** (shown when a provider is set up) asks `ai/detect-setup` with the sample records and proposes the
target, the key and, for JSON and XML, the records path; the proposal is applied, and the status line says so.

### 4.2 The fields table

A `wp-list-table`: Field, Value from, Type. Rows, top to bottom:

- **Key** (required): `template.key`. **Slug**: `template.slug`.
- The entity's core fields (template-format.md §3): posts `post_title`, `post_content`, `post_excerpt`, `post_status`,
  `post_date`, `post_author`, `post_parent`, `menu_order`, `post_thumbnail`; users `user_login` (required),
  `user_email` (required), `user_pass`, `display_name`, `first_name`, `last_name`, `description`, `user_url`, `role`;
  terms `name` (required), `description`, `parent`.
- One row per taxonomy of the post type (`template.taxonomies`).
- Custom rows: **Add a custom field** adds `meta:<key>`, `acf:<field>` (when ACF is active) or a registered
  destination's `<prefix>:<name>`.

"Value from" is a select of the sample's keys plus "Expression…", which opens a JSONata input. Selecting a row opens
**Details** beside the table (below it on a narrow screen): the value source, **Mapping type** (only the types that can
write the field), each type's settings, and **Sample values** of the chosen key. A mapped `user_pass` shows "[set]"
in place of its values (carry from slice 8, Ruling 28): the wizard never shows a password.

**The "Content" target picker** (`post_content`, posts only): "From a source key", "From an expression", or **A block
layout** (carry from slice 10): a select of `GET layouts?limit=100&cursor=` (synced and registered patterns, "Load
more" while `hasMore`), written as `{ type: 'blocks', layout: { pattern } }`. The chosen layout lists its placeholders,
and its warnings: placeholders in an unsupported context, partial links and images, and nested patterns.

Keys are chosen with selects, not by drag and drop: native controls, keyboard-operable as they are. The handoff's
three panes become the table (keys and fields together) and Details.

### 4.3 Suggestions

When Map opens with nothing mapped, it fills the rows by **name matching** (a key whose normalised name matches a
field's name or label, and `id`, `sku`, `uuid` or `key` for Key), then, when a provider is set up, asks
`ai/suggest-mappings` and lays its answer over the names (`meta_<k>` becomes `meta:<k>`, `tax_<t>` the taxonomy row,
`unique_fields[0]` the Key, `title_source` the title). The status line says "Suggestions by name matching", "Suggestions
by AI (OpenAI-compatible)" or "Suggestions by name matching · AI unavailable"; each suggested row has a badge ("AI",
"Name", "Template"). **Ask again** asks once more, and asks first ("Keep my choices" / "Replace them") when rows were
mapped by hand.

### 4.4 Re-mapping (Ruling 23)

A saved template with `needsRemap` (one imported from EmDash, slice 5) opens in Map with **Fields to re-map**: one
row per `remap.fields` entry ("title · text"), each with a select of this entity's field targets or "Leave it out",
and the target select when `remap.target` is true. Then **Import as** is asked first, inside Fields to re-map, with
nothing chosen (the other platform's target means nothing here; the top Import as select waits until it is answered),
and the field rows follow it. Next stays blocked ("Choose what each record becomes") until the target and every row
are answered. An answer moved to another field leaves the row it filled when the table changed that row since, and a
new target asks again the answers it can't write.
Next then saves the template (`PATCH templates/{id}` with the full template and the revision read), which clears
`needs_remap` on the server once every field has a WordPress target. Until then jobs and schedules keep refusing it
with `template_needs_remap` (409). The Templates tab's badge links here: "Re-map it in the wizard".

### 4.5 Options

Below the table (the four steps keep no Options step of their own):

- **Records**: Create and update / Create only / Update only (`rules.mode`); **Never overwrite fields edited in the
  admin** (`rules.protectEdited`).
- **Status** (posts): Publish / Draft (the job's `publish`). A template whose `publishAt` is set shows "As the saved
  template sets it" and keeps it.
- **Missing from the feed**: Leave them / Unpublish them / Move them to the trash, with **Stop the run if more than
  this share is missing (%)** (25). Saved templates only: disabled with "Saved templates only: a one-off run has
  nothing to find missing" until Save as template is ticked.
- **Save as template** and **Template name**; started from a template and changed: **Changes to the template**: Run
  with these changes without saving them / Save the changes to {name} / Save as a new template.
- `rules.owner` is derived from the template name (EmDash's `deriveOwner`), else `wizard-<post type|users|taxonomy>`.

### 4.6 What blocks Next

No target; no Key; a required field without a value; a `portableText` mapping without a format; a `blocks` mapping
without a layout; no field mapped; an unanswered re-map row; a template name that is empty or taken; suggestions still
loading.

## 5. Preview

On entering Preview, the wizard saves the template when the save choice says so (§6), then creates the dry run
(`POST jobs` with `dryRun: true`, `origin: 'wizard'`, the source, `publish`, and `templateId` or the inline
`template`), and steps it to its end (`jobs/{id}/run`, `stepToEnd`). It shows "Checking every record. Nothing is
written yet." with the read count, then "Dry run of 10 records. Nothing is written yet." (Copy.dc.html), **What the
import would do** (counts, zero hidden, all zero "No changes"), how entries will go live ("Entries will be
published." / "Entries will be saved as drafts.", with "Change in Map"), and the record plan with **Show records**
(All, Will change, Failed, Filtered out) and Load more. The plan body is the Jobs tab's `PlanDialog` body, moved to
`ui/Plan.jsx` and shared by both.

`post_content` shows as readable text in the plan (carry from slice 10): block comments and tags are removed and
entities decoded before the value is cut to 120 characters, so a block layout reads "Lamp 12 Buy" and not
`<!-- wp:heading -->…`.

A dry run that stopped says so ("The dry run failed after 3 records. Nothing is written.", paused, cancelled), never
"No changes", and offers **Try again** (EmDash): a failed or paused one is resumed (`jobs/{id}/resume`) and stepped
again, a cancelled one is replaced by a new dry run of the same draft. A dry run the draft drops while it still checks
is cancelled, so it does not wait in Jobs.

Two one-off dry runs of the same feed may run at once (two tabs, or a double click; Ruling 45): nothing stops the
second. Dry runs write nothing, so the only cost is a duplicate fetch of the source, and a lock on the template body
would also block legitimate parallel tries.

**Run import** is disabled until the dry run finished with at least one record ("Wait for the dry run to finish",
"Nothing to import: the source has no records the import can read."). **Back to Map** keeps the mapping. A refusal of
the dry run (an invalid template, `template_needs_remap`, `source_error`) shows its message and stays on Preview.

## 6. Saving the template

EmDash saves on Run. WordPress saves before the dry run, because its real run is the dry run's job started
(`jobs/{id}/start`), which keeps the dry run's template id: a template saved after the dry run would not own the run,
its missing entries or its rollback.

- Save as template (new): `POST templates` `{name, template}` before the dry run; the draft's `base` becomes the saved
  template, so the dry run runs it by id. `name_taken` (409) returns to Map with the name marked.
- Save the changes to {name}: `PATCH templates/{id}` `{revision, template}`; `template_changed` (409) says the template
  changed elsewhere and offers to save as a new template.
- No save, or a base unchanged: the dry run runs the inline template, or the base by id.

## 7. Server changes

- **`POST sample`** (new, `SampleEndpoint`): `{fileId | sourceId, source, delimiter?, n?}` (n 1-20, default 20).
  Reads with the slice 1 and 2 readers (`ReaderFactory`, the template's `source` block checked by the validator's
  source rules), and answers `{ columns: [{key, values}], records, more }`: `records` the sampled records (for the AI
  routes), `columns` one per key (CSV and XLSX: the header in order; JSON, JSON Lines and XML: the distinct paths in
  first-seen order, as EmDash's `collectPaths`, at most 1,000), `more` whether the source holds more. A reader's fatal
  error is `source_error` (422) with its message; a missing upload `file_not_found` (404); a source never fetched
  `not_fetched` (409).
- **`POST files`** accepts `.xlsx` (`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, sniffed as a
  zip), `.jsonl` and `.ndjson`.
- **One-off runs.** `POST jobs` takes `template` (an object) in place of `templateId`, as EmDash's `CreateJobInput`.
  The job is stored with `template_id` `''` and `template_revision` 0; it is checked as a saved template is (invalid,
  not runnable on this site, needs remap does not apply); no one-unfinished-job-per-template rule applies; `start`
  checks the site again but no revision. The Jobs tab names such a job "One-off import", and its rollback "Rollback of
  a one-off import".
- **`ai/detect-setup`** accepts `sample_records` (as `ai/suggest-mappings` does) in place of `type` and `config`; the
  records go to the provider exactly as the sampled records `ai/suggest-mappings` already sends.
- **`ImportsPageController`** marks the root with `data-view="new"` for `?view=new`; `index.js` mounts the wizard
  there and the home otherwise. The imports bundle gets `fluxImporterImports` (`maxUploadBytes`, `aiConfigured`,
  `trashOn`, `acf`) in place of the settings page's `fluxImporterMain`, which it never read (Task 14 review 7).

## 8. Copy carries from earlier tasks

- Templates empty state: "Save one from the wizard: tick Save as template under Options in Map." with Open the wizard.
- A list that answers but not with a list, or not with JSON (a PHP fatal page): "The server answered, but not with a
  list." in place of "The server did not answer."; an HTTP error: "The server answered HTTP 500.".
- `_nx` with the context `imports` for the Jobs summary's "%s running" and "%s failed", and `records` for
  `RecordCounts`'s "%s failed".
- `ConfirmDialog`'s comment no longer cites the deleted `DeleteConfirmDialog`.
- The rollback dialog's "to delete" tile: with the Trash turned off (`EMPTY_TRASH_DAYS` 0, `trashOn: false`) it says
  "Created by this import. The Trash is turned off on this site, so posts are deleted for good, with images and files
  it stored." (slice 7 minor).

## 9. What goes

`assets/admin/js/shared/` keeps only what the settings page uses. The old wizard's hooks go with their tests:
`useDetectRecordPath`, `useDetectSetup`, `useFileUpload`, `useFilterRecords`, `useMappingPreview`, `usePostTypes`,
`usePreviewRecords`, `useSourceFields`, `useSuggestMappings`, `useTaxonomies`, `useTransforms`. The legacy REST
routes they called (`preview-records`, `preview-mapping`, `filter-records`, `detect-record-path`, `transforms`) stay
for now: nothing in the admin calls them, and removing routes is a separate change.

## 10. Tests

- Jest `assets/admin/js/imports/wizard/__tests__/Wizard.test.jsx`: `walks Source Map Preview Run`, `discards the dry
  run when the mapping changes`, `Run import is disabled until a dry run finished with a record`, `opens an EmDash
  template in Map with fields to re-map`, `has no axe violations`; plus the carries: the layout picker and its warnings,
  `user_pass` shown as "[set]", readable `post_content`, the XPath records path, `.xlsx` accepted by the picker.
- PHPUnit (real WordPress) `tests/WordPress/WizardApiTest.php`: the sample of CSV, JSON, XML and XLSX; a one-off dry
  run started; uploads of `.xlsx` and `.jsonl`; detect-setup with sample records (unit, stubbed provider).
- The browser walk (`tests/e2e/run.mjs`): upload → map → preview → run, then the same file again: Preview says "No
  changes" and Run "No changes"; the block-layout picker; a needs-remap template re-mapped through the wizard; at 1280
  and 390 px, Default and Midnight.
