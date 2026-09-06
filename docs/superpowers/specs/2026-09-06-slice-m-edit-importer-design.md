# Slice M — Edit Importer: design

**Status:** approved
**Date:** 2026-09-06
**Branch:** `slice-m-edit-importer`
**Depends on:** Slices F–L (all merged), plus #17 (publish gate) and #18 (uploads)

## 1. The broken chain

`ImporterRow.jsx:12` renders an **Edit** link on every row of the importer list:

```js
const editHref = `admin.php?page=flux-importer-edit&importer_id=${ encodeURIComponent( importer.id ) }`;
```

`MenuRegistrar` registers exactly three slugs — `flux-importer`, `flux-importer-create`, `flux-importer-run`. There is no `flux-importer-edit`, so WordPress answers:

> Sorry, you are not allowed to access this page.

Confirmed in a browser against a real install; the wording comes from `wp_die()` at `wp-admin/includes/menu.php:380`, i.e. the page is simply not registered. Every importer in the product has a dead Edit button.

This is the same shape as Slice L: the UI already offers the affordance, and the slice is about making the destination exist. Once an importer is created there is currently **no way to change it** — a typo in the name, a wrong post type, or a filter that turned out too aggressive all mean starting over.

## 2. What already exists

The backend is complete. No new endpoints.

| Need | Endpoint | Notes |
|---|---|---|
| Load one importer | `GET wp/v2/fluximporter/importers/{id}` | `ImportersEndpoint::get()`, 404 `not_found` when missing |
| Save changes | `PATCH wp/v2/fluximporter/importers/{id}` | `ImportersEndpoint::update()` |
| Publish | `POST .../importers/{id}/publish` | already used by the Run page |

`update()` merges the patch over the stored row and, **when the merged row is `published`, re-runs `validateForPublish` and returns 422 `validation_failed` with a field-keyed `errors` map**. So editing a published importer into an invalid state is already refused server-side; the UI has to surface that map, exactly as `PublishGate` does.

`pickWritable()` filters the patch to `self::WRITABLE`, so sending the full wizard payload is safe — unknown keys are ignored.

## 3. Decisions

### 3.1 One wizard, two screens — reuse the `create-import` bundle

The edit experience *is* the create wizard with its state seeded from the server. Building a second five-step wizard would duplicate ~76 KB of JS and, worse, fork the behaviour: any later change to Step 3 would have to be made twice.

- `AssetEnqueuer` maps `flux-importer_page_flux-importer-edit => 'create-import'`.
- `EditImportPageController` echoes a root `#flux-importer-edit`.
- `create-import/index.js` mounts on whichever root is present and passes the `importer_id` from the query string.

Rejected: a separate `edit-import` webpack entry. It buys isolation nobody needs and guarantees drift.

### 3.2 Hidden from the menu, but tolerant of a bad id

Edit is contextual — you always arrive from a row. A third menu item ("Edit Import") next to Create and Run would be noise, and it would have nothing to edit when clicked.

Register the submenu and then remove it from the menu:

```php
add_submenu_page( 'flux-importer', …, 'flux-importer-edit', … );
remove_submenu_page( 'flux-importer', 'flux-importer-edit' );
```

This keeps the capability check and the screen id (`flux-importer_page_flux-importer-edit`, which `AssetEnqueuer` keys on) while hiding the item. Passing `null` as the parent is not used — it is deprecated under PHP 8.1.

A stale or hand-typed link must not dead-end a second time, so a missing or unknown id gets an explanation and a route back to the list (§3.6).

### 3.3 Editing never changes status

`update()` only re-validates when the merged row is already published; it never flips status itself. The edit UI matches that: **saving preserves whatever status the importer has.** A published importer stays published; a draft stays a draft.

Rejected: demoting to draft on save. It would silently stop a scheduled or in-flight workflow, and the user asked to change a field, not to unpublish.

The header shows the current status and, for a draft, a secondary route to the Run page where publishing lives (Slice L owns the publish gate; this slice does not duplicate it).

### 3.4 Saving a published importer can be refused

Because `update()` validates published rows, **Save can return 422**. The UI must render `data.errors` as a field list — the same `{field: reason}` map `PublishGate` already handles — rather than a bare "save failed".

This is why `toValidationList()` (Slice L, `useImportRun.js`) moves to `shared/`: two callers now need the object-or-array normalisation, and the object shape is what the server actually sends.

### 3.5 Faithful rehydration is the substance of this slice

Loading a row into wizard state is where the bugs will be. The mapping:

| Stored column | Wizard state |
|---|---|
| `name` | `name` |
| `source_type` + `source_config` | `sourceConfig = { type: source_type, ...source_config }` |
| `field_mapping` minus reserved keys | `mapping` rules |
| `field_mapping.filters` | `filters` |
| `field_mapping.filter_logic` | `filterLogic` |
| `entity_type` | `destinationType` |
| `post_type` | `postType` |
| `settings.taxonomy` | `taxonomy` |
| `status` | `status` (display only) |

`description` is deliberately absent from that table. The importers table has no
`description` column and `ImportersEndpoint::WRITABLE` does not list it, so the field
the wizard renders is dropped on the way in and comes back empty. The edit page is
where that first becomes visible — you can type into it, be told the save succeeded,
and find it gone on reload. Out of scope here because fixing it means a migration;
recorded so the next person does not read this table as a promise.

Three traps, all real today:

**`sourceConfig.type` is synthesised, not stored.** The wizard keeps the source type *inside* `sourceConfig`; the row keeps it in the `source_type` column and `source_config` holds only the type-specific keys. Rehydration must merge them back, or Step 1 renders with nothing selected and Step 2 falls through to its "Coming soon" branch.

**`pickReservedFromMapping` loses five of eight reserved keys.** `MappingStep` declares eight `RESERVED_KEYS`; `mappingToRules()` correctly skips all eight so they never render as bogus rules, but `pickReservedFromMapping()` preserves only `title_source`, `content_template` and `unique_fields`. `rulesToMapping( rules, reserved )` then rebuilds the mapping from those two inputs — so **`filters`, `filter_logic`, `post_type`, `unique_field` and `importer_id` are dropped the moment a mapping rule changes.**

In the create flow this is masked: `saveAsDraft` re-adds `filters` and `filter_logic` from wizard state on the way out. In an edit flow the mapping comes from the server and the drop is real data loss. Fixing `pickReservedFromMapping` to carry all eight is a prerequisite, not a nicety, and it gets a regression test that fails against today's code.

### 3.6 Unknown id, and the load lifecycle

Phases: `loading → ready | not_found | error`.

- **loading** — skeleton, no wizard chrome (a wizard rendered with empty state then repopulated would flash the wrong step).
- **not_found** (404) — "That importer no longer exists." plus a link back to the importer list.

  Rejected: reusing the Run page's `ImporterPicker`. It would pull a run-import component into the wizard bundle and fetch the whole list, to serve a case only reachable by editing the URL or following a link to something since deleted. A sentence and a link back are proportionate.
- **error** (anything else) — message plus Retry; never a blank page.

The same `unmountedRef` discipline as `useImportRun` applies: the load is async and the user can navigate away mid-flight.

### 3.7 Out of scope

- Publishing from the edit page — Slice L owns that on the Run page.
- Duplicating an importer, revision history, concurrent-edit detection.
- The `identity_unresolved` design question (unique fields resolve against mapped meta, not the source record) — filed separately; it changes engine behaviour and deserves its own decision.
- XML/CSV source types — separate cleanup.

## 4. Files

**PHP**
- `src/Admin/EditImportPageController.php` *(new)* — root div + `<noscript>`, mirroring `RunImportPageController`.
- `src/Admin/MenuRegistrar.php` — fourth promoted ctor param; register then `remove_submenu_page`.
- `src/Admin/AssetEnqueuer.php` — `flux-importer_page_flux-importer-edit => 'create-import'`.
- `src/Plugin.php` — container entry, wire into `MenuRegistrar`.

**JS**
- `assets/admin/js/shared/toValidationList.js` *(new)* — moved out of `useImportRun.js`, re-exported there so Slice L's imports keep working.
- `assets/admin/js/shared/readImporterId.js` *(new)* — moved out of `RunImportPage.jsx`.
- `assets/admin/js/create-import/hooks/useImporterDraft.js` *(new)* — loads the row, returns `{ phase, seed, error, reload }`.
- `assets/admin/js/create-import/hooks/useCreateImport.js` — accept an optional seed; add `saveChanges()` (PATCH) alongside `saveAsDraft()` (POST).
- `assets/admin/js/create-import/CreateImportPage.jsx` — optional `importerId`; render load phases.
- `assets/admin/js/create-import/components/PageHeader.jsx` — "Save changes" in edit mode; render the 422 field list.
- `assets/admin/js/create-import/steps/MappingStep.jsx` — `pickReservedFromMapping` carries all eight reserved keys.
- `assets/admin/js/create-import/index.js` — mount on either root.

## 5. Testing

**PHP** — controller markup; `MenuRegistrar` registers *and* hides the slug; `AssetEnqueuer` maps the new screen to `create-import`; container wiring.

**JS** — `pickReservedFromMapping` round-trips all eight keys (must fail before the fix); `sourceConfig.type` is reconstructed from `source_type`; each load phase renders; a 422 on save renders the field list; `saveChanges()` PATCHes to the right URL and does not send `status`; unmount mid-load sets no state.

**Browser** — extend the existing Playwright walk: create → edit → change the name and a filter → save → reload → assert the change persisted and the filters survived. This is the check that would have caught the reserved-keys loss, and it exercises the whole round trip rather than the pieces.

## 6. Risks

| Risk | Mitigation |
|---|---|
| Reserved-key loss silently wipes filters | Regression test first, red against current code |
| `source_type` not merged → Step 2 dead-ends | Explicit test; the "Coming soon" branch makes it look like an unsupported type rather than a bug |
| Sharing a bundle couples create and edit | One component, one hook; edit only adds a seed and a save verb |
| 422 on save looks like a crash | Field list reusing the publish-gate presentation |
