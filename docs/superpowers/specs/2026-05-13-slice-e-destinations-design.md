# Slice E — Destinations Registry + User/Term Destinations — Design

**Date:** 2026-05-13
**Branch:** `slice-e-destinations` (based on `main`, which includes A + B1 + B2 + C + D)
**Source of truth:** `RECREATE_PROMPT.md` §6 (REST endpoints — `destinations/*`), §8 (Destinations interface + defaults), §10 (Importer record format — `entity_type`). This doc only covers decisions NOT fixed there.

## Scope

The destinations registry, factory, and the two non-post entity writers — `UserDestination` (wraps `wp_insert_user` / `wp_update_user`) and `TermDestination` (wraps `wp_insert_term` / `wp_update_term`) — plus the read-only `destinations/*` REST surface. `ImportEngine` refactors from depending on `PostDestination` directly to dispatching via `DestinationFactory`. Slice D's behaviour for post importers stays bit-for-bit identical.

**New files (`src/`):**

- `src/Destination/DestinationInterface.php` — entity-level writer contract (`getId`, `getLabel`, `getEntityType`, `getPriority`, `upsert`)
- `src/Destination/DestinationPayload.php` — universal DTO passed into every `upsert`
- `src/Destination/DestinationRegistry.php` — singleton metadata holder; `flux_importer/destinations` filter; `describe()` for the REST list endpoint
- `src/Destination/DestinationFactory.php` — class-swap via `flux_importer/destination_class`; instantiates per-call
- `src/Destination/UserDestination.php` — wraps `wp_insert_user` / `wp_update_user`; identity lookup via `WP_User_Query` with two-key user_meta AND-query
- `src/Destination/TermDestination.php` — wraps `wp_insert_term` / `wp_update_term`; identity lookup via `WP_Term_Query` with two-key term_meta AND-query
- `src/Core/Exceptions/DestinationFactoryException.php` — mirrors `SourceFactoryException`
- `src/Api/Endpoints/DestinationEndpoint.php` — three GET routes: `destinations`, `destinations/post-types`, `destinations/taxonomies`

**Modified (`src/`):**

- `src/Importer/PostDestination.php` — relocate to `src/Destination/PostDestination.php`, implement `DestinationInterface`, refactor `upsert(...)` signature to take a `DestinationPayload`. No behavioural change.
- `src/Importer/ImportEngine.php` — replace `PostDestination $destination` constructor arg with `DestinationFactory $destinations`. `import()` signature picks up `string $entityType = 'post'` and `string $entityHint = 'post'`. `walkRules()` learns the per-entity prefix scheme.
- `src/Importer/ChunkedProcessor.php` — thread `$entityType` + `$entityHint` from caller through to `ImportEngine::import()`.
- `src/Api/Endpoints/ProcessImportEndpoint.php` — read `entity_type` from importer row (default `'post'`); resolve `$entityHint` by entity (post → `importer.post_type`, user → `''`, term → `importer.settings.taxonomy ?? ''`).
- `src/Api/Endpoints/PrepareImportEndpoint.php` — skip reconciliation when `entity_type !== 'post'`. Reconciliation in this slice remains post-specific (see Out of Scope); non-post importers get a no-op `ReconciliationResult(0, 0, [])` returned from the prepare phase.
- `src/Storage/Database/Migrator.php` — add `entity_type varchar(20) NOT NULL DEFAULT 'post'` to the `fluximporter_importers` CREATE TABLE; bump `currentVersion` (3 → 4). `dbDelta` materialises the column on existing installs.
- `src/Storage/Repositories/ImporterRepository.php` — `create()` defaults add `'entity_type' => 'post'`.
- `src/Core/ImporterValidator.php` — accept `entity_type ∈ {'post','user','term'}`; reject unknown values with `invalid_importer`. Missing → defaults to `'post'`.
- `src/Plugin.php` — bind `DestinationRegistry`, `DestinationFactory`, `UserDestination`, `TermDestination`, `DestinationEndpoint`; remove the direct `PostDestination` binding; append `DestinationEndpoint` to the `$endpoints` array on `RestController`.
- `tests/wp-functions.php` — add `wp_insert_user`, `wp_update_user`, `get_user_by`, `get_user_meta`, `update_user_meta`, `wp_insert_term`, `wp_update_term`, `get_term`, `get_term_meta`, `update_term_meta`, `term_exists`, `get_post_types`, `get_taxonomies`.
- `tests/wp-classes.php` — add `WP_User_Query` and `WP_Term_Query` stubs supporting two-key meta_query AND lookup; extend `$GLOBALS` seed list with `wp_test_users`, `wp_test_usermeta`, `wp_test_terms` (already exists), `wp_test_termmeta`, `wp_test_post_types`, `wp_test_taxonomies`.
- `tests/Integration/ImporterRunTest.php` — extend with two new round-trips (user importer, term importer).

**Schema:** One migration, db version 3 → 4. Adds `entity_type varchar(20) NOT NULL DEFAULT 'post'` to `fluximporter_importers`. Existing rows fast-forward via the column default; no data backfill needed. `taxonomy` and `role` stay in `settings` JSON for now — a future slice can promote them to columns if the wizard ever needs to query/index on them.

## Decisions (not in `RECREATE_PROMPT.md`)

### Entity-level destinations, not field-handler chains

§8 lists `supports(string $fieldName): bool` and `save(int $postId, string $field, mixed $value, array $config): bool` on `DestinationInterface` — a field-handler chain shape where the registry asks each destination per field in priority order. **This slice intentionally goes entity-level instead**: one destination per record, dispatched by `entity_type`. The reasons:

- The existing `PostDestination` (slice D) is already entity-level; preserving that shape lets us land non-post writers without rewriting post behaviour.
- The user-facing concept matches: an importer targets posts, OR users, OR terms — not "some fields go to post-meta, some to ACF, some to Woo".
- The field-handler chain shape better fits a future ACF/Woo integration slice; it slots in naturally **inside** each destination's `upsert` (e.g., `PostDestination` could delegate meta writes to a chain of field handlers without changing the engine's contract).

`supports()` / `save()` / `getFieldDefinitions()` are deliberately absent from `DestinationInterface` in this slice and deferred until there's a consumer.

### `DestinationInterface`

```php
interface DestinationInterface
{
    public function getId(): string;             // 'post' | 'user' | 'term' | 'acme_thing'
    public function getLabel(): string;          // i18n; passed through `__()`
    public function getEntityType(): string;     // 'post' | 'user' | 'term'
    public function getPriority(): int;          // built-ins = 100; higher sorts first
    public function upsert(DestinationPayload $payload): ImportResult;
}
```

Built-in priorities: 100. Reserved range 101+ for third-party overrides that intentionally outrank a default.

### `DestinationPayload` — universal DTO

```php
final class DestinationPayload
{
    public function __construct(
        public readonly string $compositeIdentity,
        public readonly string $importerId,
        public readonly string $title,           // → post_title / display_name / name
        public readonly string $content,         // → post_content / user_meta description / term description
        public readonly array $coreFields,       // entity-specific core overrides
        public readonly array $meta,
        public readonly array $taxAssignments,   // post-only; empty for non-posts (engine's prefix whitelist ensures this)
        public readonly string $entityHint,      // post_type | '' | taxonomy
    ) {}
}
```

`taxAssignments` is always present in the DTO but engine-empty for user/term importers because `tax_*` prefixes only resolve to the tax bucket when `entity_type === 'post'` (see prefix table below).

### `DestinationRegistry`

UI-facing metadata + entity_type → class map. Singleton with `reset()` test seam, matching `SourceRegistry`:

```php
public function getDestinations(): array
{
    $defaults = [
        'post' => PostDestination::class,
        'user' => UserDestination::class,
        'term' => TermDestination::class,
    ];
    return apply_filters('flux_importer/destinations', $defaults);
}

public function has(string $entityType): bool;

/** @return list<array{id:string,label:string,entity_type:string,priority:int}> */
public function describe(): array;   // instantiates each class once, reads getId/Label/EntityType/Priority, sorts by priority DESC then id ASC
```

`describe()` is the **only** path that materialises destinations from the registry; the factory is the path used by the engine. Keeping the two responsibilities separate matches the Source layer (`SourceRegistry::getSources()` is metadata-only; `SourceFactory::create()` produces instances).

### `DestinationFactory`

Class-swap layer; mirrors `SourceFactory`:

```php
public function create(string $entityType): DestinationInterface
{
    $default = $this->registry->getDestinations()[$entityType] ?? '';
    /** @var string $class */
    $class = apply_filters('flux_importer/destination_class', $default, $entityType);

    if ('' === $class || ! class_exists($class)) {
        throw new DestinationFactoryException("No class registered for entity type \"{$entityType}\".");
    }
    $instance = new $class();
    if (! $instance instanceof DestinationInterface) {
        throw new DestinationFactoryException("Class \"{$class}\" does not implement DestinationInterface.");
    }
    return $instance;
}
```

Fresh instance per `create()` call — symmetric with `SourceFactory` and keeps test isolation trivial. In production `ChunkedProcessor` invokes the engine once per chunk, which invokes the factory once per record-batch; the zero-arg constructor cost is negligible.

### Two filters, mirror Source pattern

- `flux_importer/destinations` — registry-level. Third parties append new entity types (e.g., `'wp_comment' => CommentDestination::class`). Symmetric with `flux_importer_import_sources`.
- `flux_importer/destination_class` — factory-level. Third parties swap an existing class without touching the registry list. Symmetric with `flux_importer/source_class`.

### Per-entity prefix whitelist in `ImportEngine::walkRules`

```php
private const PREFIXES = [
    'post' => ['core' => 'post_', 'meta' => 'meta_', 'tax' => 'tax_'],
    'user' => ['core' => 'user_', 'meta' => 'meta_'],   // tax_* → unknown_destination warning
    'term' => ['core' => 'term_', 'meta' => 'meta_'],   // tax_* → unknown_destination warning
];

private const CORE_FIELDS = [
    'post' => ['post_title','post_content','post_excerpt','post_status','post_date','post_author','post_name','post_parent','menu_order'],
    'user' => ['user_login','user_email','user_pass','user_nicename','display_name','first_name','last_name','description','user_url','role'],
    'term' => ['name','slug','description','parent'],
];
```

Behaviour: a mapping rule's destination key is recognised iff its prefix is listed for the active entity AND (for core-prefixed keys) the key after the prefix is in the CORE_FIELDS list for that entity. Unknown core-shaped keys (`post_foobar` on a post importer) fall through to the existing `unknown_destination:` warning + skip — same path slice D already exercises. The CORE_FIELDS whitelist is documentation-grade only in this slice: walkRules emits warnings for anything not on the whitelist, but downstream destinations still tolerate unknown core keys by passing them straight to `wp_insert_*` (which will reject silently or warn). This keeps the validator forgiving in case the WP API adds fields between releases.

### `ImportEngine::import` signature

```php
public function import(
    array $record,
    array $mapping,
    string $importerId,
    string $entityType = 'post',   // 'post' | 'user' | 'term'
    string $entityHint = 'post',   // post_type | '' | taxonomy
    ?array $uniqueFields = null,
    ?string $legacyUniqueField = null
): ImportResult
```

Defaults to `'post'` / `'post'` so any in-tree call that hasn't been updated keeps working. Internal flow:

1. Resolve title via existing `resolveTitle` (no change).
2. Resolve content via existing `resolveContent` (no change).
3. `walkRules($record, $mapping, $entityType)` returns the per-entity buckets.
4. Compose identity from `meta` bucket (no change).
5. `$destination = $this->destinations->create($entityType)`.
6. `$destination->upsert(new DestinationPayload(...))` → `ImportResult`.
7. Merge warnings.

### `UserDestination` behaviour

- Identity lookup: `new WP_User_Query(['meta_query' => [...AND on _flux_importer_id + _flux_unique_value...], 'number' => 1])`. Returns `null` if no match.
- Create path: `wp_insert_user(array_merge($coreFields, ['display_name' => $title, 'description' => $content]))`. `display_name` and `description` from the engine override any same-named entries in `coreFields` (last-wins semantics, mirroring `PostDestination::upsert`'s array_merge order). WP's `wp_insert_user` itself writes `description` into user_meta — no separate call needed.
- Update path: `wp_update_user(array_merge($coreFields, ['ID' => $existingId, 'display_name' => $title, 'description' => $content]))`.
- Identity meta keys: `_flux_importer_id` and `_flux_unique_value` on user_meta (same constants as `PostDestination`, just different meta table).
- `entityHint` is unused for users (no per-user "type" exists in WP); it's accepted as `''` for forward compat. A `role` core mapping (`'role'` in `coreFields`) flows through directly to `wp_insert_user`.
- `taxAssignments` is ignored entirely — engine's prefix whitelist guarantees it's empty, but if a third-party engine override passes non-empty tax assignments, UserDestination drops them without warning (the unknown_destination warning was already issued upstream).

### `TermDestination` behaviour

- Identity lookup: `new WP_Term_Query(['taxonomy' => $entityHint, 'meta_query' => [...AND on _flux_importer_id + _flux_unique_value...], 'number' => 1, 'hide_empty' => false])`. Returns `null` if no match.
- `entityHint` carries the target taxonomy slug (e.g., `'category'`, `'post_tag'`). Empty `entityHint` → `ImportResult::failed('taxonomy_required')`.
- Create path: `wp_insert_term($title, $entityHint, array_intersect_key($coreFields, ['slug','description','parent']))` with `description` defaulting to `$content` when not in coreFields.
- Update path: `wp_update_term($existingId, $entityHint, [...])`.
- Identity meta keys: same `_flux_importer_id` / `_flux_unique_value` on term_meta.

### `ProcessImportEndpoint` entity resolution

```php
$entityType = (string) ($importer['entity_type'] ?? 'post');
$entityHint = match ($entityType) {
    'post' => (string) ($importer['post_type'] ?? 'post'),
    'user' => '',
    'term' => (string) ($importer['settings']['taxonomy'] ?? ''),
    default => '',
};
```

Threaded into `ChunkedProcessor::processChunk` alongside the existing args. The processor in turn passes them to `ImportEngine::import`.

### REST endpoint shapes

`DestinationEndpoint` registers three routes:

```
GET destinations
GET destinations/post-types
GET destinations/taxonomies
```

All use `BaseEndpoint::success`, all inherit the `current_user_can('manage_options')` permission check, no params on any route.

- `GET destinations`: `data` is `$registry->describe()` — a list of `{id,label,entity_type,priority}`. Sort: `priority DESC, id ASC`.
- `GET destinations/post-types`: wraps `get_post_types(['public' => true], 'objects')`. Each entry: `{slug, label, hierarchical}`.
- `GET destinations/taxonomies`: wraps `get_taxonomies(['public' => true], 'objects')`. Each entry: `{slug, label, hierarchical, post_types}`.

The three `/destinations/fields*` routes from §6 are explicitly out of scope for this slice (see Out of Scope below).

### Backward compatibility

- Existing post importers in the wild (created under slice B2/C/D) have no `entity_type` column at row-create time. The migration adds the column with `DEFAULT 'post'`, so on first read after upgrade every existing row resolves to `entity_type='post'` and continues writing to posts unchanged.
- Slice D's `ImporterRunTest` integration tests target post importers with `field_mapping = ['title_source' => 'name', 'sku' => 'meta_sku']` — those tests continue to pass without modification (the engine's default `$entityType='post'` and the migration's `DEFAULT 'post'` both keep the post code path live, and reconciliation still runs for post importers).
- The `PostDestination` relocation (`src/Importer/PostDestination.php` → `src/Destination/PostDestination.php`) is a namespace change. Every in-tree consumer is updated in the same slice; the constants `PostDestination::META_IMPORTER_ID` / `META_UNIQUE_VALUE` keep their values, and `UserDestination` + `TermDestination` reuse those same constants for cross-entity identity-marker consistency.

### Reconciliation stays post-only

`ReconciliationService::reconcile` is post-specific by construction — it queries via `WP_Query`, reads `post_status` to decide between flagging-removed and restoring, and writes `post_status='removed'` / `post_status='publish'` via `wp_update_post`. The "removed" concept has no obvious analogue for users or terms (WordPress users have no status column; terms have no status field) — flagging would require either a usermeta/termmeta marker that no existing consumer reads or destructive deletes that no one asked for. Rather than design that contract speculatively, this slice has `PrepareImportEndpoint` skip the reconciliation call when `entity_type !== 'post'` and return an empty `ReconciliationResult`. A future slice can introduce a per-entity reconciliation strategy if/when a UI exposes "show me orphaned imported users" or "restore deleted imported terms" — at which point the contract has a concrete consumer to design against. See Out of Scope.

## Acceptance

- `composer test` — full suite green; slice E adds ~60 unit tests and 2 integration tests (suite ~321 → ~383).
- `composer phpstan` — level 8 clean. No new `phpstan-baseline.neon` entries.
- `composer style:check` — Itineris clean.
- A post importer created before slice E (no `entity_type` column populated explicitly) round-trips through prepare → process with no behavioural drift from slice D.
- A user importer round-trips through prepare → process: creates users in `$GLOBALS['wp_test_users']`, writes identity meta to `wp_test_usermeta`, second run with the same record updates the same user (identity-based upsert works for users). Reconciliation is skipped — `reconciliation: {removed: 0, restored: 0}` in the prepare response regardless of how the source data changed between runs.
- A term importer round-trips through prepare → process: creates terms in the target taxonomy, writes identity meta to `wp_test_termmeta`, second run upserts. Reconciliation skipped same as users.
- `GET destinations` returns the three built-ins ordered by priority. `GET destinations/post-types` and `GET destinations/taxonomies` return seeded fixture data.
- Filter `flux_importer/destinations` can add a fourth entity type and a smoke-test importer using that entity type round-trips through prepare → process. Filter `flux_importer/destination_class` can swap one of the built-ins with a test double and the engine picks it up.

## Out of Scope (explicit)

- **Field-handler chain shape** (§8's `supports`/`save`/`getFieldDefinitions`). Deferred until there's a concrete ACF/Woo integration consumer.
- **`destinations/fields*` REST routes** (the three from §6 that return field definitions). They require each destination to implement `getFieldDefinitions(string $hint)`, which is wizard-coupled — that work lands with the wizard slice.
- **`role` and `taxonomy` as schema columns.** Stored in `settings` JSON for this slice. The taxonomy column would only matter if a UI wanted to filter "all term importers for category X" — no such consumer exists yet.
- **Backfill of `entity_type` for any imagined pre-slice-E data.** New column defaults to `'post'`; no migration job is run.
- **A `DestinationStub` test double registered globally** (e.g., via service container). Tests that need a stub create it inline.
- **ImporterEndpoint CRUD changes.** `entity_type` reaches the repository via the same JSON body field the validator now accepts; no new endpoint surface.
- **Admin UI work.** No React, no wizard, no field-mapper changes — those wait for the frontend slices.
- **Cross-entity unique-field collision** (e.g., a unique_value matching both a user and a post). Each destination's identity lookup is scoped to its own entity table; no cross-entity collision risk exists.
- **Reconciliation for user/term entities.** `ReconciliationService` stays post-only this slice; `PrepareImportEndpoint` skips it for non-post entities. A removed-record marker contract for users and terms is deferred until a UI surface needs it.

## Risks / Open Questions

- **WP_User_Query meta_query stub coverage.** The slice D `WP_Query` stub supports two-key meta_query AND lookups via `$GLOBALS['wp_test_postmeta']`. We extend the same pattern to `WP_User_Query` (`wp_test_usermeta`) and `WP_Term_Query` (`wp_test_termmeta`). Risk: if the production code grows a third meta_query key, the stub matcher needs revisiting — same risk that existed in slice D, no new exposure.
- **`wp_insert_user` requires `user_login` and either `user_email` or `user_pass`** in WP core. If an importer's mapping doesn't produce these, `wp_insert_user` returns `WP_Error`. UserDestination surfaces that as `ImportResult::failed('user_login_required'|'user_email_required'|...)` based on the WP error code. No special validation is added at the engine level — keeping the "validate at boundaries" rule.
- **Term parent resolution.** `coreFields['parent']` is expected to be a term_id (int). If an importer's source data provides a parent term *name* rather than id, the mapping transform layer (slice D's `MappingTransforms`) should resolve it, OR the importer should accept that the parent stays 0. Out of scope for this slice; documented as a future consideration.
- **Composite identity collisions across re-runs.** Reconciliation (slice D) tracks identity strings per importer; an importer whose `entity_type` changes between runs would orphan its previous identity records. This is a wider concern and is not introduced by this slice — the schema migration sets `entity_type` once at create-time and doesn't expose an update path that would let it change. If a future endpoint allows updating `entity_type`, that endpoint must invalidate the importer's previous logs/reconciliation state.
- **Settings.taxonomy contract.** Term importers need their target taxonomy known. We chose `settings.taxonomy` (JSON) rather than a column to keep the migration small. If `ImporterValidator` is later extended to require `settings.taxonomy` for term importers at publish time, that's a one-line addition with no schema impact.
