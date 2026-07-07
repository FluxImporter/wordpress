# Slice K — Wizard Step 5 (Mapping): Design Spec

**Status:** Approved for planning
**Date:** 2026-07-06
**Depends on:** Slices A–J (merged)

## Goal

Replace the "Coming soon" stub in `MappingStep.jsx` with a full mapping surface: source-field discovery, source → destination row editor, reserved-key panels (title source, content template, unique fields), transforms dropdown, and live preview. Fix two pre-existing wizard bugs that block end-to-end publish. After Slice K, the Create Import wizard produces runnable importers end-to-end.

## Non-Goals

- Publish/Save button on Step 5. The wizard-level Save Draft already exists and now persists mapping correctly. A Publish button is deferred to a later slice.
- AI copilot suggestions for mapping.
- Run Import Page (separate slice).
- Bulk field-mapping import/export.

## Backend Contract (baseline — reference only, no changes to this shape)

`ImportEngine::walkRules()` accepts a mapping keyed by source field. Reserved keys (`ImportEngine::RESERVED_KEYS`): `post_type`, `unique_fields`, `unique_field`, `content_template`, `title_source`, `filters`, `filter_logic`, `importer_id`. Destinations are prefixed per entity via `ImportEngine::PREFIXES`:

- `post` → `post_*` (core), `meta_*` (custom meta), `tax_*` (taxonomy)
- `user` → `user_*` (core), `meta_*` (custom meta)
- `term` → `term_*` (core), `meta_*` (custom meta)

Rule shape: `string` (destination) OR `{ field: string, transform?: string }`.

## Backend Changes

### 1. Bug fix: `entity_type` writable

`src/Api/Endpoints/ImportersEndpoint.php:20-23` — add `entity_type` to `WRITABLE`.

**Regression test:** POST to `/importers` with `entity_type: 'term'`; assert `find($id)['entity_type'] === 'term'`. Currently fails silently — column defaults to `'post'` because the field is stripped by `pickWritable()`.

### 2. New service: `MappingPreviewer`

Path: `src/Importer/MappingPreviewer.php`.

Extract the private transform + prefix-walking + title/content-resolution logic from `ImportEngine` into a public service. Public API:

```php
final class MappingPreviewer
{
    public function __construct(private readonly MappingTransforms $transforms) {}

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax:  array<string, list<mixed>>,
     *   title: ?string,
     *   content: string,
     *   warnings: list<string>
     * }
     */
    public function preview(array $record, array $mapping, string $entityType): array;
}
```

`ImportEngine` is refactored to delegate to `MappingPreviewer` for `walkRules()`, `resolveTitle()`, `resolveContent()`. Public `ImportEngine::import()` API unchanged; existing tests keep passing.

### 3. New endpoint: `POST /preview-mapping`

Path: `src/Api/Endpoints/PreviewMappingEndpoint.php`. Route: `POST /flux-importer/v1/preview-mapping`.

**Request:**
```json
{
  "source_type": "api",
  "source_config": { "url": "...", "record_path": "data" },
  "filters": [...],
  "filter_logic": "AND",
  "mapping": { "...": "..." },
  "entity_type": "post",
  "limit": 3
}
```

**Behavior:** Same fetch pipeline as `PreviewRecordsEndpoint` (`FileResolver` → `SourceFactory` → optional `RecordFilter`), then applies `MappingPreviewer::preview()` per record. Default `limit = 3`, max `10`.

**Response:**
```json
{
  "success": true,
  "data": [
    {
      "record": { "...raw source record..." },
      "mapped": {
        "core": { "post_title": "...", "post_status": "publish" },
        "meta": { "sku": "ABC-123" },
        "tax":  { "category": ["News"] },
        "title": "...",
        "content": "...",
        "warnings": ["unknown_transform:foo"]
      }
    }
  ]
}
```

**Errors:**
- 422 `type_required` — missing `source_type`.
- 422 `mapping_required` — missing/empty `mapping`.
- 422 `entity_type_required` — missing `entity_type`.
- 422 `file_resolution_failed` — from `FileResolver`.
- 404 `unknown_type` — from `SourceFactory`.

### 4. New endpoint: `GET /transforms`

Path: `src/Api/Endpoints/TransformsEndpoint.php`. Route: `GET /flux-importer/v1/transforms`.

**Behavior:** Returns the currently registered transform names (after the `flux_importer/mapping_transforms` filter has been applied), so third-party plugins that register transforms are visible in the UI.

**Response:**
```json
{
  "success": true,
  "data": ["trim", "lowercase", "uppercase", "strip_tags", "absint", "intval", "to_bool"]
}
```

Reads from a single injected `MappingTransforms` instance.

### 5. DI wiring

`src/Plugin.php` — bind `MappingPreviewer` as a shared service (or resolved from container with `MappingTransforms` dep). Wire `PreviewMappingEndpoint` and `TransformsEndpoint` into REST registration.

## Frontend Design

### Mapping state shape

`mapping` state (kept in `useCreateImport`) mirrors the backend contract:

```js
mapping = {
  title_source: 'title',
  content_template: 'By {author}. {body}',
  unique_fields: ['sku'],
  // regular rules
  'title':    { field: 'post_title',   transform: 'trim' },
  'body':     { field: 'post_content', transform: '' },
  'category': { field: 'tax_category', transform: '' },
  'sku':      { field: 'meta_sku',     transform: 'trim' },
}
```

Reserved keys and rule keys share one object namespace — matches backend `walkRules` expectations exactly.

### Row-editor intermediate shape

`MappingRulesEditor` internally works on a list of rows for React-key stability:

```js
rules = [
  { id: 'r-abc123', source: 'title', destination: 'post_title', transform: 'trim' },
  ...
]
```

Conversion happens at the editor boundary:
- **Object → list on mount / when `mapping` prop changes:** skip reserved keys (`title_source`, `content_template`, `unique_fields`, `filters`, `filter_logic`); every remaining key becomes one row.
- **List → object on edit:** collapse duplicate `source` keys (last-write-wins, matching backend semantics); merge with existing reserved keys from parent `mapping`.

### Components (all under `assets/admin/js/create-import/components/`)

#### `SourceFieldPicker.jsx`
Reusable `<select>` (with datalist fallback for free-text) of flattened source-field paths.
- Props: `value`, `onChange`, `fields`, `disabled`, `id`, `placeholder`.
- Emits raw string.

#### `DestinationFieldPicker.jsx`
Two-part control emitting a single prefixed string (`post_title`, `meta_sku`, `tax_category`).
- Props: `value`, `onChange`, `entityType`, `postType`, `id`.
- Renders "kind" `<select>` (Core / Custom meta / Taxonomy) then secondary:
  - Core → `<select>` of hard-coded core fields per `ENTITY_CORE_FIELDS[entityType]` (mirrors `ImportEngine::PREFIXES`).
  - Custom meta → free `<input>` where user types key; component prefixes `meta_`.
  - Taxonomy → `<select>` populated via existing `useTaxonomies(postType)` hook (only shown when `entityType === 'post'`).
- Value parses `post_*` / `user_*` / `term_*` → Core; `meta_*` → Custom meta; `tax_*` → Taxonomy.

Hard-coded `ENTITY_CORE_FIELDS`:
```js
{
  post: ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_name'],
  user: ['user_login', 'user_email', 'user_pass', 'user_url', 'user_registered', 'display_name'],
  term: ['term_name', 'term_slug', 'term_description'],
}
```

#### `MappingRuleRow.jsx`
One row: `SourceFieldPicker` + `→` label + `DestinationFieldPicker` + transform `<select>` + remove button.
- Props: `rule`, `fields`, `transforms`, `entityType`, `postType`, `onChange(nextRule)`, `onRemove()`.
- Row-level `onChange` emits the full next rule object (`{id, source, destination, transform}`).

#### `MappingRulesEditor.jsx`
Wraps rows list + "Add mapping" button.
- Props: `rules`, `fields`, `transforms`, `entityType`, `postType`, `onChange(nextRules)`.
- Single-`onChange` array pattern (Slice I/J convention).
- If `rules.length === 0`, renders one blank row automatically.

#### `TitleSourcePicker.jsx`
Single `SourceFieldPicker` bound to `mapping.title_source`.

#### `ContentTemplateEditor.jsx`
`<textarea>` bound to `mapping.content_template` + helper text listing discovered source-field placeholders (`{field.name}`).

#### `UniqueFieldsPicker.jsx`
Checkbox list of discovered source fields, bound to `mapping.unique_fields` (array).

#### `MappingPreview.jsx`
Empty / loading / error / "Preview of N of M records" + per-record `<pre>` blocks: raw source record beside mapped output. Warnings section per record if `mapped.warnings.length > 0`.
- Container: `<pre data-testid="mapping-preview-record-{i}">`.

### Shared hooks (`assets/admin/js/shared/`)

#### `useSourceFields.js`
POSTs `/preview-records` with `limit: 25`, `sourceConfig`, filters. Flattens each returned record's leaf paths (dot-joined for nested keys, `[]`-suffixed for lists) into a `Set`, sorts alphabetically. Returns `{ fields, isLoading, error }`.
- Runs on mount and on `[sourceConfig, filters, filterLogic]` changes.
- Slice H cancellation pattern.

**Flattening rules:**
- Plain scalar → key.
- Nested object → recurse with `parent.child` key.
- List of scalars → `parent` (single entry).
- List of objects → `parent[].child` recurse.

#### `useTransforms.js`
GETs `/transforms` once. Returns `{ transforms, isLoading, error }`.
- Slice H cancellation pattern.
- On error, consumer falls back to hard-coded 7 defaults.

#### `useMappingPreview.js`
Lazy POST to `/preview-mapping`. Returns `{ preview, isLoading, error, run }`.
- `run()` is idempotent; latest call wins (cancels prior in-flight via `useRef` flag).
- Slice H cancellation pattern.

### `MappingStep.jsx` orchestrator

Empty-state guard first:
```js
function isRunnable( sourceConfig ) {
    const type = sourceConfig?.type ?? '';
    if ( type === 'api' )  return !! sourceConfig.url;
    if ( type === 'file' ) return !! sourceConfig.file_id;
    return false;
}
```

If `!isRunnable(sourceConfig) || !destinationType`, render:
> "Complete steps 2 and 4 first — this step needs a runnable source and a chosen destination."

Otherwise:
1. `useSourceFields(sourceConfig, filters, filterLogic)` → `{fields, isLoading, error}` (sample-fetch error rendered in `role="alert"`).
2. `useTransforms()` → `{transforms, ...}` (falls back to hard-coded defaults on error).
3. `useMappingPreview()` → `{preview, isLoading, error, run}`.
4. Renders:
   - `<TitleSourcePicker />`, `<ContentTemplateEditor />`, `<UniqueFieldsPicker />`
   - `<MappingRulesEditor />`
   - `<MappingPreview />`
5. 300ms-debounced `run()` on `[mapping, entityType, postType, taxonomy, sourceConfig, filters, filterLogic]`. Same debounce constant as Slice J.

### `useCreateImport.js` extensions

- New state: `mapping` (object), default `{}`.
- New setter: `updateMapping(next)` — whole-object replacement (Slice I/J convention).
- `saveAsDraft()` payload rewrite:

```js
{
  name,
  description,
  status: 'draft',
  source_type: sourceConfig.type || '',
  source_config: sourceConfig,
  entity_type: destinationType || 'post',
  post_type: 'post' === entityType ? postType || '' : '',
  unique_field: '',
  field_mapping: {
    ...mapping,
    filters,
    filter_logic: filterLogic,
  },
  settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
}
```

Removes top-level `filters` / `filter_logic`. Existing Slice J `saveAsDraft` test updated to assert the new envelope.

### `CreateImportPage.jsx`

`propsForStep(4)` (Mapping is `currentStep === 4`) returns:
```js
{
  sourceConfig, filters, filterLogic,
  destinationType, postType, taxonomy,
  mapping, updateMapping,
}
```

## Data Flow

1. User reaches Step 5. Empty-state guard passes.
2. `useSourceFields` fires → discovers fields (25-record sample).
3. `useTransforms` fires → populates transform dropdown.
4. Any user edit (row, title source, content template, unique fields, transform) → `updateMapping(nextMapping)`.
5. `MappingStep` runs 300ms-debounced `useMappingPreview.run()`.
6. `MappingPreview` renders side-by-side source + mapped for first 3 records.
7. User navigates back or clicks Save Draft → `saveAsDraft()` sends corrected payload (filters inside `field_mapping`, `entity_type` top-level).

## Error Handling

| Condition | UX |
|---|---|
| `!isRunnable(sourceConfig) \|\| !destinationType` | Empty-state message; no hooks fire. |
| Zero source records returned | `SourceFieldPicker` disabled with helper "No fields discovered yet." Editor still lets user add empty rows. |
| Source-fields fetch fails | `role="alert"` box above editor. Pickers empty. |
| Transforms fetch fails | Dropdown falls back to hard-coded 7 defaults. No user-visible error. |
| Preview fetch fails | `role="alert"` inside `MappingPreview`. |
| Unknown transform selected | `mapped.warnings[]` from backend → rendered in preview per record. |
| Unknown destination string | Same — `mapped.warnings[]` surfaces `unknown_destination:foo`. |
| Duplicate source field across rows | Silent last-write-wins (matches backend object semantics). |
| Component unmount mid-request | `useRef` flag guards every setter after `await`. |

## Testing Strategy

### PHP

- **`MappingPreviewerTest`** — per entity type (post/user/term): core walk, meta walk, tax walk (post only), transform application, warning emission (unknown transform, unknown destination), reserved-key skip, title from `title_source` fallback + explicit `post_title` rule precedence, content from `content_template` + fallback to `post_content` rule.
- **`ImportEngineTest`** — existing suite continues to pass after refactor. Regression protection for the `MappingPreviewer` extract.
- **`PreviewMappingEndpointTest`** — 200 with mapped output; 422 on missing `type`, `mapping`, `entity_type`; 404 on unknown type; filter integration reduces record count.
- **`TransformsEndpointTest`** — returns 7 defaults; `flux_importer/mapping_transforms` filter additions appear in response.
- **`ImportersEndpointTest`** — new test: POST `/importers` with `entity_type: 'term'` persists to `find()`.

### JS

- **Component units:** `MappingRuleRow`, `MappingRulesEditor`, `SourceFieldPicker`, `DestinationFieldPicker`, `TitleSourcePicker`, `ContentTemplateEditor`, `UniqueFieldsPicker`, `MappingPreview`.
- **Hook units:** `useSourceFields.test.js` (flattening logic edge cases, cancellation), `useTransforms.test.js`, `useMappingPreview.test.js` (Slice H cancellation, `run()` idempotence).
- **`MappingStep.test.jsx`** — empty-state renders when source not runnable or destination missing; happy path renders editor + fires preview after debounce; auto-adds first empty row; sample-fetch error in `role="alert"`.
- **`useCreateImport.test.js`** — extended for `mapping` + `updateMapping`. New test asserts `saveAsDraft` payload has `field_mapping.filters` / `field_mapping.filter_logic` (moved from top-level) and top-level `entity_type`. Existing Slice J filter test is updated for the new envelope.
- **`CreateImportPage.test.jsx`** — Step 5 prop-bag test.

### Anti-flake conventions (Slice H/I/J alignment)

- Anchored regex (`/^add mapping$/i`, `/^remove$/i`).
- `useId()` + sibling `<label htmlFor>` for all inputs.
- `mockHook({currentStep:4})` fixture pattern for `CreateImportPage` tests.
- All UI strings wrapped in `__()`; translator comments as JS line comments inside `sprintf()` when needed.

## Acceptance Criteria

1. `MappingStep` is no longer a stub. Wizard Step 5 renders reserved panels, rules editor, and preview.
2. `POST /preview-mapping` and `GET /transforms` endpoints registered and covered by PHP unit tests.
3. `MappingPreviewer` service is the single source of truth for mapping walk logic; `ImportEngine` delegates to it. Existing `ImportEngineTest` still green.
4. `entity_type` in `POST /importers` payload persists (WRITABLE fix + regression test).
5. `saveAsDraft` sends `field_mapping.filters` / `field_mapping.filter_logic` (moved from top-level) and top-level `entity_type`.
6. All gates green: `composer test`, `composer phpstan`, `composer style:check`, `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.
7. No AI attribution in any commit message or PR body.
