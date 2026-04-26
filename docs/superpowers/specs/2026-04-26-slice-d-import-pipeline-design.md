# Slice D — Chunked Import Pipeline + Post Destination — Design

**Date:** 2026-04-26
**Branch:** `slice-d-import-pipeline` (based on `main`, which includes A + B1 + B2 + C)
**Source of truth:** `RECREATE_PROMPT.md` §6 (Import process endpoints), §10 (Importer record format), §12 (Chunked Import Pipeline). This doc only covers decisions NOT fixed there.

## Scope

The chunked import pipeline end-to-end with a real WordPress post writer. No destination registry, no User/Term destinations, no WP-CLI — those land in later slices behind the same boundaries.

**New files (`src/`):**

- `src/Queue/ChunkQueueInterface.php` — interface (`enqueue`, `dequeue`, `count`, `purge`)
- `src/Queue/TransientChunkQueue.php` — transient-backed impl (24h TTL)
- `src/Queue/RedisChunkQueue.php` — Redis-backed impl (24h TTL via `EXPIRE`)
- `src/Queue/ChunkQueueFactory.php` — env probe + Redis-fallback decision
- `src/Importer/ChunkedProcessor.php` — single-chunk loop with budget/pause logic
- `src/Importer/ImportEngine.php` — per-record orchestrator (mapping → identity → upsert)
- `src/Importer/MappingTransforms.php` — pluggable transform registry (`flux_importer/mapping_transforms`)
- `src/Importer/ReconciliationService.php` — diff + flag removed/restored
- `src/Importer/ImportBudget.php` — memory + time budget guard
- `src/Destinations/PostDestination.php` — wraps `wp_insert_post` / `wp_update_post` / meta / tax
- `src/Api/Endpoints/PrepareImportEndpoint.php` — `POST import/prepare/{id}`
- `src/Api/Endpoints/ProcessImportEndpoint.php` — `POST import/process`
- `src/Api/Endpoints/ImportControlEndpoint.php` — `POST import/pause|resume|cancel/{id}`
- `src/Api/Endpoints/ImportStatusEndpoint.php` — `GET import/status/{id}`

**Modified:**

- `src/Plugin.php` — bind queue, processor, engine, transforms, reconciliation, post destination, four endpoints; append endpoints to `RestController` list
- `src/Storage/Repositories/LogRepository.php` — extend with cursor + stats-merge helpers
- `tests/wp-functions.php` — add stubs for `wp_insert_post`, `wp_update_post`, `wp_set_object_terms`, `update_post_meta`, `get_post_meta`, `get_posts` / `WP_Query`-shaped helper, `set_transient`, `get_transient`, `delete_transient`, `wp_cache_flush_runtime`, `absint`
- `tests/wp-classes.php` — extend `WP_Query` stub if needed for reconciliation/identity lookups

**Schema:** No migration. The existing `fluximporter_logs` table from B2 (`status`, `total_records`, `total_chunks`, `stats`, `started_at`, `completed_at`, `created_at`) is sufficient. The chunk cursor (`chunk_index` + `resume_offset`) lives inside the `stats` JSON blob as `stats.cursor`. Avoiding a schema bump keeps Slice D migration-free; if status queries become hot, a v4 migration can move the cursor to dedicated columns later.

## Decisions (not in `RECREATE_PROMPT.md`)

### `ChunkQueue` is polymorphic, factory-resolved at boot

```php
interface ChunkQueueInterface
{
    /** @param list<array<string, mixed>> $records */
    public function enqueue(string $importerId, int $index, array $records): void;

    /** @return list<array<string, mixed>>|null */
    public function dequeue(string $importerId, int $index): ?array;

    public function purge(string $importerId): void;

    public function count(string $importerId): int;
}
```

Two impls behind the interface: `TransientChunkQueue` (WP transients, 24h TTL) and `RedisChunkQueue` (Redis with `EXPIRE` of 86400s). `ChunkQueueFactory::create()` returns:

- `RedisChunkQueue` if `defined('FLUXIMPORTER_REDIS_HOST')` AND `class_exists('Redis')` AND the connection succeeds (1s timeout, ping check).
- `TransientChunkQueue` otherwise.

Connection failure during boot logs at `error_log` level and falls through silently — runtime never sees Redis errors mid-import. The polymorphic shape matches every other extensible service in the plugin (`SourceInterface`, `DetectorInterface`); a single class with internal branching would fuse two backends into one test surface.

`enqueue` is *write-only* — it doesn't pop. `dequeue` is *peek* — it reads without removing, so a paused chunk can be re-read on resume. Chunks are removed from the queue only when `purge` runs (at `prepare` start of next run, or at `cancel`). `count` reads a companion key `fluximporter_chunk_count_{importer_id}` written by `prepare`.

Key format per §12 verbatim: `fluximporter_chunk_{importer_id}_{index}` — no `log_id` in the key. This is safe because of the "one active run per importer" invariant (next decision).

### One active run per importer; `prepare` purges before enqueue

`prepare` rejects with `409 run_in_progress` if a `pending|running|paused` log already exists for this importer. After acceptance, `prepare` calls `queue.purge(importerId)` before writing new chunks, sweeping any stragglers from a prior `failed`/`cancelled` run. This invariant means the §12 key format works without log-scoped suffixes; multiple coexisting runs of the same importer have no consumer (the wizard polls one chunk at a time and never drives parallel runs).

### `ChunkedProcessor` is stateless, one chunk per call

```php
final class ChunkedProcessor
{
    public const DEFAULT_CHUNK_SIZE   = 50;
    public const MAX_EXECUTION_TIME   = 25;
    public const MEMORY_THRESHOLD     = 0.85;
    public const CACHE_CLEAR_INTERVAL = 10;

    public function processChunk(
        string $importerId,
        int $chunkIndex,
        int $resumeOffset,
        array $mapping,
    ): ChunkResult;
}
```

`ChunkResult` is a small DTO: `{status: 'completed'|'paused'|'chunk_not_found', nextChunkIndex: int, resumeOffset: int, stats: StatsPatch, reason?: string}`. The endpoint translates it into the wire shape. The processor takes no log row reference and writes nothing — the endpoint is responsible for stats merging and status transitions.

Loop:

```
records = queue.dequeue(importerId, chunkIndex)   // peek
if records === null: return chunk_not_found
budget.start()
for ($i = $resumeOffset; $i < count($records); $i++) {
    result = engine.import(records[$i], $mapping)
    stats.record(result, chunkIndex, $i)
    if (($i + 1) % CACHE_CLEAR_INTERVAL === 0 && function_exists('wp_cache_flush_runtime')) {
        wp_cache_flush_runtime()
    }
    nextOffset = $i + 1
    isLastInChunk = nextOffset >= count(records)
    if (!isLastInChunk && budget.exhausted()) {
        return paused(chunkIndex, nextOffset, budget.reason(), stats)
    }
}
return completed(chunkIndex + 1, 0, stats)
```

The "checked after first record to guarantee progress" rule from §12 is satisfied because the budget check is inside the loop body, *after* one iteration. `wp_cache_flush_runtime()` is conditional on existence (WP 6.0+).

### Pause/resume: client-authoritative, offset is zero-based "next index", offset always required

Per §12 verbatim: client passes `{importer_id, chunk_index, resume_offset}` on every call; on pause, server returns `{status: 'paused', reason, chunk_index, resume_offset}` and the client retries with the same values. Specifics:

- **`resume_offset` is the zero-based index of the *next* record to process** inside the chunk. Pause after processing record 17 of a 50-record chunk → `resume_offset: 17`. Resume processes from index 17 onward. Aligns with `array_slice` and avoids off-by-one bugs.
- **Offset advances after every successfully-processed record.** Pauses never re-process a record. Matches §12 "checked after first record to guarantee progress".
- **Client-authoritative.** Server reads `chunk_index` + `resume_offset` from the request body and uses them directly. The log row mirrors the cursor in `stats.cursor` for the `status` endpoint, but it's read-only observability — never authoritative for processing decisions. If the client drops a response and retries, the server replays a chunk slice. That's safe because `ImportEngine` upsert is idempotent on `unique_fields`.
- **`resume_offset` is always required in the request body.** First call: `{importer_id, chunk_index: 0, resume_offset: 0}`. Missing offset → `400 missing_offset`. Symmetry with pause-response shape; no special-casing of the first call.

### `ImportBudget` is the testable seam for time + memory

```php
final class ImportBudget
{
    public function __construct(
        private \Closure $now = null,    // defaults to microtime(true)
        private \Closure $mem = null,    // defaults to memory_get_usage(true)
    ) {}
    public function start(): void;
    public function exhausted(): bool;
    public function reason(): string;    // 'time' | 'memory'
}
```

`exhausted()` returns true if `(now - start) > MAX_EXECUTION_TIME` OR `mem() / memory_limit_bytes > MEMORY_THRESHOLD`. `memory_limit_bytes` is parsed once from `ini_get('memory_limit')` with `-1` → `PHP_INT_MAX` (memory check effectively disabled, time still wins). Tests inject `now` and `mem` callables.

### `ImportEngine` — record-level orchestrator (mapping → identity → upsert)

```php
final class ImportEngine
{
    public function __construct(
        private MappingTransforms $transforms,
        private PostDestination $destination,
    ) {}

    /** @return ImportResult */
    public function import(array $record, array $mapping): ImportResult;
}
```

`ImportResult`: `{status: 'created'|'updated'|'skipped'|'failed', postId?: int, error?: string, warnings?: list<string>}`.

Internal flow:

1. **Resolve title.** If `field_mapping` has an explicit rule with destination key `post_title`, use it. Else if `title_source` is set, treat it as `{ field: 'post_title' }` shortcut on that source path. Else → `failed: title_required`. (R1: explicit rule beats shortcut.)
2. **Resolve content.** If `content_template` is non-empty, render it with `{{source.path}}` placeholders evaluated via dot-path against the record (same `getValue` walker as `RecordFilter`; missing tokens → `''`). Else if explicit `post_content` rule, use it. Else `''`. (C1.)
3. **Walk mapping rules.** Iterate every `field_mapping` key that isn't reserved (`post_type`, `unique_fields`, `unique_field`, `content_template`, `title_source`, `filters`, `filter_logic`). For each rule:
   - Short form (`"src": "dest"`) → `dest = getValue(record, src)`
   - Dict form (`"src": {field, transform?}`) → `dest = transform ? transforms.apply(transform, getValue(record, src)) : getValue(record, src)`. Unknown transform name → `warnings += "unknown transform: $name"`, value passes through unchanged.
   - Bucket dest by D1 prefix: `post_*` → core, `meta_*` → meta (key = everything after `meta_`), `tax_*` → tax (key = taxonomy slug, after `tax_`). Unknown prefix → `warnings += "unknown destination key: $dest"`, skip rule.
4. **Resolve identity.** Read `unique_fields` (list); if absent, fall back to `[unique_field]`. Each entry names a *meta bucket key* — i.e. the suffix after `meta_` in a destination key, not the destination key itself. For each identity field, look up its value in the assembled `meta` bucket; if a unique field's value is empty/missing → `failed: identity_unresolved`. The composite identity is the ordered list of `(field, value)` pairs joined with `\x1f` (unit separator). Identity-by-core-field (e.g. `post_name`) is out of scope for this slice.
5. **Upsert.** Hand `($identity, $title, $content, $coreFields, $meta, $taxAssignments, $importerId, $postType)` to `PostDestination::upsert(...)`. Return its result.

### `MappingTransforms` — pluggable registry with built-ins

```php
final class MappingTransforms
{
    /** @var array<string, callable(mixed): mixed> */
    private array $registry;

    public function __construct()
    {
        $defaults = [
            'trim'       => static fn ($v) => is_string($v) ? trim($v) : $v,
            'lowercase'  => static fn ($v) => is_string($v) ? strtolower($v) : $v,
            'uppercase'  => static fn ($v) => is_string($v) ? strtoupper($v) : $v,
            'strip_tags' => static fn ($v) => is_string($v) ? strip_tags($v) : $v,
            'absint'     => static fn ($v) => absint($v),
            'intval'     => static fn ($v) => (int) $v,
            'to_bool'    => static fn ($v) => (bool) $v,
        ];
        /** @var array<string, callable(mixed): mixed> $registry */
        $registry = apply_filters('flux_importer/mapping_transforms', $defaults);
        $this->registry = $registry;
    }

    public function apply(string $name, mixed $value): mixed;
    public function has(string $name): bool;
}
```

Engine uses `has()` to know whether to add a warning when a rule names an unknown transform. The filter fires once per request at construction time — late registrations are not picked up, matching every other registry in the plugin.

### `PostDestination` — the only thing that touches `wp_*` post functions

```php
final class PostDestination
{
    public function upsert(
        string $compositeIdentity,
        string $importerId,
        string $title,
        string $content,
        array $coreFields,
        array $meta,
        array $taxAssignments,
        string $postType,
    ): ImportResult;
}
```

Identity lookup uses `WP_Query` with `meta_query` (AND): `[ ['key' => '_flux_importer_id', 'value' => $importerId], ['key' => '_flux_unique_value', 'value' => $compositeIdentity] ]`, scoped by `post_type` and `post_status: 'any'`.

If a matching post exists → `wp_update_post` → status `updated`. Else → `wp_insert_post` → status `created`. Always writes `_flux_importer_id` and `_flux_unique_value` post meta. Other meta written via `update_post_meta`. Tax via `wp_set_object_terms` (creates terms when missing, default `append: false`).

Default `post_status` if not set in core fields: `publish`. (Reconciliation may flip to `removed` later; on next run a returning record updates back to `publish` unless an explicit rule overrides.)

Errors: `wp_insert_post` / `wp_update_post` returning `WP_Error`, `update_post_meta` returning `false` for a non-empty value → `ImportResult{status: 'failed', error: ...}`. The chunk loop continues per E1.

### `ReconciliationService` runs in `prepare`, before chunking

```php
final class ReconciliationService
{
    public function reconcile(
        string $importerId,
        array $records,         // already filtered
        array $uniqueFields,
        string $postType,
    ): ReconciliationResult;    // {removed: int, restored: int, currentSet: list<string>}
}
```

Algorithm:

1. Compute `currentSet`: list of composite identities for the freshly-fetched records (ordered `(field, value)` pairs joined with `\x1f`).
2. Read `previousSet`: `WP_Query` with `posts_per_page = -1` for all posts where `_flux_importer_id = $importerId` and `post_status NOT IN ('trash', 'auto-draft')`, fetching their `_flux_unique_value` meta.
3. **Removed**: in `previousSet`, not in `currentSet`, and `post_status !== 'removed'` → `wp_update_post(['ID' => …, 'post_status' => 'removed'])`. Increment `removed` counter.
4. **Restored**: in `previousSet`, in `currentSet`, and `post_status === 'removed'` → `wp_update_post(['ID' => …, 'post_status' => 'publish'])`. Increment `restored` counter. The actual data update for these records still happens later via the chunk loop — restoration here just clears the removed flag so reconciliation idempotency holds.
5. Return summary; `prepare` writes it into `stats.reconciliation`.

### Endpoint contracts

All endpoints permission-checked via `BaseEndpoint::checkPermission` (filter `flux-importer/user/can-manage-options`).

**`POST import/prepare/{id}`**

1. Load importer; if status not `published` → `400 not_publishable`.
2. If a `pending|running|paused` log already exists → `409 run_in_progress`.
3. Resolve `source_config` via `FileResolver` (same pattern as `PreviewRecordsEndpoint`).
4. Validate via `ImporterValidator::validateForPublish`; if errors → `422 invalid_importer`.
5. `$source = SourceFactory::create($type, $config); $records = $source->fetch();`
6. Apply filters via `RecordFilter::apply($records, field_mapping.filters, field_mapping.filter_logic)`.
7. `ReconciliationService::reconcile(...)`.
8. `array_chunk($records, ChunkedProcessor::DEFAULT_CHUNK_SIZE)`.
9. `queue.purge($importerId)`; for each chunk → `queue.enqueue($importerId, $i, $chunk)`.
10. `LogRepository::create([...])` with `status='pending'`, `total_records`, `total_chunks`, `stats={cursor: {chunk_index: 0, resume_offset: 0}, reconciliation: {...}, processed:0, created:0, updated:0, skipped:0, failed:0, errors:[], warnings:[]}`.
11. Return `{log_id, total_records, total_chunks, reconciliation}`.

**`POST import/process`**

- Body: `{importer_id, chunk_index, resume_offset}` — all three required.
- Load latest active log for `importer_id`. If `cancelled|completed|failed` → `409 not_runnable`. If `paused` → flip to `running`. If `pending` → flip to `running` and write `started_at`.
- Call `ChunkedProcessor::processChunk($importerId, $chunkIndex, $resumeOffset, $mapping)`.
- Merge stats patch into log row; update `stats.cursor`.
- If result is `completed` AND `nextChunkIndex >= total_chunks` → log `status='completed'`, `completed_at = now`. Return `{status: 'completed', stats}`.
- If `paused` → log `status='paused'`. Return `{status: 'paused', reason, chunk_index, resume_offset, stats}`.
- Otherwise (more chunks) → log stays `running`. Return `{status: 'running', next_chunk_index, resume_offset: 0, stats}`.

**`POST import/pause/{id}`**, **`POST import/resume/{id}`**, **`POST import/cancel/{id}`**

One endpoint class with three route methods. Pause: `running → paused`. Resume: `paused → running` (no work; just state change). Cancel: any active state → `cancelled`, then `queue.purge($importerId)`. Illegal transitions → `409 invalid_state`.

**`GET import/status/{id}`**

`{id}` here is the log id, not the importer id. Returns the decoded log row — `{log_id, importer_id, status, total_records, total_chunks, stats, started_at, completed_at}`. Returns `404 log_not_found` when missing.

### Container bindings

```php
$container->set(ChunkQueueFactory::class, static fn () => new ChunkQueueFactory());
$container->set(
    ChunkQueueInterface::class,
    static fn (Container $c) => $c->get(ChunkQueueFactory::class)->create(),
);
$container->set(ImportBudget::class, static fn () => new ImportBudget());
$container->set(MappingTransforms::class, static fn () => new MappingTransforms());
$container->set(PostDestination::class, static fn () => new PostDestination());
$container->set(
    ImportEngine::class,
    static fn (Container $c) => new ImportEngine(
        $c->get(MappingTransforms::class),
        $c->get(PostDestination::class),
    ),
);
$container->set(
    ChunkedProcessor::class,
    static fn (Container $c) => new ChunkedProcessor(
        $c->get(ChunkQueueInterface::class),
        $c->get(ImportEngine::class),
        $c->get(ImportBudget::class),
    ),
);
$container->set(ReconciliationService::class, static fn () => new ReconciliationService());

// Four new endpoints, each with their dependencies, appended to $endpoints.
```

## Acceptance

- `composer test` — expect ~315 tests after D (C ended at ~216)
- `composer phpstan` — level 8 green; nothing added to `phpstan-baseline.neon`
- `composer style:check` — Itineris clean
- `TransientChunkQueueTest` (~6) — enqueue/dequeue round-trip, `null` on missing index, `purge` clears all chunks for an importer, `count` accurate, 24h TTL set
- `RedisChunkQueueTest` (~5) — same shape against a `\Redis`-shaped fake; verifies `EXPIRE` is set on each key
- `ChunkQueueFactoryTest` (~3) — transient when no env var, redis when env+class+ping succeed, fallback to transients on connection failure
- `ImportBudgetTest` (~5) — time exhaustion, memory exhaustion, `-1` memory_limit treated as unbounded, reason reporting, "checked after first record" semantics
- `MappingTransformsTest` (~10) — each built-in (7), filter override, unknown transform passes through, `has()` reports correctly
- `ImportEngineTest` (~15) — title from explicit rule, title from `title_source` shortcut, title missing → failed, content_template rendering with dot-path, content_template missing tokens → empty, content from explicit rule, mapping rule short form, mapping rule dict form with transform, unknown destination prefix → warning + skipped, identity from `unique_fields` list, identity from legacy `unique_field`, identity composite ordering, missing identity value → failed, mapping rules respected for core/meta/tax bucket assignment
- `PostDestinationTest` (~10) — create when no existing post, update when found by composite identity, default `post_status: publish` when not in core fields, meta written, tax assignment, `wp_insert_post` returning `WP_Error` → failed, identity meta keys always written
- `ReconciliationServiceTest` (~7) — flags removed when missing from current set, restores when reappearing, doesn't touch unchanged, doesn't touch records that were never reconciled, returns accurate counters, idempotent on second run
- `ChunkedProcessorTest` (~8) — full chunk completes in one call, paused mid-chunk returns correct offset, resume from offset skips processed records, `chunk_not_found` returned when queue is empty, `wp_cache_flush_runtime` called every 10 records, advances chunk_index on completion
- `PrepareImportEndpointTest` (~9) — happy path, rejects when active log exists (409), rejects unpublishable importer (400), rejects invalid importer (422), file resolution failure (422), source-fetch error surfaces, reconciliation summary in response, queue purged before enqueue
- `ProcessImportEndpointTest` (~8) — first call (offset required), pause response shape, resume from paused, completes on last chunk (writes `completed_at`), state machine advances correctly, rejects when no active log (409), missing offset → 400
- `ImportControlEndpointTest` (~6) — pause from running, resume from paused, cancel from any active, queue purged on cancel, illegal transitions rejected
- `ImportStatusEndpointTest` (~3) — returns decoded log row, includes cursor and reconciliation, 404 when log not found
- `ImporterRunTest` (integration, ~3) — full prepare→process loop→completed lifecycle round-trip on a small fixture; verifies single-chunk + multi-chunk paths, posts actually created/updated, reconciliation flags a removed record on a second run with one fewer source record
- `Plugin::registerCoreServices` exposes the new services and endpoints; `RestController` routes the four new paths

## Out of Scope (explicit)

- **Destination registry / `DestinationInterface`** — `ImportEngine` depends on `PostDestination` directly. Slice E adds the interface, the registry, and `UserDestination` / `TermDestination`, then refactors the engine constructor.
- **WP-CLI** (§13) — `wp flux-importer run <id>` is its own slice. The pipeline is designed to be drivable from CLI by reusing `ChunkedProcessor::processChunk` in a synchronous loop, but no command class ships here.
- **Schema migration / version 4** — cursor lives in `stats.cursor`, not in dedicated columns. A v4 migration to dedicated columns can come later if status queries become hot.
- **`prepare` endpoint pause/resume** — for very large source fetches, `prepare` itself could exhaust the budget. Not handled in this slice. Practical sources (uploaded files, modest APIs) fit comfortably in one PHP request.
- **Concurrent runs of the same importer** — explicitly forbidden by `409 run_in_progress` from `prepare`.
- **Per-record `meta_query` scaling** — identity lookups use `WP_Query` with a two-key `meta_query` per record. For tens of thousands of records this is O(N) DB hits. Index optimization can come later if it becomes load-bearing.
- **Retry of failed records** — failed records sit in `stats.errors[]` for inspection. There's no "re-run only failed" flow yet; the user re-runs the whole importer, which is idempotent on `unique_fields`.
- **Admin UI for run progress** — Slice E ("Run Import" page).
- **`removed` post status registration** — already shipped in Slice A's `Plugin::registerRemovedPostStatus`.
- **Async/background processing via WP-Cron or Action Scheduler** — out of scope; current model is HTTP-driven polling.

## Risks / Open Questions

- **Cursor in `stats` JSON** instead of dedicated columns. Concurrent writes to the same log row (e.g. cancel arriving during process) need to read-modify-write the JSON. We do read-then-update inside `LogRepository::mergeStats` / `updateCursor` — no row-level lock. Risk: cancel and process can race; the loser's write reverts the winner's. Mitigated because cancel sets `status='cancelled'` *separately* and process checks status *before* writing stats, so the worst case is one stale stats write that's never read.
- **Identity composite separator (`\x1f`).** Using a unit-separator means we can't accept `\x1f` in user identity values. PHP doesn't have a clean "tuple meta_value" pattern in MySQL, and JSON-encoded composites would break exact-match queries. Documented; the chance of a real source value containing a control character is essentially zero.
- **Reconciliation memory.** `ReconciliationService` reads all existing posts for an importer plus all current source records into PHP memory at once. For 100k+ posts this allocates substantial memory. Acceptable for the first cut; if it becomes a problem, the reconciliation pass can be paginated through `WP_Query` cursors.
- **Redis fallback only at boot.** If Redis goes down *during* a run, the impl will throw on the next call. We don't transparently fall back mid-run. The chunk loop catches and surfaces the error as a `failed` chunk; the user resumes after Redis recovers.
- **Memory threshold with `memory_limit = -1`.** PHP's `-1` means unlimited; we treat it as `PHP_INT_MAX`, which means the memory check effectively never trips. Time still wins. Documented; users on unlimited memory should be aware that long imports are bounded only by `MAX_EXECUTION_TIME`.
- **`apply_filters('flux_importer/mapping_transforms', ...)` runs at construction** of `MappingTransforms`. The filter only fires once per request; if a plugin registers transforms after `Plugin::boot()` has wired the container, those transforms won't be picked up. Matches every other registry in the plugin. Documented for plugin authors.
- **`prepare` is long-running.** Source fetch + reconciliation + chunking happens in one HTTP request. For modest sources this is fine; for big sources this hits the same budget the chunk loop handles. Slice D doesn't paginate `prepare`. If a user hits this, the workaround is to chunk the source itself (e.g. paginate the API in `source_config`). Open for a future slice.
- **`ChunkedProcessor` doesn't enforce "one process call at a time per importer".** §12 says "never parallel for the same importer"; we trust the client. If two browser tabs poll concurrently, both could process the same chunk index. Upsert idempotency makes this *safe* (no duplicate posts) but *wasteful*. A row-level lock on the log row could prevent it; we're skipping it for this slice.
