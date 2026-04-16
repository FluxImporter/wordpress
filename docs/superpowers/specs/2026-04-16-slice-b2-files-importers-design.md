# Slice B2 — Files + Importer CRUD + Detection/Preview Endpoints — Design

**Date:** 2026-04-16
**Branch:** `slice-b2-files-importers` (based on `slice-a-foundations` after B1 merge)
**Source of truth:** `RECREATE_PROMPT.md` §3 (DB schema), §4 (endpoints), §15 (WP APIs), §20 (permissions). This doc only covers decisions NOT fixed there.

## Scope

Persistence + HTTP surface for the importer lifecycle up to the point of running. Slice D (runner) will add the execution endpoints on top of this.

- `src/Storage/Repositories/ImporterRepository.php` — CRUD on `{$wpdb->prefix}fluximporter_importers`
- `src/Storage/Repositories/FileRepository.php` — CRUD on `{$wpdb->prefix}fluximporter_files`
- `src/Storage/Repositories/LogRepository.php` — CRUD on `{$wpdb->prefix}fluximporter_logs` (repository only, no endpoints yet)
- `src/Storage/FileResolver.php` — translates `{file_id: N}` → `{path: '/abs/…'}` in source config
- `src/Core/Uuid.php` — UUIDv4 via `random_bytes`
- `src/Core/ImporterValidator.php` — schema validation for `draft → published`
- `src/Detectors/*` — record-path detection contract + registry + factory + 5 default detectors
- `src/Api/Endpoints/ImportersEndpoint.php`, `FileUploadEndpoint.php`, `FileDeleteEndpoint.php`, `DetectRecordPathEndpoint.php`, `PreviewRecordsEndpoint.php`

## Decisions (not in `RECREATE_PROMPT.md`)

### Importer lifecycle (lax create, strict publish)

`POST /importers` requires only `name`. Saves with `status = 'draft'`, a fresh UUIDv4 `id`, and whatever partial config was sent. `PUT /importers/{id}` patches any subset of fields on a draft.

Promoting `draft → published` (either via `PATCH {status: 'published'}` or a dedicated `POST /importers/{id}/publish`) runs `ImporterValidator::validateForPublish`, which requires:

- `source_type` ∈ registered types (via `SourceRegistry::getSources()`)
- `source_config` present and `SourceFactory::create($type, $config)->validate() === true`
- `field_mapping` non-empty array
- `post_type` present
- `unique_field` present

Validation failures return `422 Unprocessable Entity` with a field-keyed error map (`{field_mapping: 'required', source_config: 'invalid'}`). Once published, subsequent PATCH/PUT can still edit — validation re-runs on each write that keeps `status = 'published'`.

### Detection is a first-class, extensible contract

Record-path detection works the same way across all source types, including third-party ones. We mirror the B1 source registry/factory pattern:

```php
interface RecordPathDetectorInterface
{
    /**
     * @param array<string, mixed> $config  Source config (after FileResolver::resolve)
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array;
}
```

Two new public filters, parallel to B1:

| Filter | Purpose |
|--------|---------|
| `flux_importer/detectors` | Extend/override the default type → class map |
| `flux_importer/detector_class` | Substitute the class at resolution time (signature matches `flux_importer/source_class`) |

Default map: `{api => ApiRecordDetector, file => FileRecordDetector, xml => XmlRecordDetector, csv => CsvRecordDetector}`. `DetectorFactory::create(type, config)` resolves via the filter, instantiates, throws `DetectorFactoryException` on unknown/invalid class (same pattern as `SourceFactoryException`).

`JsonRecordDetector` is an internal helper (not in the type map — there is no top-level `json` source type in B1's `SourceRegistry`). It is invoked by `FileRecordDetector` (when `file_type === 'json'`) and `ApiRecordDetector`.

Third-party sources register a detector via the filter; the core endpoint (`POST /detect-record-path`) routes transparently to their class.

### Detector algorithm (repeated-element heuristic)

Used by both `XmlRecordDetector` and `JsonRecordDetector`:

1. Walk the parsed tree depth-first.
2. At each node whose children form a list of ≥2 similarly-shaped items, emit a candidate:
   - `path` = XPath (XML) or dot-path (JSON) to the node
   - `sample_count` = number of repeating children
   - `sample_keys` = keys/attributes of the first child (for UI preview)
3. Rank by `sample_count` descending; cap at 10 candidates.

"Similarly-shaped" = same tag name (XML) or same top-level key set (JSON).

`CsvRecordDetector` returns `[]` — no detection needed; the UI reads `CsvSource::getMetadata()['fields']` directly. `FileRecordDetector` dispatches to the Xml/Json/Csv detector by `file_type`. `ApiRecordDetector` issues ONE probe request (auth + first page only), hands the body to `JsonRecordDetector`.

### Preview is separate from detection

`POST /preview-records {type, config, limit?}` constructs the source via `SourceFactory` (after `FileResolver::resolve`) and returns `array_slice($source->fetch(), 0, $limit)`. Default limit = 10; max = 100 (hard-capped in the endpoint).

This keeps the detect endpoint cheap (candidates only) and the preview endpoint focused (user has already picked a path).

### File upload constraints

- **MIME allowlist (strict):** `application/json`, `text/xml`, `application/xml`, `text/csv`, `application/csv` — plus extension check (`.json|.xml|.csv`).
- **Size cap:** respect `wp_max_upload_size()`.
- **Storage:** `wp-content/uploads/flux-importer/{file_id}-{sha256-first-12}.{ext}`. Original filename preserved in the `name` column; sanitized + hashed for on-disk safety.
- **Delete:** `DELETE /files/{id}` removes the DB row AND the disk file via `wp_delete_file`. No cascade into importers that reference it — importers just break at preview/run time if the file is gone (`FileResolver` throws).

### File reading stays on `file_get_contents`

We keep `FilesystemReader` using `file_get_contents` (the Slice B1 deviation from §15). The write path (uploads) uses the real WP API: `wp_handle_upload` on ingest, `wp_delete_file` on removal. Revisit the reader when Slice E ships an admin context that guarantees `WP_Filesystem` availability.

### UUID generation

`Uuid::v4()` uses `random_bytes(16)` with byte manipulation per RFC 4122. No dependency on `ramsey/uuid`.

### Testing infrastructure — `$wpdb` stub

Tests continue to run without a real WordPress. `tests/wp-classes.php` gains a minimal `wpdb` stub with an in-memory rows array per table. Supported operations:

- `$wpdb->prepare($sql, ...$args)` — returns the sprintf-style rendered SQL (the stub just needs the shape, not real escaping)
- `$wpdb->insert($table, $data, $format)` — appends to the table; assigns `insert_id`
- `$wpdb->update($table, $data, $where, ...)` — row match via `$where` key/value pairs
- `$wpdb->delete($table, $where, ...)` — row match via `$where`
- `$wpdb->get_row($query, ARRAY_A)` — regex-parses `SELECT * FROM {t} WHERE {col} = '{val}'`
- `$wpdb->get_results($query, ARRAY_A)` — same for SELECT-many
- `$wpdb->get_var($query)` — scalar first-column first-row

**Not supported (intentional):** JOINs, aggregates, ORDER BY/LIMIT, transactions, charset. Repositories must keep SQL boring; pagination happens in PHP after fetch. If a query is too complex for the stub, simplify the query before extending the stub.

### Permissions

All endpoints use `BaseEndpoint::checkPermission` from Slice A (filter: `flux-importer/user/can-manage-options`, default capability: `manage_options`). No per-endpoint overrides in B2.

### File resolution in source config

`FileResolver::resolve(array $config): array`:

- If `$config` has `file_id` and not `path`: look up `FileRepository::find($config['file_id'])`. If found, set `$config['path'] = $row['path']` and `unset($config['file_id'])`. If not found, throw `FileResolverException`.
- If `$config` has `path` already: return unchanged.
- If neither: return unchanged (API sources and similar).

Endpoints (`DetectRecordPathEndpoint`, `PreviewRecordsEndpoint`, and eventually the runner) call `FileResolver::resolve` BEFORE `SourceFactory::create` / `DetectorFactory::create`.

## Acceptance

- `composer test` — expect ~130+ tests after B2 (B1 ended at 70)
- `composer phpstan` — level 8 green
- `composer style:check` — Itineris clean
- Round-trip integration test: `POST /files` → `POST /detect-record-path` → `POST /preview-records` → `POST /importers` → `PATCH /importers/{id}` → `POST /importers/{id}/publish` all succeed on a sample XML fixture
- Both new detector filters (`flux_importer/detectors`, `flux_importer/detector_class`) fire with expected signatures (verified via tests)
- `Plugin::registerCoreServices` exposes `ImporterRepository`, `FileRepository`, `LogRepository`, `FileResolver`, `DetectorFactory`, `DetectorRegistry`, `ImporterValidator`, and all 5 endpoints

## Out of Scope (explicit)

- Log HTTP endpoints (repo ships; endpoints land in Slice D with the runner)
- Chunked pipeline / progress reporting (Slice D)
- `RecordFilter` + filter preview endpoint (Slice C)
- `FieldMappingSuggester` / AI copilot (Slice H)
- Excel source (not in `RECREATE_PROMPT.md`; pending explicit request)
- WP-CLI commands (Slice F)
- Admin UI / React app (Slice E)
- Settings / general plugin config (Slice E)
- Switching `FilesystemReader` to `WP_Filesystem` (Slice E revisit)

## Risks / Open Questions

- **`$wpdb` stub richness.** Keeping SQL boring is the mitigation. If B2 repositories grow queries that don't fit the stub, the first move is to simplify — not to extend the stub. Flag as code review concern.
- **File cleanup on importer delete.** Files can be shared across importers, so deletes don't cascade. A published importer whose file was deleted will fail at preview/run with `FileResolverException`. The admin UI (Slice E) will surface this; for now, the error message is clear.
- **MIME detection reliability.** `wp_check_filetype` uses extension + magic bytes. Treat the allowlist as defense in depth, not security.
- **Detector probe requests (ApiRecordDetector).** One request per detect call. If the API is slow or rate-limited, detection may time out. We accept this cost; caching probe responses is out of scope.
