# Slice H — Wizard Step 1 (Choose Source) + Step 4 (Destination) — Design

**Date:** 2026-06-09
**Branch:** `slice-h-wizard-source-destination-pickers` (based on `slice-g-wizard-chrome-stubs`; transitively depends on Slice F (PR #8) and Slice G (PR #9) — both must merge to `main` before this slice can rebase + execute against `main`).
**Source of truth:** `RECREATE_PROMPT.md` §14 (wizard step components — `DestinationTypeSelector`, `PostTypeSelector`, `TaxonomySelector`) and §6 (REST endpoints `destinations/post-types`, `destinations/taxonomies`). This doc only covers the two picker steps and the supporting state extensions.

## Scope

Replace the "Coming soon" stub bodies for Step 1 (Choose data source) and Step 4 (Set destination) with working pickers. Step 1 is 4 source-type cards (api / file / xml / csv). Step 4 is 3 entity-type cards (post / user / term) plus a conditional sub-selector (`<select>` of public post types when "post"; `<select>` of public taxonomies when "term"; nothing when "user"). The picked values thread into `useCreateImport` state, and `saveAsDraft`'s POST payload carries the new fields so the created importer row has the right `source_type` / `entity_type` / `post_type` / `settings.taxonomy`.

This slice also fixes a pre-existing bug from Slice F: `BaseEndpoint::success()` wraps REST responses in `{success: true, data: X}`, but `useImporters` (and the new destination hooks in this slice) consume the raw `X`. Slice F's Jest tests masked the issue by mocking the unwrapped form. Slice H centralizes the unwrap in `restClient.js` so all hooks see the unwrapped shape and MainPage starts populating correctly in production.

After this slice, the wizard has 2 of 5 real step bodies. Steps 2 (Configure Source), 3 (Filters), and 5 (Mapping) remain stubs for future slices.

**New files (JS):**

- `assets/admin/js/create-import/components/SelectableCard.jsx` — generic clickable card (title, description, optional icon, selected state via `data-selected` attribute + Tailwind ring). Reused by both pickers.
- `assets/admin/js/create-import/components/PostTypeSelector.jsx` — `<select>` populated from `usePostTypes`. Controlled; `onChange(slug)` callback.
- `assets/admin/js/create-import/components/TaxonomySelector.jsx` — same shape, populated from `useTaxonomies`.
- `assets/admin/js/shared/usePostTypes.js` — hook: GETs `destinations/post-types`, returns `{postTypes, isLoading, error}`. Lazy: only fires when the consuming component mounts.
- `assets/admin/js/shared/useTaxonomies.js` — same shape, `destinations/taxonomies`.

**New PHP tests:** none (no backend changes).

**New Jest tests:**

- `assets/admin/js/__tests__/SelectableCard.test.jsx` — renders title + description, selected state applies the ring/bg classes, click fires `onClick`.
- `assets/admin/js/__tests__/ChooseSourceStep.test.jsx` — renders 4 cards (API / File / XML / CSV), clicks fire `onSelect('api')` etc., selected card has `data-selected="true"`.
- `assets/admin/js/__tests__/DestinationStep.test.jsx` — renders 3 cards; picking `post` mounts `<PostTypeSelector>`; picking `term` mounts `<TaxonomySelector>`; picking `user` renders neither sub-selector.
- `assets/admin/js/__tests__/usePostTypes.test.js` — mocks `restClient`, asserts GET path `destinations/post-types`, loading/error/data states.
- `assets/admin/js/__tests__/useTaxonomies.test.js` — same shape.
- `assets/admin/js/__tests__/PostTypeSelector.test.jsx` — mocks the hook, renders options from the fixture, change fires `onChange(slug)`.
- `assets/admin/js/__tests__/TaxonomySelector.test.jsx` — same shape.

**Modified JS source:**

- `assets/admin/js/shared/restClient.js` — unwrap successful envelopes. When the response object has `success === true` and a `data` key, return `data`; otherwise return the response as-is. (Pre-existing error normalization stays.)
- `assets/admin/js/create-import/hooks/useCreateImport.js` — add `sourceConfig` (object), `destinationType`, `postType`, `taxonomy` state; add `setSourceType`, `setDestinationType`, `setPostType`, `setTaxonomy` setters; extend `saveAsDraft` to send the new fields in the POST payload.
- `assets/admin/js/create-import/CreateImportPage.jsx` — pass step-specific state + setters as props to the `<ActiveStep />`. Each step receives only the props it needs (Step 1 gets source state; Step 4 gets destination state).
- `assets/admin/js/create-import/steps/ChooseSourceStep.jsx` — replace the "Coming soon" stub with the 4-card picker.
- `assets/admin/js/create-import/steps/DestinationStep.jsx` — replace the stub with the 3-card picker + conditional sub-selector.

**Modified Jest tests:**

- `assets/admin/js/__tests__/restClient.test.js` — new assertions: when response has `{success: true, data: X}`, returns `X`; when response is just `X`, returns `X` unchanged; when response has `{success: false}` or a missing `data` key, behavior documented (probably returns the raw response, callers decide).
- `assets/admin/js/__tests__/useCreateImport.test.js` — new assertions for the 4 new setters and the extended `saveAsDraft` payload shape (including the `settings: { taxonomy }` branch only when destination is `term`).
- `assets/admin/js/__tests__/CreateImportPage.test.jsx` — extended to assert the new prop plumbing: Step 1 receives `sourceConfig` + `setSourceType`; Step 4 receives `destinationType` + the three setters.

## Decisions (not in `RECREATE_PROMPT.md`)

### restClient unwrap fold-in

Slice F's `BaseEndpoint::success()` wraps every success response in `{success: true, data: X}`. Slice F's `useImporters` Jest mock returned the unwrapped form directly, so the test passed and the production bug was invisible. Slice H needs the same unwrap pattern for `usePostTypes` / `useTaxonomies` and would have to either duplicate the unwrap in every hook or centralize it.

Centralizing in `restClient` is the right call: one place, one test, fixes Slice F's production bug as a side benefit. The check is strict (`response.success === true && 'data' in response`) so a future `{success: 'partial', data: X, warnings: [...]}` shape won't accidentally lose information.

Alternative considered: ship a one-line precursor slice that fixes restClient alone, then Slice H is purely additive. Rejected as overhead — the fix is two lines + one test, fits cleanly in Slice H.

### Hardcoded source list, not localized

§14 mentions `wp_localize_script('create-import', 'fluxImporterSources', { sources: SourceRegistry.getSources(), isDev })`. For this slice we hardcode the 4 built-in sources (api / file / xml / csv) in JS because:

- The 4 built-ins are stable per §7 and won't move.
- Adding `fluxImporterSources` requires extending `AssetEnqueuer` (a Slice F/G class) to localize a second global on the wizard screen, then JSON-serializing the SourceRegistry. That's a multi-file ripple that adds nothing for end users today.
- Third-party source extensibility ships in a future slice when there's a real need.

The hardcoded list lives in `ChooseSourceStep.jsx` as a `const SOURCE_TYPES = [{id, label, description}, ...]`.

### Lazy load post-types / taxonomies

Each sub-selector hook only fires `restClient.get` when its component mounts (which only happens when the matching destination is selected). If the user toggles destinationType post → user → post, that's two GETs. Acceptable — these are small responses and rapid toggling isn't a real workflow.

Caching across toggles via a module-level `let cached = null` is tempting but premature. If a future slice wants live updates (e.g., a "refresh" button), uncached is simpler.

### `sourceConfig` is an object, `destinationType` is a string

Step 1 puts the type into `sourceConfig.type` instead of a top-level `sourceType` because Step 2 (Configure Source) will add `sourceConfig.url`, `sourceConfig.method`, `sourceConfig.headers`, etc. Keeping it as a single object means `setSourceConfig` can merge cleanly when Slice I lands.

`destinationType` stays a flat string because the entity type doesn't compose the way source config does (the `post_type` and `taxonomy` are conceptually separate fields, not nested under destination).

### Save-as-Draft payload shape

The POST `/wp/v2/fluximporter/importers` payload becomes:

```json
{
  "name": "Products",
  "description": "Legacy API products",
  "status": "draft",
  "source_type": "api",
  "entity_type": "post",
  "post_type": "page",
  "settings": {}
}
```

For destination `term`, `settings: { taxonomy: 'category' }`. For destination `user`, `post_type: ''` and `settings: {}`. The `settings` JSON column already exists from Slice B2; adding `taxonomy` to it is forward-compatible.

If `sourceConfig.type` is empty (user never picked a source), `source_type: ''` is sent and the validator accepts it for `status='draft'` (no required-field check on drafts).

### Card layout

Step 1: 4 cards in a 2×2 grid (Tailwind `grid grid-cols-2 gap-4`).
Step 4: 3 cards in a 1×3 grid (`grid grid-cols-3 gap-4`).

Each card is a `<button type="button">` so keyboard activation works for free. Selected state uses `data-selected="true"` for testability + a Tailwind `ring-2 ring-blue-500 bg-blue-50` style.

Icons are deferred — the cards use title + description only. Adding icons (`@wordpress/icons`'s `cloud`, `upload`, `code`, `tableLayout` etc.) is a polish-slice task.

### No step-level validation

Free navigation from Slice G stays. The user can advance past Step 1 without picking a source and past Step 4 without picking a destination. Save-as-Draft tolerates empty fields. Save-and-Run remains disabled (its enablement requires all 5 steps to validate — a future slice's job).

## Acceptance

- Step 1 renders 4 cards (API / File / XML / CSV). Clicking sets `sourceConfig.type`. The selected card has a visible ring + `data-selected="true"`.
- Step 4 renders 3 cards (Post / User / Term). Clicking sets `destinationType`. Sub-selector renders for post (PostTypeSelector) and term (TaxonomySelector); nothing renders for user.
- PostTypeSelector lazy-loads from `GET destinations/post-types` and renders options. Changing the selection sets `postType`.
- TaxonomySelector lazy-loads from `GET destinations/taxonomies` and renders options. Changing the selection sets `taxonomy`.
- Save-as-Draft sends the extended payload including `source_type`, `entity_type`, `post_type`, and `settings` (with `taxonomy` only for term destinations).
- MainPage (Slice F) list populates correctly in production after the restClient unwrap.
- All gates green: `composer test`, `composer phpstan`, `composer style:check`, `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.
- `restClient` unit tests cover the unwrap behavior with three response shapes (wrapped success, raw value, error).

## Out of Scope (explicit)

- Step 2 (Configure Source). The four source-config forms (ApiSourceConfig, FileSourceConfig, plus XML/CSV variants) + "Test connection" button land in a future slice.
- Step 3 (Filters). Uses Slice C's filter-preview REST endpoint — its own slice.
- Step 5 (Mapping). The biggest single step: FieldMapper, TitleFieldMapper, ContentTemplateBuilder, JsonEditor, MappingPreview. Its own slice (likely two slices).
- AI affordances. `detect-setup` button on Steps 1/2, `suggest-mappings` on Step 5 — wait for AI Copilot slice.
- Source-type extensibility via `fluxImporterSources` global. Hardcoded built-ins for now.
- Icons on the picker cards. Title + description only.
- The "custom" option on PostTypeSelector (allows entering a custom post type slug). §14 mentions it; deferred to polish.
- Step-level validation gating Next or showing per-step error states.
- Hierarchical post-type / taxonomy handling (the `hierarchical` field from the REST response is captured but unused this slice).
- `?created=<id>` snackbar on MainPage after wizard redirect (still deferred from Slice G).
- Edit-mode hydration (loading an existing importer's state into the wizard). Its own future slice.

## Risks / Open Questions

- **restClient unwrap heuristic.** The strict `response.success === true && 'data' in response` check avoids accidental unwrap of `{success: 'partial', ...}` shapes that don't exist today. If a future endpoint returns a top-level `{success: true}` field that ISN'T the envelope (unlikely given the project's conventions), the unwrap fires anyway. Mitigated by the call sites being explicit about what they expect.
- **Slice F MainPage tests don't change.** They mock `restClient.get` returning unwrapped arrays. After the unwrap fix, production behavior matches the mocks. The new direct test on `restClient.js` covers the round-trip. No retroactive Slice F test change needed.
- **Lazy-load fetch storm.** Rapid destinationType toggling triggers repeat GETs. Not a real workflow; ignore.
- **`sourceConfig` object identity.** React re-renders comparing by reference. `setSourceType` produces a new `{type: 'api'}` object each call, even if the type is unchanged. Could cause unnecessary child re-renders in PostTypeSelector via parent ChooseSourceStep — but PostTypeSelector lives under DestinationStep, not ChooseSourceStep, so they're independent. Slice I (Configure Source) may need a memoized object merger.
- **Save-as-Draft with `entity_type=''`.** If the user never picks a destination, the payload has empty `entity_type`. The ImporterRepository defaults to `'post'` (Slice E migration). Verify Slice B2's create() defaults still apply when an explicit empty string is passed (`'' === ''` is truthy in PHP, so the default wouldn't kick in). Mitigation: send the explicit `'post'` default from JS rather than `''`. The `useCreateImport`'s saveAsDraft uses `destinationType || 'post'`.
- **Custom post type / taxonomy slugs.** `get_post_types(['public' => true])` excludes non-public CPTs. If a user wants to import to a private CPT, they can't pick it from the dropdown. Acceptable — §14 has a "custom" affordance deferred to polish.
- **PostTypeSelector's `<select>` doesn't handle "loading" UX.** While the GET is in-flight the dropdown is empty (or shows a placeholder "Loading…"). Slice H uses a disabled `<select>` with one "Loading…" option during `isLoading`. After load: real options.
- **What if the user picks post + a post_type, then switches to term?** Slice H leaves `postType` in state (doesn't clear). On Save-as-Draft we only send `post_type` if `destinationType === 'post'`. Verify in tests.
