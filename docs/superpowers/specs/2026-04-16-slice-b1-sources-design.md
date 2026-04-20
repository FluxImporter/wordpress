# Slice B1 — Sources + Registry + Factory — Design

**Date:** 2026-04-16
**Branch:** `slice-b1-sources` (based on `slice-a-foundations`)
**Source of truth:** `RECREATE_PROMPT.md` §7, §19.2. This doc only covers decisions NOT fixed there.

## Scope

Data-fetching pipeline only — no endpoints, no CRUD, no admin UI. Later slices (B2+) layer HTTP endpoints on top of this.

- `src/Sources/SourceInterface.php` — `fetch(): array`, `validate(): bool`, `getMetadata(): array`
- `src/Sources/Api/ApiSource.php` — HTTP source (GET/POST) with auth + pagination
- `src/Sources/File/FileSource.php` — reads raw path, dispatches to JsonProcessor/XmlProcessor/CsvProcessor based on `file_type`
- `src/Sources/Xml/XmlSource.php` — file-backed XML with XPath record extraction
- `src/Sources/Csv/CsvSource.php` — file-backed CSV with delimiter/enclosure/header-row
- `src/Core/SourceRegistry.php` — singleton; default source metadata + `flux_importer_import_sources` filter
- `src/Core/SourceFactory.php` — resolves PHP class via `flux_importer/source_class` filter, instantiates `new $class($config)`
- `src/Api/Services/JsonProcessor.php` — parses JSON strings/files, extracts records via dot-notation `data_path`
- `src/Api/Services/XmlProcessor.php` — parses XML, extracts records via XPath; `libxml_use_internal_errors(true)`

## Decisions (not in RECREATE_PROMPT.md)

### File-path vs. file-id indirection

B1 sources accept **raw paths** in `source_config`, not `file_id`. B2 (file repository + endpoints) will translate `file_id → path` via `FileResolver` before constructing a source. This keeps B1 self-contained and decouples sources from the files DB table.

Concretely, `FileSource`/`XmlSource`/`CsvSource` expect `source_config.path` (absolute filesystem path). `ApiSource` needs no files.

### HTTP testing stubs

Add to `tests/wp-functions.php`:
- `wp_remote_get($url, $args)` / `wp_remote_post($url, $args)` — return `$GLOBALS['wp_test_http_queue']` entries (queue popped per call), allowing multi-response tests (pagination).
- `wp_remote_retrieve_body($res)` / `wp_remote_retrieve_response_code($res)` / `wp_remote_retrieve_header($res, $header)`.
- `is_wp_error($thing)` — returns `$thing instanceof \WP_Error`.

Tests set the queue per-test; exhausting the queue returns a default 200 empty response.

### Pagination scope for B1

Two pagination types implemented:
- `page` — increments `?{param}={n}` from `1`, stops when `max_pages` reached or response empty.
- `offset` — increments `?{param}={offset}` by `limit`, stops on empty or `max_pages`.

Other types (`cursor`, `link`) deferred. The `pagination.type` switch returns config unchanged for unknown types (one-shot request).

### Auth scope for B1

Three auth modes:
- `none` (default) — no auth header
- `basic` — `Authorization: Basic base64(username:password)`
- `bearer` — `Authorization: Bearer {token}`

### Registry shape

`SourceRegistry::getInstance()->getSources(): array<string, array>` — returns the merged default + filter-extended registry. Entry shape per `RECREATE_PROMPT.md` §7:

```php
[
    'type' => 'api',
    'label' => __('REST API', 'flux-importer'),
    'icon' => 'link',
    'description' => __('Connect to any REST API', 'flux-importer'),
    'component' => 'ApiSourceConfig',
    'group' => __('Default Sources', 'flux-importer'),
]
```

Defaults keyed by `api`, `file`, `xml`, `csv`. The `flux_importer_import_sources` filter runs inside `getSources()` so extensions see the merged output.

### Factory

`SourceFactory::create(string $type, array $config): SourceInterface`.

1. Default class map: `api => ApiSource::class`, `file => FileSource::class`, `xml => XmlSource::class`, `csv => CsvSource::class`.
2. Apply `flux_importer/source_class` filter with `($class, $type, $config)` so extensions can substitute.
3. Instantiate `new $class($config)`.
4. If the class doesn't exist or doesn't implement `SourceInterface`, throw `SourceFactoryException` (new, `\RuntimeException` subclass).

### JsonProcessor / XmlProcessor responsibilities

**JsonProcessor:**
- `decode(string $json): array` — `json_decode($json, true)`, throws on invalid JSON.
- `extract(array $decoded, string $path = ''): array` — navigates dot-notation path; if result is an array of objects/records, returns it; if result is a single record, wraps in `[$result]`.

**XmlProcessor:**
- `extract(string $xml, string $xpath = '/*/*'): array` — `SimpleXMLElement` + XPath, returns array of associative arrays (recursive flatten of children/attributes).
- Wraps all parsing in `libxml_use_internal_errors(true)` ... `libxml_clear_errors()`. Throws `XmlProcessorException` on parse failure.

### File reading

B1 sources use `WP_Filesystem` per `RECREATE_PROMPT.md` §15. For tests, we add a stub: `WP_Filesystem()` returns a global mock implementing `get_contents($path)`. Production code uses the real WP API after `require_once ABSPATH . 'wp-admin/includes/file.php'`.

To keep sources testable without threading `WP_Filesystem` through constructors, we introduce a thin `FilesystemReader` service:

```php
final class FilesystemReader
{
    public function read(string $path): string;  // throws RuntimeException on failure
}
```

File sources accept an optional `FilesystemReader` constructor arg (defaulting to `new FilesystemReader()`), which tests can swap for a stub. Production default uses `file_get_contents` **only** inside `FilesystemReader` wrapped with `is_readable`/`is_file` checks — this is the one place `file_get_contents` is acceptable because it's encapsulated. WP's `WP_Filesystem` will be swapped in later once the admin context is available (Slice E). Slice B1 needs file reading from the REST context where `WP_Filesystem` may not be initialised anyway.

This is a small, documented deviation from §15. Marked in the slice PR description for reviewer awareness.

### Out of scope (explicit)

- `FileResolver` / `FileRepository` — Slice B2
- `ImporterRepository` / `ImportersEndpoint` — Slice B2
- `FileUploadEndpoint` / `XmlProcessingEndpoint` — Slice B2
- `RecordFilter` / filter preview endpoint — Slice C
- `ElementDetector` (XPath candidate discovery) — B2
- `FieldMappingSuggester` / AI — Slice H

## Acceptance

- All 9 new source/service classes TDD'd with unit tests
- `composer test` green (expect ~45+ tests total after B1)
- `composer phpstan` green at level 8
- `composer style:check` clean
- The `SourceFactory` round-trip test passes: given `type='api'` + `config`, returns a configured `ApiSource`.
- `flux_importer_import_sources` and `flux_importer/source_class` filters fire with expected signatures (verified via tests).

## Risks / Open Questions

- **`WP_Filesystem` deferral.** See File-reading section. Will revisit in Slice B2 once file upload handling needs the real WP filesystem API.
- **Pagination types deferred.** `cursor` and `link` pagination are common but not in critical-path importers. We'll add them the first time a real importer needs them rather than speculate.
