# Slice J — Wizard Step 3 (Filters) — Design

**Date:** 2026-06-10
**Branch:** `slice-j-wizard-filters` (based on `main`; depends on Slices A–I, all merged).
**Source of truth:** `RECREATE_PROMPT.md` §11 (`RecordFilter::apply` + the 15 operators), §6 (`POST filter-records` endpoint), §10 (importer record's `filters` / `filter_logic` keys), §14 ("Filters step: same operator list as §11, dynamic list of rules with AND/OR toggle; live preview count via `POST filter-records`"), §16 ("filters step debounces ~300ms"). This doc only covers Step 3.

## Scope

Replace the "Coming soon" stub in Step 3 (Filters) with a working filter editor: dynamic list of `{field, operator, value}` rules, AND/OR toggle, and a debounced live preview that calls `POST /filter-records` with a 25-record sample. The preview pane shows "N of M records pass" plus the first 3 passing records as pretty-printed JSON. Rule values thread into `useCreateImport.filters[]` + `filterLogic`; `saveAsDraft` POSTs them in the importer payload.

After this slice, the wizard has 4 of 5 real step bodies (Steps 1, 2, 3, 4). Step 5 (Mapping) remains the last stub.

**New files (JS):**

- `assets/admin/js/shared/useFilterRecords.js` — POSTs `filter-records` with `{records, filters, logic}`; returns `{filtered, isLoading, error, run}`. Slice I's cancellation pattern.
- `assets/admin/js/create-import/components/FilterRuleRow.jsx` — single row: field text input, operator `<select>`, value text input. Value input is hidden/disabled when operator is `is_empty` / `is_not_empty`. Controlled by parent.
- `assets/admin/js/create-import/components/FilterRulesEditor.jsx` — manages the array of rows + AND/OR `<select>`. Owns the Add button. Per-row Remove button. Controlled `value` + `onChange(nextRules)` + `logic` + `onLogicChange(nextLogic)`.
- `assets/admin/js/create-import/components/FilterPreview.jsx` — renders empty / loading / error / populated states. "N of M records pass" + first 3 passing records as `<pre>` JSON.

**New PHP tests:** none (no backend changes).

**New Jest tests:**

- `assets/admin/js/__tests__/useFilterRecords.test.js` — mocks `restClient`, asserts POST path `filter-records`, payload `{records, filters, logic}`, loading/error/data, cancellation.
- `assets/admin/js/__tests__/FilterRuleRow.test.jsx` — field/operator/value wiring; value input hidden when operator is `is_empty` / `is_not_empty`; all 15 operators selectable.
- `assets/admin/js/__tests__/FilterRulesEditor.test.jsx` — renders rows from `value`; Add appends `{field:'', operator:'equals', value:''}`; per-row Remove drops the row; AND/OR `<select>` change fires `onLogicChange`.
- `assets/admin/js/__tests__/FilterPreview.test.jsx` — empty / loading / error / populated states.
- `assets/admin/js/__tests__/FiltersStep.test.jsx` — empty-state when `sourceConfig.type` is `''` / `'xml'` / `'csv'`; preview-records called once on mount when `api` / `file`; rules editor mounts; debounced filter-records call after rule change.

**Modified JS source:**

- `assets/admin/js/create-import/hooks/useCreateImport.js` — add `filters` (initial `[]`), `filterLogic` (initial `'AND'`), `updateFilters(next)`, `setFilterLogic(next)`. Extend `saveAsDraft` payload with `filters` + `filter_logic`.
- `assets/admin/js/create-import/CreateImportPage.jsx` — `propsForStep(2, wizard)` returns `{sourceConfig, filters, filterLogic, updateFilters, setFilterLogic}`.
- `assets/admin/js/create-import/steps/FiltersStep.jsx` — replace the stub with the orchestrator: empty-state branch, otherwise fetch sample via `usePreviewRecords` + mount `<FilterRulesEditor>` + `<FilterPreview>` with debounced `useFilterRecords`.

**Modified Jest tests:**

- `assets/admin/js/__tests__/useCreateImport.test.js` — new assertions for the two setters and the extended `saveAsDraft` payload (`filters`, `filter_logic`).
- `assets/admin/js/__tests__/CreateImportPage.test.jsx` — assert Step 3 receives the new prop bag, mirroring the Step 2 / Step 4 patterns Slices H+I established.

## Decisions (not in `RECREATE_PROMPT.md`)

### Sample size = 25

§14 mandates a "live preview count" but doesn't fix the sample size. Slice I's preview-records uses `limit: 3` because the goal there is "verify the connection works." Step 3 needs more breadth — a single record can't show interesting filter behaviour — but not so many that the editor lags. `25` is large enough to surface common patterns (different statuses, missing fields) and small enough that `/filter-records` returns in single-digit milliseconds. If user feedback flags it as too narrow, bump to 100 in a polish slice.

### Debounce 300ms, inside `FiltersStep` (not inside `useFilterRecords`)

§16 calls for `~300ms`. Two natural places to put it:
- **Inside the hook**: `useFilterRecords.run` schedules itself with `setTimeout`. Pros: every caller gets debouncing for free. Cons: a future caller that wants immediate execution (e.g., a "Test rule" button) needs an escape hatch.
- **Inside the consumer**: `FiltersStep` wraps its `useEffect` in a `setTimeout` that cancels on cleanup. Pros: the hook stays stateless and pure. Cons: every caller needs to remember to debounce.

Going with **inside the consumer** because there's exactly one consumer of `useFilterRecords` today, and the hook stays small and reusable. If a second caller appears, refactor to a shared `useDebouncedFilterRecords` then.

### Sample fetch lives in `FiltersStep`, not in `useCreateImport`

Slice I's `usePreviewRecords` is component-local — each `ApiSourceConfig` / `FileSourceConfig` instance gets its own state. Step 3 re-uses `usePreviewRecords` rather than hoisting preview into the wizard hook. That means: navigating from Step 2 to Step 3 re-fetches the sample.

Could we cache the Step 2 preview in `useCreateImport` to skip the re-fetch? Yes, but:
- Step 2's preview is `limit: 3` and Step 3 wants `limit: 25` — caching the 3 wouldn't help.
- Bumping Step 2 to 25 just to cache is wrong: Step 2's purpose is "verify the connection", not "build a filter sample."
- Two fetches in a wizard session is cheap; YAGNI on the cache.

### Empty-state branch when source isn't configured

Step 3's preview requires records, which requires `sourceConfig` to be runnable. If `sourceConfig.type` is `''`, `'xml'`, or `'csv'` (the latter two because Slice I deferred their configuration UI), Step 3 renders:

> "Configure your source first. Go back to Step 2 to set up the data source you want to filter."

No preview fetch fires. The rules editor itself stays hidden — there's nothing to preview against, and showing the editor without preview defeats the whole "live filter" UX.

If `sourceConfig.type` is `'api'`, the empty-state also kicks in if `url` is blank. Same for `'file'` with empty `file_id`. The editor needs records.

### All 15 operators in the `<select>` even though some hide the value input

§11 fixes the 15 operators. UI matches 1:1. `is_empty` / `is_not_empty` hide (not disable) the value input — they don't need a comparison value. `in_list` / `not_in_list` accept a comma-separated string; the backend already parses these — no Pills / chip UI here, defer to polish.

### `filterLogic` (JS) → `filter_logic` (PHP)

§10 calls the importer-record field `filter_logic`. `RECREATE_PROMPT.md` line 442 has wizard state key `filterLogic`. Use the camelCase form internally, snake_case at the wizard-boundary in `saveAsDraft`.

### `updateFilters(nextArray)`, not per-row methods

Slice I's `HeadersEditor` pattern: parent gets a single `onChange(nextArray)` callback; the editor handles its own Add / Remove / row patching internally and emits the whole array up. Mirrors that pattern for `FilterRulesEditor`. Saves three extra methods on the wizard hook (`addRule`, `removeRule`, `updateRule`).

### Save-as-Draft payload shape

The POST `/wp/v2/fluximporter/importers` payload becomes (compared to Slice I):

```json
{
  "name": "Products",
  "description": "Legacy API products",
  "status": "draft",
  "source_type": "api",
  "source_config": { "type": "api", "url": "..." },
  "filters": [
    { "field": "status", "operator": "equals", "value": "published" }
  ],
  "filter_logic": "AND",
  "entity_type": "post",
  "post_type": "page",
  "settings": {}
}
```

If filters is empty: `"filters": [], "filter_logic": "AND"`. Backend's `ImporterRepository::create()` accepts both fields (Slice C migration added them).

### Free navigation preserved

Slice G's rule holds. The user can advance past Step 3 with no filters set. No step-level validation. Save-as-Draft accepts the empty case.

## Acceptance

- Step 3 with `sourceConfig.type = ''` or `'xml'` or `'csv'` → "Configure your source first" empty-state, no preview-records call.
- Step 3 with `sourceConfig.type = 'api'` and a URL set → preview-records fires once on mount with `limit: 25`.
- Step 3 with `sourceConfig.type = 'file'` and `file_id` set → same.
- Rules editor renders with Add button + AND/OR `<select>`. Add appends `{field:'', operator:'equals', value:''}`.
- All 15 operators selectable in each row's `<select>`. Selecting `is_empty` / `is_not_empty` hides the value input.
- Per-row Remove button drops that row.
- Rule changes (field / operator / value / Add / Remove / AND/OR) debounce 300ms before firing `/filter-records`.
- Preview pane shows "N of M records pass" + first 3 passing records as `<pre>` JSON. Empty rules → "M of M records pass" (full sample passes).
- Save-as-Draft POSTs `filters` + `filter_logic` in the payload.
- All gates green: `composer test`, `composer phpstan`, `composer style:check`, `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.

## Out of Scope (explicit)

- Field-name autocomplete / dropdown extracted from the sample's keys. Plain text input only — user types paths (e.g. `status` or `meta.author.name`).
- Value autocomplete (distinct values from sample).
- Rule reordering (drag-and-drop).
- Numeric / date type pickers; value is always a string and the backend coerces.
- Per-rule validation feedback ("this field doesn't exist in the sample"). Polish slice.
- Side-by-side passing / failing record view.
- Preview pagination (more than the first 3 passing).
- Manual "Test filter" button — the debounce handles it.
- Edit-mode hydration of existing filters from a saved importer (rehydration is a separate slice covering the whole wizard).
- XML / CSV variant configuration (deferred from Slice I) — Step 3 just shows the empty-state for them.
- AI affordances (suggest filters from sample). Wait for AI Copilot slice.

## Risks / Open Questions

- **Step 2 → Step 3 redundant sample fetch.** Both fire `usePreviewRecords` with different limits. Acceptable for now; document for a future hoist into shared wizard state.
- **`in_list` / `not_in_list` value parsing.** The backend's `RecordFilter::matchInList` splits on commas. UI sends the raw string. Risk: trailing whitespace, escaped commas — out of scope but flag for polish.
- **Regex operator + bad regex.** `matchRegex` returns false on `preg_match` error. UI shows "X of N pass" with the rule effectively dropping all rows; user has no signal it's a regex error. Polish slice could intercept and show "Invalid regex" inline. For Slice J, fall through to backend behavior.
- **Sample contains no nested structure.** If the user's source returns flat records, dot-notation paths (`meta.author`) silently return `null` and rules always match `is_empty` / never match anything else. Acceptable; out of scope to detect.
- **Debounce-cancellation race on unmount.** If the user navigates Step 3 → Step 4 while a filter-records request is in flight, the result lands on an unmounted hook. Cancellation flag handles it (same pattern as Slices H/I).
- **Sample fetch fails.** If `/preview-records` returns an error on Step 3 mount, the editor stays hidden and the preview pane shows the error with a Retry button. Same flow as Step 2's Test connection failure mode.
- **`filterLogic` default of `'AND'`.** If no rules exist, logic is moot. Backend's `RecordFilter::apply` returns input unchanged when `filters === []`, regardless of logic. Defaulting to `'AND'` matches §10's example payload.
- **15 operators in a `<select>` is long.** Could be split into groups (`<optgroup>`) — equality, comparison, presence, list, regex. Defer for polish; flat list is fine for v1.
- **`setSourceType` doesn't reset `filters`.** A user who picks API, defines filters, then switches to File keeps their filters. That's probably what they want (the rules are conceptual, not source-specific). Document.
