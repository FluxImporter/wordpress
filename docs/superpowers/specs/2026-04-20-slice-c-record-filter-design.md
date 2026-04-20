# Slice C — RecordFilter + Filter Preview Endpoint — Design

**Date:** 2026-04-20
**Branch:** `slice-c-record-filter` (based on `main`, which includes A + B1 + B2)
**Source of truth:** `RECREATE_PROMPT.md` §6 (Filter preview endpoint), §10 (Importer record format — `filters`/`filter_logic` in `field_mapping`), §11 (RecordFilter signature + operators). This doc only covers decisions NOT fixed there.

## Scope

Per-record rule evaluation surfaced as an injectable service, a dedicated filter-preview REST endpoint, an optional filter pass inside `PreviewRecordsEndpoint`, and a structural-only validator extension. No schema change — `field_mapping.filters` already round-trips through the JSON blob from B2.

- `src/Api/Services/RecordFilter.php` — pure service; single public method `apply`
- `src/Api/Endpoints/FilterRecordsEndpoint.php` — `POST /filter-records`
- `src/Api/Endpoints/PreviewRecordsEndpoint.php` — gains optional `filters` + `filter_logic` request params (B2 file, extended in place)
- `src/Core/ImporterValidator.php` — adds structural check for `field_mapping.filters` (B2 file, extended in place)
- `src/Plugin.php` — binds `RecordFilter` and `FilterRecordsEndpoint` in the container

## Decisions (not in `RECREATE_PROMPT.md`)

### RecordFilter is an instance service, not a static helper

The RECREATE_PROMPT §11 signature reads `RecordFilter::apply(...)`, which looks static. We deliberately implement it as a final instance class, registered in the container and injected into the two endpoints that need it. Reason: every Slice B1/B2 service (FileResolver, ImporterValidator, DetectorFactory, SourceFactory) is an injectable instance, so mixing a static helper for one service creates cognitive asymmetry. The instance form also absorbs future per-request config (timezone, locale-aware collation) without an API break.

```php
final class RecordFilter
{
    /**
     * @param list<array<string, mixed>>                          $records
     * @param list<array{field: string, operator: string, value?: mixed}> $filters
     * @return list<array<string, mixed>>
     */
    public function apply(array $records, array $filters, string $logic = 'AND'): array;
}
```

### Fourteen fixed operators, no extensibility filter

Per `RECREATE_PROMPT.md` §11, operators are fixed and both PHP and UI must support all of them:

```
equals, not_equals, contains, not_contains,
starts_with, ends_with,
greater_than, less_than, greater_or_equal, less_or_equal,
is_empty, is_not_empty,
in_list, not_in_list,
regex
```

We do NOT expose a `flux_importer/filter_operators` extension filter. Plugins that want custom operators can wrap `RecordFilter` in their own service and call through. Rationale: operators must be mirrored in the wizard UI (Slice E), so letting third parties add PHP-only operators breaks the UI guarantee.

Internal shape: a private `const OPERATORS = ['equals' => 'matchEquals', …]` dispatch table, one private method per operator. Keeps the file ~120 lines and lets each operator be individually unit-tested.

### Lenient runtime, structural-only publish validation (asymmetry is intentional)

**Runtime (`RecordFilter::apply`):**

- Unknown operator → drop that rule (§11: "Normalise unknown operators by dropping the rule").
- Invalid regex pattern (`preg_match` returns `false`) → drop that rule.
- Field path misses a segment → value is `null`/empty string. `is_empty` matches; `contains`/`equals` etc. don't; `regex` on empty never matches.
- `logic` case-insensitive; unknown value defaults to `AND`.
- Zero surviving rules (all dropped) → every record passes, matching no-filters semantics.

**Validator (`ImporterValidator::validateForPublish`):**

- Rejects `field_mapping.filters` when it is not a `list<array>` or when any item lacks a non-empty string `field`. Error map uses key `filters` with value `invalid`.
- Does NOT reject unknown operators — runtime handles them leniently.

The asymmetry exists because the runtime needs to survive typos (typing `contians` in the wizard should shrink the preview, not crash), while the validator needs to block publish on structure errors the runtime can't recover from (a string where an array is expected would short-circuit everything downstream).

### Field access uses dot notation with arbitrary depth

`RecordFilter::getValue(array $record, string $path): mixed` — splits on `.`, walks with `array_key_exists` per segment. Numeric segments hit both associative `['0' => …]` and list index `0` (PHP arrays collapse these). Missing segment anywhere in the chain → `null`. No special syntax for wildcards or slices.

Examples: `"status"`, `"author.name"`, `"items.0.sku"`, `"meta.categories.2.id"`.

### Coercion rules per operator family

All string operators (`contains`, `starts_with`, `ends_with`, `regex`, `equals` when both sides are strings) cast both sides via `(string)` first. Numeric operators (`greater_than` etc.) use `<=>` on the raw values, which handles int/float/numeric-string transparently. `in_list` / `not_in_list` treats the `value` parameter as a list and uses strict `in_array(..., true)` after casting record value and list items to string — this is the most forgiving behavior (`"1"` and `1` match) and matches how the wizard sends JSON. `is_empty` / `is_not_empty` use PHP's `empty()` semantics (covers `null`, `""`, `"0"`, `[]`, `0`).

### Preview pipeline: filters before the slice

`PreviewRecordsEndpoint::handle` gains optional `filters` (list of rules) and `filter_logic` (`AND`/`OR`) params. When present, the flow becomes:

```
resolver->resolve(config)
  → factory->create(type, config)->fetch()
  → filter->apply(records, filters, logic)   // new
  → array_slice(..., 0, $limit)
  → success(records)
```

Filtering happens before the slice so the `limit` reflects matched records, not the raw sample. If `filters` is absent or empty, behavior is unchanged from B2.

### Filter-records endpoint contract

`POST /wp/v2/fluximporter/filter-records`, body:

```json
{
  "records": [ … ],
  "filters": [ {"field": "status", "operator": "equals", "value": "published"} ],
  "logic":   "AND"
}
```

Response envelope: `{data: list<array>}` (matches B2 `success` wrapper). Errors:

- `400 records_required` — `records` missing or not a list
- `422 invalid_filters` — `filters` is not a list
- Permission failures via `BaseEndpoint::checkPermission` (standard)

`logic` defaults to `AND`; unknown values are coerced to `AND`. The endpoint exists for the wizard's "test filters against this arbitrary JSON payload" flow; the preview-integrated variant handles "test filters against a real source".

### Permissions

All endpoints use `BaseEndpoint::checkPermission` (filter `flux-importer/user/can-manage-options`, default `manage_options`). No per-endpoint overrides.

### Container bindings

```php
$container->set(RecordFilter::class, static fn () => new RecordFilter());

$container->set(
    FilterRecordsEndpoint::class,
    static fn (Container $c) => new FilterRecordsEndpoint($c->get(RecordFilter::class)),
);

// Existing PreviewRecordsEndpoint binding gains one more dependency:
$container->set(
    PreviewRecordsEndpoint::class,
    static fn (Container $c) => new PreviewRecordsEndpoint(
        $c->get(SourceFactory::class),
        $c->get(FileResolver::class),
        $c->get(RecordFilter::class),
    ),
);
```

`FilterRecordsEndpoint::class` is appended to the endpoint list passed to `RestController`.

## Acceptance

- `composer test` — expect ~205+ tests after C (B2 ended at 180)
- `composer phpstan` — level 8 green
- `composer style:check` — Itineris clean
- `RecordFilterTest`: one test per operator (14), AND/OR combinators, dot-path variants (nested, numeric, missing), unknown-operator drop, invalid-regex drop, empty-filters passthrough (~22 tests)
- `FilterRecordsEndpointTest`: happy path, 400/422 error paths, permission guard (~5 tests)
- `PreviewRecordsEndpointTest`: two new tests for filter application before slice, pass-through when filters absent
- `ImporterValidatorTest`: two new tests for structural rejection and unknown-operator passthrough
- `ImporterLifecycleTest`: extend to patch `field_mapping.filters` and assert publish still succeeds
- `Plugin::registerCoreServices` exposes `RecordFilter` and `FilterRecordsEndpoint`; `RestController` routes the new endpoint

## Out of Scope (explicit)

- Custom operator registry / extension filter (the 14 are fixed per §11)
- Filter authoring UI / wizard components (Slice E)
- Schema changes — `field_mapping.filters` already persisted as part of the JSON blob from B2
- Per-record transforms (value coercion, date parsing, casting) — those live on mapping rules, not filter rules
- Performance work (chunked evaluation, memoised path resolution, regex timeouts) — Slice D runner territory

## Risks / Open Questions

- **Lenient runtime vs structural validator asymmetry.** Two reviewers could disagree on whether "unknown operator" should block publish. Documented explicitly above so the UI and backend teams share one answer.
- **Dot-path collision between numeric string and list index.** PHP's array model collapses `['0' => …]` and `[0 => …]` at the key level, so `items.0.name` addresses either. Documented in the service PHPDoc; no runtime handling needed.
- **Regex trust boundary.** `preg_match` runs user-supplied patterns. Invalid patterns drop silently. Catastrophic backtracking is bounded by PHP's `pcre.backtrack_limit` — acceptable for preview (small samples). The Slice D runner should add a per-record timeout if it ever becomes load-bearing.
- **`in_list` coercion.** Casting both sides to string is the most forgiving choice and matches JSON wire types, but it means `in_list` with `[0]` matches the string `"0"`. If the wizard ever needs strict type matching, we add `in_list_strict` then — not now.
