# Slice I — Wizard Step 2 (Configure Source) — Design

**Date:** 2026-06-10
**Branch:** `slice-i-wizard-configure-source` (based on `main`; depends on Slices A–H, all merged).
**Source of truth:** `RECREATE_PROMPT.md` §14 (wizard step components — `ApiSourceConfig`, `FileSourceConfig`) and §6 (REST endpoints `files`, `files/{id}`, `preview-records`, `detect-record-path`). This doc only covers Step 2 with the API + File variants; XML and CSV variants are deferred to a future slice.

## Scope

Replace the "Coming soon" stub in Step 2 (Configure data source) with two working source-config forms. Which form renders is driven by Slice H's `sourceConfig.type`:

- `'api'` → `<ApiSourceConfig>` — inputs for URL / method / headers / body, plus a "Test connection" button that calls `POST preview-records` and displays the first record inline.
- `'file'` → `<FileSourceConfig>` — drag-and-drop dropzone that uploads to `POST files`, shows a file summary card, auto-calls `POST detect-record-path` to capture the record path silently, and provides a "Preview" button that calls `POST preview-records`.
- `'xml'` / `'csv'` → "Coming soon — choose API or File for now" placeholder with a hint to go back to Step 1.
- `''` (no type picked) → "Pick a source type in Step 1 first" hint.

The picked values thread into `useCreateImport.sourceConfig` and `saveAsDraft` POSTs the full config object so the importer row carries it. The wizard still has free navigation (no step-level validation), and Save-and-Run remains disabled.

After this slice, the wizard has 3 of 5 real step bodies (Steps 1, 2, 4). Steps 3 (Filters) and 5 (Mapping) remain stubs.

**New files (JS):**

- `assets/admin/js/create-import/components/ApiSourceConfig.jsx` — URL input, method select, headers editor, body textarea, "Test connection" button + inline result panel.
- `assets/admin/js/create-import/components/FileSourceConfig.jsx` — dropzone, file summary card, "Preview" button + inline result panel.
- `assets/admin/js/create-import/components/HeadersEditor.jsx` — list of `{key, value}` rows with Add / Remove buttons. Controlled by parent.
- `assets/admin/js/create-import/components/RecordPreview.jsx` — renders `{records, isLoading, error}`: loading spinner, `role="alert"` on error, or "Found N records" + first-record `<pre>` JSON when populated.
- `assets/admin/js/shared/usePreviewRecords.js` — hook returning `{records, isLoading, error, run}`. Lazy — `run({type, config, limit})` triggers the POST.
- `assets/admin/js/shared/useFileUpload.js` — hook returning `{result, isUploading, error, upload, reset}`. `upload(File)` POSTs multipart to `files`; `reset()` clears state without DELETE.
- `assets/admin/js/shared/useDetectRecordPath.js` — hook returning `{detected, isDetecting, error, run}`. `run({type, config})` POSTs to `detect-record-path` and returns the suggested path.

**New PHP tests:** none (no backend changes).

**New Jest tests:**

- `assets/admin/js/__tests__/HeadersEditor.test.jsx` — renders existing rows, "Add header" appends an empty row, per-row remove fires the callback, edits propagate via the `onChange(headers)` array.
- `assets/admin/js/__tests__/RecordPreview.test.jsx` — loading spinner state, alert when error, "Found N records" + first record JSON when populated, empty initial state ("Click Test connection / Preview to fetch a sample").
- `assets/admin/js/__tests__/ApiSourceConfig.test.jsx` — renders form pre-filled from `sourceConfig` prop, typing URL fires `updateSourceConfig({url})`, changing method fires `updateSourceConfig({method})`, headers edits fire `updateSourceConfig({headers})`, body textarea disabled when method is GET, "Test connection" click invokes `usePreviewRecords.run` with the right payload, result panel renders below.
- `assets/admin/js/__tests__/FileSourceConfig.test.jsx` — empty state shows dropzone, simulated file selection calls `useFileUpload.upload`, after upload resolves the summary card renders (filename / size / type / Remove button), Remove triggers `DELETE files/{id}` and clears state, "Preview" button calls `usePreviewRecords.run` with `{type:'file', config:{file_id, file_type}}`.
- `assets/admin/js/__tests__/ConfigureSourceStep.test.jsx` — type `'api'` mounts `ApiSourceConfig`; type `'file'` mounts `FileSourceConfig`; type `'xml'` or `'csv'` mounts the "Coming soon" placeholder; empty type mounts the "Pick a source type" hint.
- `assets/admin/js/__tests__/usePreviewRecords.test.js` — mocks `restClient`, asserts POST path `preview-records`, payload `{type, config, limit}`, loading/error/data transitions, cancellation flag prevents stale `setRecords` after unmount.
- `assets/admin/js/__tests__/useFileUpload.test.js` — mocks `restClient`, asserts multipart POST to `files`, loading/error/data transitions, `reset()` clears state.
- `assets/admin/js/__tests__/useDetectRecordPath.test.js` — mocks `restClient`, asserts POST path `detect-record-path`, payload `{type, config}`, returns detected path string.

**Modified JS source:**

- `assets/admin/js/create-import/hooks/useCreateImport.js` — add `updateSourceConfig(partial)` setter that merges arbitrary fields into `sourceConfig`. Modify `setSourceType` to reset all sourceConfig fields except `type` (so toggling API → File doesn't leave stale URL/method/headers/body in state). Extend `saveAsDraft` to pass the full `sourceConfig` object as `source_config` in the POST payload (top-level alongside `source_type`).
- `assets/admin/js/create-import/CreateImportPage.jsx` — in `propsForStep`, return Step 2's prop bag: `{sourceConfig, updateSourceConfig, fileId}`. Keep all other steps unchanged.
- `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` — replace the "Coming soon" stub with the orchestrator that picks the variant by `sourceConfig.type`.
- `assets/admin/js/shared/restClient.js` — add a `postMultipart(path, formData)` helper (or extend `post` to detect `FormData` and skip the JSON content-type header).

**Modified Jest tests:**

- `assets/admin/js/__tests__/useCreateImport.test.js` — new assertions for `updateSourceConfig` merging behavior, `setSourceType` resetting non-`type` sourceConfig fields, and the extended `saveAsDraft` payload (asserts `source_config` is sent).
- `assets/admin/js/__tests__/CreateImportPage.test.jsx` — extended to assert Step 2 receives `{sourceConfig, updateSourceConfig, fileId}`.
- `assets/admin/js/__tests__/restClient.test.js` — new assertions for `postMultipart` (FormData body, no `Content-Type` header so browser sets the boundary automatically).

## Decisions (not in `RECREATE_PROMPT.md`)

### `updateSourceConfig` instead of per-field setters

§14 doesn't dictate the setter shape. Per-field setters (`setUrl`, `setMethod`, `setHeaders`, `setBody`, `setFileId`, `setFileType`) would mean 6+ new hooks and 6+ new `propsForStep` entries — every new source field adds a new setter. Instead Slice I exposes a single `updateSourceConfig(partial)` that merges into `sourceConfig` via the functional setter pattern Slice H established. The orchestrator (`ConfigureSourceStep`) passes the same `updateSourceConfig` callback to both variants; each variant calls it with the keys it owns.

Alternative considered: `setSourceConfig(newWhole)` — rejected because variants would need to read the current `sourceConfig` to build the next one, which forces them to be aware of fields they don't own.

### Resetting `sourceConfig` on type change

If the user picks API, types a URL, then goes back to Step 1 and picks File, the stale URL/method/headers/body stay in state. They're hidden by the variant guard but they ship in the `saveAsDraft` payload — confusing for the backend and a future debugging pitfall.

`setSourceType(type)` now replaces `sourceConfig` with `{type}` (just the type, no other keys). The user accepts a small UX cost — switching back to API loses their URL — in exchange for a clean payload.

### Headers as `Array<{key, value}>` in state, object at the boundary

The UI uses an array of `{key, value}` rows because the user can add empty rows mid-edit (typing a key without a value yet) and ordering matters for testability. But the source layer in PHP (`ApiSource`) expects headers as a `record<string, string>` map.

Convert at the wizard boundary inside `ApiSourceConfig` when calling `usePreviewRecords.run`:

```js
const headersMap = Object.fromEntries(
    sourceConfig.headers
        .filter((h) => h.key.trim() !== '')
        .map((h) => [h.key, h.value])
);
```

Then send `{type: 'api', config: {...sourceConfig, headers: headersMap}, limit: 3}`. The `sourceConfig` stored in state keeps the array form; the payload sent to the backend uses the map. `saveAsDraft` does the same conversion before POSTing. Documented in `ApiSourceConfig.jsx` with a one-line comment because it's a non-obvious boundary translation.

If the user enters a duplicate header key, the later row wins (object key overwrite). No UI warning this slice.

### Auto-detect record path silently

When a file uploads, `FileSourceConfig` automatically calls `useDetectRecordPath.run({type: 'file', config: {file_id}})`. The returned path goes into `sourceConfig.element_path` (XML) or `sourceConfig.data_path` (JSON) depending on `file_type`. The user sees no UI for editing it; the backend already accepts both keys per `FileSource`'s dual-config aliases.

If detection fails, the field stays empty. Preview will still work for top-level arrays / root-records. Manual path editing is deferred to a polish slice.

### "Test connection" / "Preview" buttons trigger preview-records

Both buttons call the same `POST preview-records` endpoint with `limit: 3`. The button label differs by context ("Test connection" for API, "Preview" for File) so the user understands the action. The result panel renders identically: "Found N records" + first record as pretty-printed JSON in a `<pre>`.

The buttons are disabled while pending; the result panel shows a spinner. On success it shows the count + JSON. On failure it shows an alert with the error message. Re-clicking the button retries.

### Free navigation, no step-level validation

Slice G's free-navigation rule still holds. The user can go from Step 2 back to Step 1 without clicking Test/Preview. They can also advance past Step 2 with empty config — Save-as-Draft accepts incomplete configs. Save-and-Run gating is a future slice.

### Save-as-Draft payload shape

The POST `/wp/v2/fluximporter/importers` payload becomes (compared to Slice H):

```json
{
  "name": "Products",
  "description": "Legacy API products",
  "status": "draft",
  "source_type": "api",
  "source_config": {
    "type": "api",
    "url": "https://example.com/api/products",
    "method": "GET",
    "headers": { "Authorization": "Bearer abc" },
    "body": ""
  },
  "entity_type": "post",
  "post_type": "page",
  "settings": {}
}
```

For File: `source_config: {type: 'file', file_id: 42, file_type: 'xml', element_path: 'product'}`. For empty/coming-soon types: `source_config: {type: ''}` (or the user's incomplete state).

Backend already accepts `source_config` via Slice B2's `ImporterRepository::create()` (it's a JSON column). No PHP changes needed.

### File upload uses multipart, not JSON

`POST /files` expects multipart form data with a `file` field. `restClient.post()` currently JSON-encodes the body. Slice I adds `postMultipart(path, formData)`:

```js
postMultipart(path, formData) {
    return apiFetch({
        path: this.fullPath(path),
        method: 'POST',
        body: formData, // FormData — apiFetch will set the right Content-Type with boundary
    }).then((r) => this.unwrap(r));
}
```

No JSON header — browsers compute the multipart boundary automatically. The existing envelope unwrap (from Slice H) still applies to the response.

### Dropzone implementation

A plain `<input type="file">` styled to look like a dropzone, plus a wrapper `<div>` with `onDragOver`/`onDrop` handlers that forward the dropped file to the same handler. No third-party drag-drop library — keeps the bundle small and matches §14's "minimal dependencies" preference.

The dropzone accepts a single file. Multi-file upload is not in scope. File-type whitelist is enforced server-side by `FileUploadEndpoint` — the UI sends whatever the user picks and shows the server error if rejected.

### Cancellation pattern in hooks

`usePreviewRecords`, `useFileUpload`, and `useDetectRecordPath` all follow Slice H's `usePostTypes` pattern: a `cancelled` flag in the IIFE, every setter guarded. Important here because file uploads can take seconds and the user might unmount the step (back-button, tab switch) mid-flight.

## Acceptance

- Step 2 with `sourceConfig.type='api'` renders the API form (URL, method, headers editor, body textarea).
- Body textarea is disabled when method is GET, enabled when method is POST.
- "Test connection" click POSTs to `preview-records` with `{type:'api', config:{url, method, headers (as map), body}, limit:3}`. Result panel renders "Found N records" + first record JSON on success; alert on failure.
- Step 2 with `sourceConfig.type='file'` renders the dropzone.
- Clicking the dropzone (or dropping a file) POSTs multipart to `files`, the summary card renders with filename / size / file_type / Remove button.
- Auto-detect fires after upload, populating `sourceConfig.element_path` or `data_path` silently. No UI for it.
- Remove button calls `DELETE files/{id}` and clears `file_id` / `file_type` / detected path from state.
- "Preview" button on file form POSTs to `preview-records` with `{type:'file', config:sourceConfig, limit:3}`. Same result panel as API.
- Step 2 with `sourceConfig.type='xml'` or `'csv'` renders "Coming soon — choose API or File for now."
- Step 2 with `sourceConfig.type=''` renders "Pick a source type in Step 1 first."
- `setSourceType` resets sourceConfig to `{type}` only (no stale fields from previous type).
- Save-as-Draft POSTs include `source_config` (full object).
- All gates green: `composer test`, `composer phpstan`, `composer style:check`, `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.

## Out of Scope (explicit)

- XML and CSV source-config variants. They share the file dropzone shape but add format-specific path-selector UI (XPath builder, CSV delimiter / encoding / header-row toggle). Future slice.
- Auth dropdown (Basic / Bearer / API key). Users can manually type `Authorization` headers in the headers list for now.
- Pagination config (offset / cursor / next-page-link extraction). Single-page API only.
- Manual record-path editing UI on file sources. Auto-detected silently.
- "Replace file" workflow when one is already attached. User must Remove + Re-add.
- Drag-and-drop progress bar or animations. Plain "Uploading…" text.
- Result-panel pagination (showing more than the first record).
- Step-level validation gating Next.
- Save-and-Run enablement.
- Edit-mode hydration (loading an existing importer's sourceConfig into the form). Future slice.
- AI affordances (`detect-setup` button). Wait for AI Copilot slice.

## Risks / Open Questions

- **Headers map duplicate keys.** If the user enters `Authorization` twice with different values, the second wins after `Object.fromEntries`. Acceptable for this slice; document in headers editor with no UI warning. Mitigation if it becomes a pain: switch backend to accept an array form (it doesn't today).
- **File upload concurrency.** User drops file A, then immediately drops file B before A's upload resolves. `useFileUpload`'s `cancelled` flag handles the unmount case but not the back-to-back case in the same mount. Mitigation: disable the dropzone while `isUploading === true`. Documented in the dropzone component.
- **Auto-detect failure silently swallowed.** If `detect-record-path` returns an error, `sourceConfig.element_path` stays empty and the user has no UI feedback. They'll discover it when "Preview" returns 0 records. Acceptable for this slice — manual path UI is deferred. Mitigation: future polish slice surfaces detection failure as a non-blocking notice.
- **Test connection on bad URL.** A malformed URL or 4xx response shows the error in the result panel. Long timeouts (slow API) show the spinner indefinitely — no client-side timeout this slice. `apiFetch` doesn't enforce one by default. Acceptable risk; mitigation deferred.
- **`source_config` payload pre-existing in Slice H.** Slice H's `saveAsDraft` already had `sourceConfig` in state but didn't send it (only `source_type`). Slice I extends the POST to include `source_config`. Verify the importer row reads it back correctly when MainPage loads — `ImporterRepository::find()` should rehydrate the JSON. (Quick sanity check during execution; not a Slice I task.)
- **Headers state shape change is breaking.** Slice H stored `sourceConfig.headers` as nothing (it wasn't set). Slice I introduces `headers: []` (array). No migration risk because no production data exists yet, but the Jest test for `setSourceType` resetting needs to assert the new shape: `{type: 'api'}` (no `headers` key) → after user adds a row, `{type: 'api', headers: [{key:'', value:''}]}`.
- **Body textarea state for non-POST methods.** When method is GET the textarea is disabled. State still holds the body string (so toggling GET → POST → GET preserves the typed body). On save, `saveAsDraft` sends the body regardless of method — backend `ApiSource` ignores it for GET. Acceptable.
- **Dropzone Tailwind hover/drag-over styling.** Pure-CSS without third-party libs. Use `data-dragover="true"` attribute toggled by `onDragEnter`/`onDragLeave` handlers; Tailwind `data-[dragover=true]:bg-blue-50` applies the highlight. Test coverage for the visual state is light (jest-dom asserts the attribute, not the color).
- **Multipart upload through `apiFetch`.** `@wordpress/api-fetch` does support `FormData` bodies — but only if you don't set the `Content-Type` header (let the browser set it with the boundary). The Slice I `postMultipart` helper explicitly omits the header. Verify behavior in the Jest test with a `FormData` instance and a mocked apiFetch.
