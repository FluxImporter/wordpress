# Slice N — Importer integrity: design

**Status:** approved
**Date:** 2026-09-06
**Branch:** `slice-n-importer-integrity`
**Depends on:** Slice M (#19) merged

## 1. Three ways the importer record lies to the user

Slices L and M closed the create → publish → run → edit loop for a **post** importer. Doing that in a real browser, and then reviewing the edit flow adversarially, turned up three defects in the importer record itself. Each one is a place where the UI offers something the backend then refuses or discards, with no way to tell from the UI why.

### 1.1 User and Term importers cannot be published

Probed with `validateForPublish()` against exactly what the wizard sends:

```
post  => publishable
user  => BLOCKED {"post_type":"required"}
term  => BLOCKED {"post_type":"required"}
```

`ImporterValidator::validateForPublish()` requires a non-empty `post_type` before it has even read `entity_type`. The Destination step renders `PostTypeSelector` only when `destinationType === 'post'`, and `useCreateImport::buildPayload()` sends `post_type: ''` for anything else — so **two of the three destination types the product offers are dead ends at the publish gate**, and the error names a field the user was never shown.

Meanwhile the requirement that *does* matter for a term importer is not checked at all. `TermDestination::upsert()` fails every record with `taxonomy_required` when its entity hint is empty, and that hint comes from `settings.taxonomy` (`ProcessImportEndpoint.php:75`). A term importer with no taxonomy passes the gate and then fails 100% of records at run time. `UserDestination` needs no *settings*, but `wp_insert_user` rejects an empty login, so a user importer with no rule targeting `user_login` passes the gate and fails every record at run time. Gating that means inspecting mapping rules for a destination, a different shape of check; recorded as a follow-up rather than done here.

### 1.2 `description` is written by the UI and dropped by the backend

The wizard header has a description textarea; `buildPayload()` sends it; `ImporterRow` renders it (with a Jest test). But `Migrator` creates no `description` column, `ImportersEndpoint::WRITABLE` does not list it, and `ImporterRepository::create()` has no default for it. `pickWritable()` strips it silently. On the edit page — where you can type into it, be told the save succeeded, reload, and find it empty — this became visible for the first time in Slice M's review.

### 1.3 The unique-field picker and the identity resolver disagree about what a field name means

`UniqueFieldsPicker` lists the **source record's** fields. `ImportEngine::composeIdentity()` looks each chosen name up in `$buckets['meta']`, which `MappingPreviewer::walkRules()` keys by the **destination meta key** (`$meta[substr($dest, strlen('meta_'))] = $value`). The two coincide only when the user happens to map `sku → meta:sku` with the same name on both sides.

Pick `sku` without mapping it, or map it to `meta:product_sku`, and every record fails `identity_unresolved` — hit as a real user in the Slice L browser walk, before the walk was taught to add the matching rule. Nothing in the UI explains that a unique field must also be a mapping rule with an identical meta key.

## 2. Decisions

### 2.1 Validate what each destination actually needs

`validateForPublish()` reads `entity_type` first, then:

| `entity_type` | requires |
|---|---|
| `post` | `post_type` non-empty |
| `user` | nothing further |
| `term` | `settings.taxonomy` non-empty — reported as `taxonomy: required` |

`post_type: required` stops being reported for `user` and `term`. The existing tests `test_accepts_entity_type_user` and `test_accepts_entity_type_term` pass `post_type: 'post'` through the shared fixture and so never exercised the gap; new tests send what the wizard sends.

Rejected: making the wizard send `post_type: 'post'` for every entity type to satisfy the gate. It would store a lie and the term run would still fail on the missing taxonomy.

### 2.2 Add the column the UI already assumes

- `Migrator`: `description text` after `name`; schema version **4 → 5** in both places it is declared (`fluximporter.php` and the `Plugin.php` fallback). `dbDelta` adds a missing column to an existing table, so no data migration is needed — **provided the migrator runs**.
- `Plugin::boot()` hooks `upgradeSchema()` on `plugins_loaded`. Until now `Migrator::run()` was called only from the activation hook, which WordPress fires on activate but not on an in-place update. A site updated from schema 4 would have kept the old table while the repository wrote `description` into every INSERT and PATCH: `$wpdb->insert()` fails, `create()` still returns the UUID, the endpoint answers 201 with `data: null`, and the edit page reports a save that persisted nothing. `run()` is a no-op once the stored version matches, so the hook costs one option read. Found in review; verified on a real install by forcing the option back to 4 and watching the next boot return 5.
- `ImportersEndpoint::WRITABLE` gains `description`.
- `ImporterRepository::create()` defaults it to `''`.

`find()` is `SELECT *`, so the column comes back without further change, and `ImporterRow` already renders it. No JS changes.

Rejected: removing the field from the UI instead. It was designed in, the list renders it, and users will have typed into it.

### 2.3 Resolve identity from meta first, then from the source record

`composeIdentity()` becomes: for each chosen field, take `$meta[$field]` if present, otherwise the value at that path in the **source record**, otherwise fail as today.

Meta first is deliberate. Existing importers that work today resolve through meta, and a mapping rule may carry a transform — `trim`, `lowercase` — so the meta value can differ from the raw record value. Resolving record-first would change those importers' identity strings and make the next run treat every existing item as new. Meta-first preserves every identity that resolves today and only adds a path for the ones that fail.

The record lookup reuses `MappingPreviewer`'s dot-path resolution (`a.b.c`), which is currently the private `getValue()`. It becomes public as `valueAt( array $record, string $path ): mixed`; `ImportEngine` already holds a previewer.

Rejected: keying the meta bucket by source field instead. It would break `DestinationPayload` consumers that read meta by destination key.

Rejected: deferring this again. It was filed as "wants its own decision" twice; the decision is small and the failure mode is total.

### 2.4 Out of scope

- A UI hint in `UniqueFieldsPicker` about mapping — worth doing, but the engine fix makes it advisory rather than load-bearing.
- `settings` being rewritten wholesale on save (Slice M review, minor). Nothing writes other keys yet.
- Reserved-named source columns never rendering in the rules editor (Slice M review, minor).

## 3. Files

**PHP**
- `src/Core/ImporterValidator.php` — entity-aware `post_type` / `settings.taxonomy` checks.
- `src/Storage/Database/Migrator.php` — `description` column.
- `fluximporter.php`, `src/Plugin.php` — schema version 5.
- `src/Api/Endpoints/ImportersEndpoint.php` — `description` writable.
- `src/Storage/Repositories/ImporterRepository.php` — `description` default.
- `src/Importer/MappingPreviewer.php` — `getValue()` → public `valueAt()`.
- `src/Importer/ImportEngine.php` — record fallback in `composeIdentity()`.

**Tests**
- `tests/Unit/Core/ImporterValidatorTest.php`, `tests/Unit/Storage/Database/MigratorTest.php`, `tests/Unit/Api/Endpoints/ImportersEndpointTest.php`, `tests/Unit/Importer/MappingPreviewerTest.php`, `tests/Unit/Importer/ImportEngineTest.php`.
- `tests/e2e/run.mjs` — a second walk for a **term** importer that publishes and runs, and the post walk's unique field chosen *without* a matching meta rule. Both must produce `FAILED 0`.

## 4. Risks

| Risk | Mitigation |
|---|---|
| Record-first identity would re-key existing importers | Meta stays first; the record is a fallback only. An engine test pins that a meta value wins over a differing record value. |
| Version bump missed in one of the two declarations | `MigratorTest` asserts the version written; `PluginTest` resolves the migrator from the container with the constant defined. |
| Term gate passes but run still fails | The e2e term walk publishes *and* runs; `FAILED 0` is the assertion. |
| In-place update leaves the schema at 4 | `upgradeSchema()` on `plugins_loaded`; `PluginTest` drives the callback with a stale option and asserts `dbDelta` ran and the version advanced. |
| A non-scalar unique-field value collapses every record into one item | `composeIdentity()` rejects non-scalars; pinned by a test that imports two records with array-valued `tags` and asserts both fail and nothing is created. |
