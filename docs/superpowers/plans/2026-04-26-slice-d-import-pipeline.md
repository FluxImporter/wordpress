# Slice D — Chunked Import Pipeline + Post Destination Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add the end-to-end chunked import pipeline (`ChunkQueue` + `ChunkedProcessor` + `ImportEngine` + `ReconciliationService`) with a real `PostDestination` writer and four REST endpoints (`prepare`, `process`, `pause|resume|cancel`, `status`). Posts get created/updated/removed/restored on `unique_fields` identity, runs survive PHP timeouts via client-driven pause/resume, and the existing `fluximporter_logs` row records progress in `stats`.

**Architecture:** A polymorphic `ChunkQueueInterface` with `Transient` and `Redis` impls picked by `ChunkQueueFactory` at boot decouples queue storage from logic. `ChunkedProcessor` is stateless (one chunk per call); `ImportEngine` orchestrates each record (mapping → identity → upsert) and delegates persistence to `PostDestination`. `MappingTransforms` is a pluggable registry filtered through `flux_importer/mapping_transforms`. `ReconciliationService` runs once inside `prepare`, before chunking, to flag removed/restored posts. The four endpoints are the only places that read/merge log rows; the cursor lives inside `stats.cursor` JSON so no schema migration is needed.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10.5.63, PHPStan level 8, Itineris PHPCS. WP API stubs in `tests/wp-functions.php` and `tests/wp-classes.php` are extended in Task 1 before any consumer needs them.

**Reference spec:** `docs/superpowers/specs/2026-04-26-slice-d-import-pipeline-design.md`

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Queue/ChunkQueueInterface.php` | `enqueue(string, int, list<array>): void`, `dequeue(string, int): ?list<array>`, `purge(string): void`, `count(string): int` |
| `src/Queue/TransientChunkQueue.php` | WP transient–backed impl, 24h TTL via `set_transient` |
| `src/Queue/RedisChunkQueue.php` | `\Redis`-shaped backend, JSON-encoded payload, 24h `EXPIRE` |
| `src/Queue/ChunkQueueFactory.php` | Probe `FLUXIMPORTER_REDIS_HOST` + `\Redis` + ping; fall back to transients |
| `src/Importer/ImportBudget.php` | Time + memory exhaustion check, injectable `now`/`mem` callables |
| `src/Importer/MappingTransforms.php` | Built-in transforms + `flux_importer/mapping_transforms` filter |
| `src/Importer/ImportResult.php` | DTO `{status, postId?, error?, warnings}` returned from engine + destination |
| `src/Importer/ChunkResult.php` | DTO `{status, nextChunkIndex, resumeOffset, stats, reason?}` returned from processor |
| `src/Importer/ReconciliationResult.php` | DTO `{removed, restored, currentSet}` returned from reconciliation |
| `src/Importer/ImportEngine.php` | Per-record orchestrator; resolves title/content/mapping/identity; calls destination |
| `src/Importer/PostDestination.php` | The only file that touches `wp_insert_post` / `wp_update_post` / `update_post_meta` / `wp_set_object_terms` |
| `src/Importer/ReconciliationService.php` | Diff fresh source set against existing posts; flag `removed`, restore returnees |
| `src/Importer/ChunkedProcessor.php` | One chunk per call; budget loop; returns `ChunkResult` |
| `src/Api/Endpoints/PrepareImportEndpoint.php` | `POST import/prepare/{id}` — fetch + filter + reconcile + chunk + enqueue + create log |
| `src/Api/Endpoints/ProcessImportEndpoint.php` | `POST import/process` — single-chunk advance with state transitions |
| `src/Api/Endpoints/ImportControlEndpoint.php` | `POST import/pause/{id}` + `import/resume/{id}` + `import/cancel/{id}` |
| `src/Api/Endpoints/ImportStatusEndpoint.php` | `GET import/status/{id}` — decoded log row |

### Created — tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Queue/TransientChunkQueueTest.php` | Round-trip + purge + count + 24h TTL |
| `tests/Unit/Queue/RedisChunkQueueTest.php` | Same shape against `FakeRedis`; `EXPIRE` per key |
| `tests/Unit/Queue/ChunkQueueFactoryTest.php` | Env probe matrix: no env → transient, env+ping → redis, ping fail → transient |
| `tests/Unit/Importer/ImportBudgetTest.php` | Time/memory thresholds, `-1` memory_limit unbounded, reason reporting |
| `tests/Unit/Importer/MappingTransformsTest.php` | Each built-in + override filter + unknown passthrough + `has` |
| `tests/Unit/Importer/ImportEngineTest.php` | Title/content/mapping/identity/transforms + warning paths |
| `tests/Unit/Importer/PostDestinationTest.php` | Insert vs update path, identity meta, tax assignment, `WP_Error` paths |
| `tests/Unit/Importer/ReconciliationServiceTest.php` | Removed/restored/unchanged counters; idempotency |
| `tests/Unit/Importer/ChunkedProcessorTest.php` | Single chunk path, pause mid-chunk, resume from offset, missing chunk |
| `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php` | Happy path + 400/409/422 error matrix |
| `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php` | Pause/resume/complete state machine + missing offset 400 |
| `tests/Unit/Api/Endpoints/ImportControlEndpointTest.php` | pause/resume/cancel state matrix |
| `tests/Unit/Api/Endpoints/ImportStatusEndpointTest.php` | Decoded row + 404 |
| `tests/Unit/Storage/Repositories/LogRepositoryCursorTest.php` | `mergeStats`, `updateCursor`, `findActiveByImporter` |
| `tests/Integration/ImporterRunTest.php` | Full prepare → process loop → completed lifecycle round-trip |
| `tests/Support/FakeRedis.php` | `\Redis`-shaped in-memory fake for `RedisChunkQueueTest` |

### Modified

| Path | Change |
|------|--------|
| `tests/wp-functions.php` | Add `wp_insert_post`, `wp_update_post`, `wp_set_object_terms`, `update_post_meta`, `get_post_meta`, `set_transient`, `get_transient`, `delete_transient`, `wp_cache_flush_runtime`, `absint` |
| `tests/wp-classes.php` | Add `WP_Query` stub supporting two-key `meta_query` AND lookups + `post_status` and `post_type` scoping; bump `wpdb` test reset hook |
| `src/Storage/Repositories/LogRepository.php` | Add `mergeStats`, `updateCursor`, `findActiveByImporter` |
| `src/Plugin.php` | Bind queue/factory/budget/transforms/engine/destination/reconciliation/processor/4 endpoints; append the four new endpoint classes to `RestController` |
| `tests/Unit/PluginTest.php` | Assert each new binding resolves |

---

## Task 1: Extend WP test stubs (foundation) — TDD-light

This task is shared infrastructure; no production code changes. We add the stubs every later task depends on. The "test" is the existing suite still passing — no new behavior asserted yet.

**Files:**
- Modify: `tests/wp-functions.php`
- Modify: `tests/wp-classes.php`

- [ ] **Step 1: Extend `tests/wp-functions.php` with post + meta + tax + transient + cache stubs**

Append the following to `tests/wp-functions.php`, just before the trailing `if (! defined('ABSPATH'))` line. Initialize the new globals at the top of the file alongside the existing `wp_test_calls`/`wp_test_options`/etc.

```php
$GLOBALS['wp_test_posts']        ??= [];
$GLOBALS['wp_test_postmeta']     ??= [];
$GLOBALS['wp_test_terms']        ??= [];
$GLOBALS['wp_test_post_id_seq']  ??= 0;
$GLOBALS['wp_test_transients']   ??= [];
$GLOBALS['wp_test_cache_flushes'] ??= 0;
```

Then append these stubs:

```php
if (! function_exists('absint')) {
    function absint(mixed $value): int
    {
        return abs((int) $value);
    }
}

if (! function_exists('set_transient')) {
    function set_transient(string $key, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['wp_test_transients'][$key] = [
            'value'      => $value,
            'expiration' => $expiration,
        ];
        return true;
    }
}

if (! function_exists('get_transient')) {
    function get_transient(string $key): mixed
    {
        return $GLOBALS['wp_test_transients'][$key]['value'] ?? false;
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient(string $key): bool
    {
        $existed = array_key_exists($key, $GLOBALS['wp_test_transients']);
        unset($GLOBALS['wp_test_transients'][$key]);
        return $existed;
    }
}

if (! function_exists('wp_cache_flush_runtime')) {
    function wp_cache_flush_runtime(): bool
    {
        $GLOBALS['wp_test_cache_flushes']++;
        return true;
    }
}

if (! function_exists('wp_insert_post')) {
    /**
     * @param array<string, mixed> $postarr
     */
    function wp_insert_post(array $postarr, bool $wpError = false): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_override'])) {
            return $GLOBALS['wp_test_insert_override'];
        }
        $id = ++$GLOBALS['wp_test_post_id_seq'];
        $GLOBALS['wp_test_posts'][$id] = array_merge(
            ['ID' => $id, 'post_status' => 'publish', 'post_type' => 'post'],
            $postarr,
            ['ID' => $id]
        );
        return $id;
    }
}

if (! function_exists('wp_update_post')) {
    /**
     * @param array<string, mixed> $postarr
     */
    function wp_update_post(array $postarr, bool $wpError = false): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_override'])) {
            return $GLOBALS['wp_test_update_override'];
        }
        $id = (int) ($postarr['ID'] ?? 0);
        if ($id <= 0 || ! isset($GLOBALS['wp_test_posts'][$id])) {
            return $wpError ? new WP_Error('invalid_post', 'Post not found') : 0;
        }
        $GLOBALS['wp_test_posts'][$id] = array_merge($GLOBALS['wp_test_posts'][$id], $postarr);
        return $id;
    }
}

if (! function_exists('update_post_meta')) {
    function update_post_meta(int $postId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_postmeta'][$postId][$key] = $value;
        return true;
    }
}

if (! function_exists('get_post_meta')) {
    function get_post_meta(int $postId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_postmeta'][$postId] ?? [];
        if ('' === $key) {
            return $bag;
        }
        if (! array_key_exists($key, $bag)) {
            return $single ? '' : [];
        }
        $value = $bag[$key];
        return $single ? $value : [$value];
    }
}

if (! function_exists('wp_set_object_terms')) {
    /**
     * @param int|list<int|string> $terms
     * @return list<int>|WP_Error
     */
    function wp_set_object_terms(int $objectId, int|array $terms, string $taxonomy, bool $append = false): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_set_terms_override'])) {
            return $GLOBALS['wp_test_set_terms_override'];
        }
        $list = is_array($terms) ? $terms : [$terms];
        $GLOBALS['wp_test_terms'][$objectId][$taxonomy] = $append
            ? array_values(array_unique(array_merge(
                $GLOBALS['wp_test_terms'][$objectId][$taxonomy] ?? [],
                $list
            )))
            : array_values($list);
        return array_map('intval', range(1, count($list)));
    }
}
```

- [ ] **Step 2: Add `WP_Query` stub to `tests/wp-classes.php`**

Append to `tests/wp-classes.php` (after the `wpdb` block) a stub that supports two-key `meta_query` AND lookups against `$GLOBALS['wp_test_posts']` + `$GLOBALS['wp_test_postmeta']`:

```php
if (! class_exists('WP_Query')) {
    /**
     * Minimal WP_Query stub. Supports:
     *   - post_type (string)
     *   - post_status (string|'any'|list<string>|'NOT IN' compare)
     *   - posts_per_page (int; -1 means all)
     *   - meta_query: list of {key, value, compare?='='} with implicit AND
     * Returns matching post IDs in $this->posts (as int IDs) and exposes
     * found_posts. Does NOT honor pagination, ordering, or other args.
     */
    class WP_Query
    {
        /** @var list<int> */
        public array $posts = [];
        public int $found_posts = 0;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $postType = $args['post_type'] ?? 'post';
            $status   = $args['post_status'] ?? 'publish';
            $metaQuery = $args['meta_query'] ?? [];
            $perPage = (int) ($args['posts_per_page'] ?? 10);

            $matches = [];
            foreach ($GLOBALS['wp_test_posts'] ?? [] as $id => $post) {
                if (is_string($postType) && 'any' !== $postType && ($post['post_type'] ?? '') !== $postType) {
                    continue;
                }
                if (! $this->statusMatches($post['post_status'] ?? '', $status)) {
                    continue;
                }
                if (is_array($metaQuery) && ! $this->metaMatches((int) $id, $metaQuery)) {
                    continue;
                }
                $matches[] = (int) $id;
            }
            $this->found_posts = count($matches);
            $this->posts = $perPage < 0 ? $matches : array_slice($matches, 0, $perPage);
        }

        private function statusMatches(string $current, mixed $expected): bool
        {
            if ('any' === $expected) {
                return ! in_array($current, ['trash', 'auto-draft'], true);
            }
            if (is_array($expected)) {
                if (isset($expected['compare']) && 'NOT IN' === $expected['compare']) {
                    /** @var list<string> $list */
                    $list = $expected['value'] ?? [];
                    return ! in_array($current, $list, true);
                }
                return in_array($current, array_values($expected), true);
            }
            return (string) $expected === $current;
        }

        /**
         * @param array<int|string, mixed> $metaQuery
         */
        private function metaMatches(int $postId, array $metaQuery): bool
        {
            $bag = $GLOBALS['wp_test_postmeta'][$postId] ?? [];
            foreach ($metaQuery as $key => $clause) {
                if ('relation' === $key) {
                    continue;
                }
                if (! is_array($clause) || ! isset($clause['key'])) {
                    continue;
                }
                $compare = (string) ($clause['compare'] ?? '=');
                $expected = $clause['value'] ?? null;
                $actual = $bag[$clause['key']] ?? null;
                if ('=' === $compare) {
                    if ((string) $actual !== (string) $expected) {
                        return false;
                    }
                    continue;
                }
                if ('EXISTS' === $compare) {
                    if (! array_key_exists($clause['key'], $bag)) {
                        return false;
                    }
                    continue;
                }
                return false;
            }
            return true;
        }
    }
}
```

- [ ] **Step 3: Run full suite to confirm no regressions**

Run: `composer test`
Expected: same green count as before this task (Slice C ended at 216; this task adds 0 tests).

- [ ] **Step 4: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean. (Stub files are excluded from PHPStan analysis paths, but the new globals/types should still pass.)

- [ ] **Step 5: Commit**

```bash
git add tests/wp-functions.php tests/wp-classes.php
git commit -m "test(slice-d): extend WP stubs for posts, meta, terms, transients"
```

---

## Task 2: ChunkQueueInterface + TransientChunkQueue — TDD

**Files:**
- Create: `src/Queue/ChunkQueueInterface.php`
- Create: `src/Queue/TransientChunkQueue.php`
- Create: `tests/Unit/Queue/TransientChunkQueueTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\TransientChunkQueue;
use PHPUnit\Framework\TestCase;

final class TransientChunkQueueTest extends TestCase
{
    private TransientChunkQueue $queue;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_transients'] = [];
        $this->queue = new TransientChunkQueue();
    }

    public function test_enqueue_then_dequeue_returns_records(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_missing_index_returns_null(): void
    {
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_is_peek_not_pop(): void
    {
        $records = [['a' => 1]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_count_reads_companion_key(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->enqueue('imp-1', 2, [['a' => 3]]);
        self::assertSame(3, $this->queue->count('imp-1'));
    }

    public function test_count_zero_when_unknown_importer(): void
    {
        self::assertSame(0, $this->queue->count('unknown'));
    }

    public function test_purge_removes_all_chunks_and_count(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->purge('imp-1');
        self::assertNull($this->queue->dequeue('imp-1', 0));
        self::assertNull($this->queue->dequeue('imp-1', 1));
        self::assertSame(0, $this->queue->count('imp-1'));
    }

    public function test_enqueue_sets_24_hour_ttl(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        self::assertSame(86400, $GLOBALS['wp_test_transients']['fluximporter_chunk_imp-1_0']['expiration']);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Queue/TransientChunkQueueTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ChunkQueueInterface`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

interface ChunkQueueInterface
{
    /**
     * @param list<array<string, mixed>> $records
     */
    public function enqueue(string $importerId, int $index, array $records): void;

    /**
     * @return list<array<string, mixed>>|null
     */
    public function dequeue(string $importerId, int $index): ?array;

    public function purge(string $importerId): void;

    public function count(string $importerId): int;
}
```

- [ ] **Step 4: Implement `TransientChunkQueue`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class TransientChunkQueue implements ChunkQueueInterface
{
    public const TTL_SECONDS = 86400;

    public function enqueue(string $importerId, int $index, array $records): void
    {
        set_transient($this->chunkKey($importerId, $index), $records, self::TTL_SECONDS);

        $count = (int) get_transient($this->countKey($importerId));
        $newCount = max($count, $index + 1);
        set_transient($this->countKey($importerId), $newCount, self::TTL_SECONDS);
    }

    public function dequeue(string $importerId, int $index): ?array
    {
        $records = get_transient($this->chunkKey($importerId, $index));
        if (false === $records || ! is_array($records)) {
            return null;
        }
        /** @var list<array<string, mixed>> $records */
        return $records;
    }

    public function purge(string $importerId): void
    {
        $count = $this->count($importerId);
        for ($i = 0; $i < $count; $i++) {
            delete_transient($this->chunkKey($importerId, $i));
        }
        delete_transient($this->countKey($importerId));
    }

    public function count(string $importerId): int
    {
        $count = get_transient($this->countKey($importerId));
        return false === $count ? 0 : (int) $count;
    }

    private function chunkKey(string $importerId, int $index): string
    {
        return sprintf('fluximporter_chunk_%s_%d', $importerId, $index);
    }

    private function countKey(string $importerId): string
    {
        return sprintf('fluximporter_chunk_count_%s', $importerId);
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Queue/TransientChunkQueueTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 6: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 7: Commit**

```bash
git add src/Queue/ChunkQueueInterface.php src/Queue/TransientChunkQueue.php tests/Unit/Queue/TransientChunkQueueTest.php
git commit -m "feat(slice-d): add ChunkQueueInterface and TransientChunkQueue"
```

---

## Task 3: RedisChunkQueue + FakeRedis fixture — TDD

**Files:**
- Create: `tests/Support/FakeRedis.php`
- Create: `src/Queue/RedisChunkQueue.php`
- Create: `tests/Unit/Queue/RedisChunkQueueTest.php`

- [ ] **Step 1: Implement `FakeRedis` fixture**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * \Redis-shaped in-memory fake. Tracks `setex`, `get`, `del`, `keys`, `expire`,
 * and `ping` so tests can verify TTL is set per key.
 */
final class FakeRedis
{
    /** @var array<string, string> */
    public array $store = [];

    /** @var array<string, int> */
    public array $expirations = [];

    public bool $pingReturns = true;

    public function ping(): bool
    {
        return $this->pingReturns;
    }

    public function setex(string $key, int $ttl, string $value): bool
    {
        $this->store[$key] = $value;
        $this->expirations[$key] = $ttl;
        return true;
    }

    public function get(string $key): string|false
    {
        return $this->store[$key] ?? false;
    }

    /**
     * @param string|list<string> $keys
     */
    public function del(string|array $keys): int
    {
        $list = is_array($keys) ? $keys : [$keys];
        $removed = 0;
        foreach ($list as $key) {
            if (array_key_exists($key, $this->store)) {
                unset($this->store[$key], $this->expirations[$key]);
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * @return list<string>
     */
    public function keys(string $pattern): array
    {
        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';
        return array_values(array_filter(
            array_keys($this->store),
            static fn (string $key): bool => 1 === preg_match($regex, $key)
        ));
    }
}
```

- [ ] **Step 2: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class RedisChunkQueueTest extends TestCase
{
    private FakeRedis $redis;
    private RedisChunkQueue $queue;

    protected function setUp(): void
    {
        $this->redis = new FakeRedis();
        $this->queue = new RedisChunkQueue($this->redis);
    }

    public function test_enqueue_writes_json_payload_with_24h_ttl(): void
    {
        $records = [['a' => 1]];
        $this->queue->enqueue('imp-1', 0, $records);
        $key = 'fluximporter_chunk_imp-1_0';
        self::assertSame(json_encode($records), $this->redis->store[$key]);
        self::assertSame(86400, $this->redis->expirations[$key]);
    }

    public function test_dequeue_decodes_json_payload(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_returns_null_for_missing_chunk(): void
    {
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_count_reads_companion_key(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        self::assertSame(2, $this->queue->count('imp-1'));
    }

    public function test_purge_removes_all_keys_for_importer(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->enqueue('imp-2', 0, [['b' => 1]]);
        $this->queue->purge('imp-1');
        self::assertNull($this->queue->dequeue('imp-1', 0));
        self::assertNull($this->queue->dequeue('imp-1', 1));
        self::assertSame(0, $this->queue->count('imp-1'));
        self::assertNotNull($this->queue->dequeue('imp-2', 0));
    }
}
```

- [ ] **Step 3: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Queue/RedisChunkQueueTest.php`
Expected: class not found.

- [ ] **Step 4: Implement `RedisChunkQueue`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class RedisChunkQueue implements ChunkQueueInterface
{
    public const TTL_SECONDS = 86400;

    /**
     * The redis connection. Typed as `object` because `\Redis` is optional
     * (only present when the ext-redis extension is installed); the factory
     * is responsible for handing in a real instance or a `\Redis`-shaped fake.
     */
    public function __construct(private readonly object $redis)
    {
    }

    public function enqueue(string $importerId, int $index, array $records): void
    {
        $payload = (string) wp_json_encode($records);
        // @phpstan-ignore-next-line method.notFound -- $redis is duck-typed to \Redis
        $this->redis->setex($this->chunkKey($importerId, $index), self::TTL_SECONDS, $payload);

        $countKey = $this->countKey($importerId);
        // @phpstan-ignore-next-line method.notFound
        $current = (int) ($this->redis->get($countKey) ?: 0);
        $next = max($current, $index + 1);
        // @phpstan-ignore-next-line method.notFound
        $this->redis->setex($countKey, self::TTL_SECONDS, (string) $next);
    }

    public function dequeue(string $importerId, int $index): ?array
    {
        // @phpstan-ignore-next-line method.notFound
        $payload = $this->redis->get($this->chunkKey($importerId, $index));
        if (false === $payload || ! is_string($payload)) {
            return null;
        }
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            return null;
        }
        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    public function purge(string $importerId): void
    {
        // @phpstan-ignore-next-line method.notFound
        $keys = $this->redis->keys(sprintf('fluximporter_chunk_%s_*', $importerId));
        if (is_array($keys) && [] !== $keys) {
            // @phpstan-ignore-next-line method.notFound
            $this->redis->del($keys);
        }
        // @phpstan-ignore-next-line method.notFound
        $this->redis->del($this->countKey($importerId));
    }

    public function count(string $importerId): int
    {
        // @phpstan-ignore-next-line method.notFound
        $value = $this->redis->get($this->countKey($importerId));
        if (false === $value || ! is_string($value)) {
            return 0;
        }
        return (int) $value;
    }

    private function chunkKey(string $importerId, int $index): string
    {
        return sprintf('fluximporter_chunk_%s_%d', $importerId, $index);
    }

    private function countKey(string $importerId): string
    {
        return sprintf('fluximporter_chunk_count_%s', $importerId);
    }
}
```

- [ ] **Step 5: Register `tests/Support` in PSR-4 autoload-dev**

Edit `composer.json`'s `autoload-dev.psr-4` to include `"FluxImporter\\Tests\\Support\\": "tests/Support/"` if it isn't already covered. After editing, run `composer dump-autoload`.

- [ ] **Step 6: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Queue/RedisChunkQueueTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 7: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 8: Commit**

```bash
git add src/Queue/RedisChunkQueue.php tests/Support/FakeRedis.php tests/Unit/Queue/RedisChunkQueueTest.php composer.json composer.lock
git commit -m "feat(slice-d): add RedisChunkQueue with FakeRedis test fixture"
```

---

## Task 4: ChunkQueueFactory — TDD

**Files:**
- Create: `src/Queue/ChunkQueueFactory.php`
- Create: `tests/Unit/Queue/ChunkQueueFactoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\ChunkQueueFactory;
use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class ChunkQueueFactoryTest extends TestCase
{
    public function test_returns_transient_queue_when_redis_env_var_missing(): void
    {
        $factory = new ChunkQueueFactory(envHost: null, redisFactory: null);
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_returns_redis_queue_when_env_set_and_ping_succeeds(): void
    {
        $fake = new FakeRedis();
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static fn (): object => $fake,
        );
        self::assertInstanceOf(RedisChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_ping_fails(): void
    {
        $fake = new FakeRedis();
        $fake->pingReturns = false;
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static fn (): object => $fake,
        );
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_redis_factory_throws(): void
    {
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static function (): object {
                throw new \RuntimeException('connect failed');
            },
        );
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Queue/ChunkQueueFactoryTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ChunkQueueFactory`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class ChunkQueueFactory
{
    /**
     * @param (callable(): object)|null $redisFactory
     */
    public function __construct(
        private readonly ?string $envHost = null,
        private readonly mixed $redisFactory = null,
    ) {
    }

    public function create(): ChunkQueueInterface
    {
        $host = $this->envHost
            ?? (defined('FLUXIMPORTER_REDIS_HOST') ? (string) constant('FLUXIMPORTER_REDIS_HOST') : null);
        if (null === $host || '' === $host) {
            return new TransientChunkQueue();
        }

        try {
            /** @var (callable(): object)|null $redisFactory */
            $redisFactory = $this->redisFactory ?? $this->defaultRedisFactory($host);
            if (null === $redisFactory) {
                return new TransientChunkQueue();
            }
            $redis = $redisFactory();
            // @phpstan-ignore-next-line method.notFound
            if (true !== $redis->ping()) {
                return new TransientChunkQueue();
            }
            return new RedisChunkQueue($redis);
        } catch (\Throwable $e) {
            error_log('[FluxImporter] Redis queue unavailable, falling back to transients: ' . $e->getMessage());
            return new TransientChunkQueue();
        }
    }

    /**
     * @return (callable(): object)|null
     */
    private function defaultRedisFactory(string $host): ?callable
    {
        if (! class_exists('\Redis')) {
            return null;
        }
        return static function () use ($host): object {
            /** @var class-string $class */
            $class = '\Redis';
            $client = new $class();
            // @phpstan-ignore-next-line method.notFound
            $client->connect($host, 6379, 1.0);
            return $client;
        };
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Queue/ChunkQueueFactoryTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Queue/ChunkQueueFactory.php tests/Unit/Queue/ChunkQueueFactoryTest.php
git commit -m "feat(slice-d): add ChunkQueueFactory with Redis-fallback probe"
```

---

## Task 5: ImportBudget — TDD

**Files:**
- Create: `src/Importer/ImportBudget.php`
- Create: `tests/Unit/Importer/ImportBudgetTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\ImportBudget;
use PHPUnit\Framework\TestCase;

final class ImportBudgetTest extends TestCase
{
    public function test_fresh_budget_is_not_exhausted(): void
    {
        $now = 1000.0;
        $budget = new ImportBudget(
            now: static function () use (&$now): float { return $now; },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        self::assertFalse($budget->exhausted());
    }

    public function test_time_threshold_trips_after_max_execution_time(): void
    {
        $now = 1000.0;
        $budget = new ImportBudget(
            now: static function () use (&$now): float { return $now; },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        $now += 26.0;
        self::assertTrue($budget->exhausted());
        self::assertSame('time', $budget->reason());
    }

    public function test_memory_threshold_trips_above_85_percent(): void
    {
        $mem = 0;
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static function () use (&$mem): int { return $mem; },
            memoryLimitBytes: 1000,
        );
        $budget->start();
        $mem = 900;
        self::assertTrue($budget->exhausted());
        self::assertSame('memory', $budget->reason());
    }

    public function test_negative_one_memory_limit_is_unbounded(): void
    {
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static fn (): int => PHP_INT_MAX,
            memoryLimitBytes: -1,
        );
        $budget->start();
        self::assertFalse($budget->exhausted());
    }

    public function test_reason_defaults_to_time_when_neither_tripped(): void
    {
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        self::assertSame('time', $budget->reason());
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportBudgetTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ImportBudget`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ImportBudget
{
    public const MAX_EXECUTION_TIME = 25;
    public const MEMORY_THRESHOLD = 0.85;

    private ?float $startedAt = null;

    /** @var callable(): float */
    private $nowFn;

    /** @var callable(): int */
    private $memFn;

    private int $memoryLimitBytes;

    /**
     * @param (callable(): float)|null $now
     * @param (callable(): int)|null   $mem
     */
    public function __construct(
        ?callable $now = null,
        ?callable $mem = null,
        ?int $memoryLimitBytes = null,
    ) {
        $this->nowFn = $now ?? static fn (): float => microtime(true);
        $this->memFn = $mem ?? static fn (): int => memory_get_usage(true);
        $this->memoryLimitBytes = $memoryLimitBytes ?? self::detectMemoryLimit();
    }

    public function start(): void
    {
        $this->startedAt = ($this->nowFn)();
    }

    public function exhausted(): bool
    {
        if (null === $this->startedAt) {
            return false;
        }
        if ($this->timeExhausted()) {
            return true;
        }
        return $this->memoryExhausted();
    }

    public function reason(): string
    {
        if ($this->memoryExhausted()) {
            return 'memory';
        }
        return 'time';
    }

    private function timeExhausted(): bool
    {
        if (null === $this->startedAt) {
            return false;
        }
        return (($this->nowFn)() - $this->startedAt) > self::MAX_EXECUTION_TIME;
    }

    private function memoryExhausted(): bool
    {
        if ($this->memoryLimitBytes <= 0) {
            return false;
        }
        return ((($this->memFn)()) / $this->memoryLimitBytes) > self::MEMORY_THRESHOLD;
    }

    private static function detectMemoryLimit(): int
    {
        $raw = (string) ini_get('memory_limit');
        if ('-1' === $raw || '' === $raw) {
            return -1;
        }
        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;
        return match ($unit) {
            'g'     => $value * 1024 * 1024 * 1024,
            'm'     => $value * 1024 * 1024,
            'k'     => $value * 1024,
            default => $value,
        };
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportBudgetTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Importer/ImportBudget.php tests/Unit/Importer/ImportBudgetTest.php
git commit -m "feat(slice-d): add ImportBudget time/memory guard"
```

---

## Task 6: MappingTransforms — TDD

**Files:**
- Create: `src/Importer/MappingTransforms.php`
- Create: `tests/Unit/Importer/MappingTransformsTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;

final class MappingTransformsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_trim_strips_whitespace(): void
    {
        self::assertSame('hello', (new MappingTransforms())->apply('trim', '  hello  '));
    }

    public function test_lowercase_changes_case(): void
    {
        self::assertSame('hello', (new MappingTransforms())->apply('lowercase', 'HELLO'));
    }

    public function test_uppercase_changes_case(): void
    {
        self::assertSame('HELLO', (new MappingTransforms())->apply('uppercase', 'hello'));
    }

    public function test_strip_tags_removes_html(): void
    {
        self::assertSame('hi', (new MappingTransforms())->apply('strip_tags', '<b>hi</b>'));
    }

    public function test_absint_returns_absolute_int(): void
    {
        self::assertSame(7, (new MappingTransforms())->apply('absint', '-7'));
    }

    public function test_intval_casts_to_int(): void
    {
        self::assertSame(42, (new MappingTransforms())->apply('intval', '42abc'));
    }

    public function test_to_bool_casts_to_bool(): void
    {
        self::assertTrue((new MappingTransforms())->apply('to_bool', '1'));
        self::assertFalse((new MappingTransforms())->apply('to_bool', ''));
    }

    public function test_unknown_transform_passes_value_through(): void
    {
        self::assertSame('x', (new MappingTransforms())->apply('does_not_exist', 'x'));
    }

    public function test_has_returns_true_for_built_ins(): void
    {
        self::assertTrue((new MappingTransforms())->has('trim'));
    }

    public function test_has_returns_false_for_unknown(): void
    {
        self::assertFalse((new MappingTransforms())->has('does_not_exist'));
    }

    public function test_filter_can_register_a_new_transform(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['reverse'] = static fn (mixed $v): mixed => is_string($v) ? strrev($v) : $v;
            return $defaults;
        };
        $t = new MappingTransforms();
        self::assertTrue($t->has('reverse'));
        self::assertSame('cba', $t->apply('reverse', 'abc'));
    }

    public function test_filter_can_override_a_built_in(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['trim'] = static fn (mixed $v): mixed => '[' . (string) $v . ']';
            return $defaults;
        };
        self::assertSame('[abc]', (new MappingTransforms())->apply('trim', 'abc'));
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/MappingTransformsTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `MappingTransforms`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class MappingTransforms
{
    /** @var array<string, callable(mixed): mixed> */
    private array $registry;

    public function __construct()
    {
        $defaults = [
            'trim'       => static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v,
            'lowercase'  => static fn (mixed $v): mixed => is_string($v) ? strtolower($v) : $v,
            'uppercase'  => static fn (mixed $v): mixed => is_string($v) ? strtoupper($v) : $v,
            'strip_tags' => static fn (mixed $v): mixed => is_string($v) ? strip_tags($v) : $v,
            'absint'     => static fn (mixed $v): mixed => absint($v),
            'intval'     => static fn (mixed $v): mixed => (int) $v,
            'to_bool'    => static fn (mixed $v): mixed => (bool) $v,
        ];

        /** @var array<string, callable(mixed): mixed> $registry */
        $registry = apply_filters('flux_importer/mapping_transforms', $defaults);
        $this->registry = $registry;
    }

    public function apply(string $name, mixed $value): mixed
    {
        if (! isset($this->registry[$name])) {
            return $value;
        }
        return ($this->registry[$name])($value);
    }

    public function has(string $name): bool
    {
        return isset($this->registry[$name]);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/MappingTransformsTest.php`
Expected: `OK (12 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Importer/MappingTransforms.php tests/Unit/Importer/MappingTransformsTest.php
git commit -m "feat(slice-d): add MappingTransforms registry with built-ins"
```

---

## Task 7: PostDestination + ImportResult DTO — TDD

**Files:**
- Create: `src/Importer/ImportResult.php`
- Create: `src/Importer/PostDestination.php`
- Create: `tests/Unit/Importer/PostDestinationTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\PostDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class PostDestinationTest extends TestCase
{
    private PostDestination $destination;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        $this->destination = new PostDestination();
    }

    public function test_creates_post_when_no_match_exists(): void
    {
        $result = $this->destination->upsert(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: 'Body',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            postType: 'post',
        );
        self::assertSame('created', $result->status);
        self::assertNotNull($result->postId);
        self::assertSame('Hello', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('Body', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_default_post_status_is_publish(): void
    {
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], ['sku' => 'A1'], [], 'post'
        );
        self::assertSame('publish', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_explicit_core_post_status_is_respected(): void
    {
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', ['post_status' => 'draft'], ['sku' => 'A1'], [], 'post'
        );
        self::assertSame('draft', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_writes_identity_meta_keys(): void
    {
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], [], [], 'post'
        );
        self::assertSame('imp-1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_importer_id']);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_writes_meta_bucket(): void
    {
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], ['sku' => 'A1', 'price' => 9.99], [], 'post'
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame(9.99, $GLOBALS['wp_test_postmeta'][$result->postId]['price']);
    }

    public function test_assigns_terms(): void
    {
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], ['sku' => 'A1'], ['category' => ['News']], 'post'
        );
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_updates_existing_post_matched_by_identity(): void
    {
        $first = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Old Title', '', [], ['sku' => 'A1'], [], 'post'
        );
        $second = $this->destination->upsert(
            'sku=A1', 'imp-1', 'New Title', '', [], ['sku' => 'A1'], [], 'post'
        );
        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$second->postId]['post_title']);
    }

    public function test_returns_failed_when_insert_returns_wp_error(): void
    {
        $GLOBALS['wp_test_insert_override'] = new WP_Error('boom', 'something exploded');
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], ['sku' => 'A1'], [], 'post'
        );
        self::assertSame('failed', $result->status);
        self::assertSame('something exploded', $result->error);
    }

    public function test_returns_failed_when_update_returns_wp_error(): void
    {
        $first = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Old', '', [], ['sku' => 'A1'], [], 'post'
        );
        $GLOBALS['wp_test_update_override'] = new WP_Error('boom', 'update failed');
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'New', '', [], ['sku' => 'A1'], [], 'post'
        );
        self::assertSame('failed', $result->status);
        self::assertSame('update failed', $result->error);
    }

    public function test_records_warning_when_term_assignment_returns_wp_error(): void
    {
        $GLOBALS['wp_test_set_terms_override'] = new WP_Error('tax', 'tax failed');
        $result = $this->destination->upsert(
            'sku=A1', 'imp-1', 'Hello', '', [], ['sku' => 'A1'], ['category' => ['News']], 'post'
        );
        self::assertSame('created', $result->status);
        self::assertContains('tax_assignment_failed:category:tax failed', $result->warnings);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/PostDestinationTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ImportResult`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ImportResult
{
    /**
     * @param 'created'|'updated'|'skipped'|'failed' $status
     * @param list<string>                            $warnings
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $postId = null,
        public readonly ?string $error = null,
        public readonly array $warnings = [],
    ) {
    }

    /**
     * @param list<string> $warnings
     */
    public static function created(int $postId, array $warnings = []): self
    {
        return new self('created', $postId, null, $warnings);
    }

    /**
     * @param list<string> $warnings
     */
    public static function updated(int $postId, array $warnings = []): self
    {
        return new self('updated', $postId, null, $warnings);
    }

    /**
     * @param list<string> $warnings
     */
    public static function skipped(string $reason, array $warnings = []): self
    {
        return new self('skipped', null, $reason, $warnings);
    }

    /**
     * @param list<string> $warnings
     */
    public static function failed(string $error, array $warnings = []): self
    {
        return new self('failed', null, $error, $warnings);
    }
}
```

- [ ] **Step 4: Implement `PostDestination`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use WP_Error;
use WP_Query;

final class PostDestination
{
    public const META_IMPORTER_ID = '_flux_importer_id';
    public const META_UNIQUE_VALUE = '_flux_unique_value';

    /**
     * @param array<string, mixed>      $coreFields
     * @param array<string, mixed>      $meta
     * @param array<string, list<mixed>> $taxAssignments
     */
    public function upsert(
        string $compositeIdentity,
        string $importerId,
        string $title,
        string $content,
        array $coreFields,
        array $meta,
        array $taxAssignments,
        string $postType,
    ): ImportResult {
        $existingId = $this->findExistingPost($importerId, $compositeIdentity, $postType);

        $postArgs = array_merge(
            ['post_status' => 'publish'],
            $coreFields,
            [
                'post_title'   => $title,
                'post_content' => $content,
                'post_type'    => $postType,
            ],
        );

        if (null !== $existingId) {
            $postArgs['ID'] = $existingId;
            $result = wp_update_post($postArgs, true);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $postId = (int) $result;
            $warnings = $this->writeAuxiliaryData($postId, $importerId, $compositeIdentity, $meta, $taxAssignments);
            return ImportResult::updated($postId, $warnings);
        }

        $result = wp_insert_post($postArgs, true);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        if (! is_int($result) || $result <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $warnings = $this->writeAuxiliaryData($result, $importerId, $compositeIdentity, $meta, $taxAssignments);
        return ImportResult::created($result, $warnings);
    }

    private function findExistingPost(string $importerId, string $compositeIdentity, string $postType): ?int
    {
        $query = new WP_Query([
            'post_type'      => $postType,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'meta_query'     => [
                'relation' => 'AND',
                ['key' => self::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => self::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);
        return [] === $query->posts ? null : (int) $query->posts[0];
    }

    /**
     * @param  array<string, mixed>      $meta
     * @param  array<string, list<mixed>> $taxAssignments
     * @return list<string>
     */
    private function writeAuxiliaryData(
        int $postId,
        string $importerId,
        string $compositeIdentity,
        array $meta,
        array $taxAssignments,
    ): array {
        update_post_meta($postId, self::META_IMPORTER_ID, $importerId);
        update_post_meta($postId, self::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_post_meta($postId, (string) $key, $value);
        }

        $warnings = [];
        foreach ($taxAssignments as $taxonomy => $terms) {
            $result = wp_set_object_terms($postId, $terms, $taxonomy, false);
            if ($result instanceof WP_Error) {
                $warnings[] = sprintf('tax_assignment_failed:%s:%s', $taxonomy, $result->get_error_message());
            }
        }
        return $warnings;
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/PostDestinationTest.php`
Expected: `OK (10 tests)`.

- [ ] **Step 6: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 7: Commit**

```bash
git add src/Importer/ImportResult.php src/Importer/PostDestination.php tests/Unit/Importer/PostDestinationTest.php
git commit -m "feat(slice-d): add PostDestination upsert with composite identity"
```

---

## Task 8: ImportEngine — TDD

**Files:**
- Create: `src/Importer/ImportEngine.php`
- Create: `tests/Unit/Importer/ImportEngineTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\PostDestination;
use PHPUnit\Framework\TestCase;

final class ImportEngineTest extends TestCase
{
    private ImportEngine $engine;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        $GLOBALS['wp_test_filters'] = [];
        $this->engine = new ImportEngine(new MappingTransforms(), new PostDestination());
    }

    public function test_creates_post_with_title_from_explicit_rule(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hello'],
            [
                'importer_id'   => 'imp-1',
                'post_type'     => 'post',
                'unique_fields' => ['sku'],
                'name'          => 'post_title',
                'name_meta'     => 'meta_sku',
            ],
            'imp-1',
        );
        // Falls through; supply unique value via mapping rule:
        $result = $this->engine->import(
            ['name' => 'Hello', 'code' => 'A1'],
            [
                'name' => 'post_title',
                'code' => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
        self::assertSame('Hello', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
    }

    public function test_resolves_title_from_title_source_shortcut(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
        self::assertSame('Hi', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
    }

    public function test_explicit_post_title_rule_beats_title_source(): void
    {
        $result = $this->engine->import(
            ['preferred' => 'Real', 'fallback' => 'Fallback', 'code' => 'A1'],
            [
                'title_source' => 'fallback',
                'preferred'    => 'post_title',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('Real', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
    }

    public function test_missing_title_returns_failed(): void
    {
        $result = $this->engine->import(
            ['code' => 'A1'],
            ['code' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('failed', $result->status);
        self::assertSame('title_required', $result->error);
    }

    public function test_content_template_renders_dot_path(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'author' => ['name' => 'Ada'], 'code' => 'A1'],
            [
                'title_source'     => 'name',
                'content_template' => 'By {{author.name}}',
                'code'             => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('By Ada', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_content_template_missing_token_renders_empty(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1'],
            [
                'title_source'     => 'name',
                'content_template' => 'By {{author.name}}',
                'code'             => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('By ', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_explicit_post_content_rule_used_when_no_template(): void
    {
        $result = $this->engine->import(
            ['name' => 'Hi', 'body' => 'BODY', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'body'         => 'post_content',
                'code'         => 'meta_sku',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('BODY', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_dict_form_mapping_rule_with_transform(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => '  A1  '],
            [
                'title_source' => 'name',
                'code'         => ['field' => 'meta_sku', 'transform' => 'trim'],
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
    }

    public function test_unknown_transform_passes_through_with_warning(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1'],
            [
                'title_source' => 'name',
                'code'         => ['field' => 'meta_sku', 'transform' => 'does_not_exist'],
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertContains('unknown_transform:does_not_exist', $result->warnings);
    }

    public function test_unknown_destination_prefix_records_warning_and_skips(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1', 'extra' => 'X'],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'extra'        => 'mystery_X',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertContains('unknown_destination:mystery_X', $result->warnings);
    }

    public function test_taxonomy_mapping_assigns_terms(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'code' => 'A1', 'cat' => ['News', 'Tips']],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'cat'          => 'tax_category',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame(['News', 'Tips'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_identity_uses_unique_fields_list_in_order(): void
    {
        $first = $this->engine->import(
            ['name' => 'hi', 'a' => 'X', 'b' => 'Y'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
                'b'            => 'meta_b',
            ],
            'imp-1',
            'post',
            ['a', 'b'],
        );
        self::assertSame('a=X' . "\x1f" . 'b=Y', $GLOBALS['wp_test_postmeta'][$first->postId]['_flux_unique_value']);
    }

    public function test_identity_falls_back_to_legacy_unique_field(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'a' => 'X'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
            ],
            'imp-1',
            'post',
            null,
            'a',
        );
        self::assertSame('a=X', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_missing_identity_value_returns_failed(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi'],
            [
                'title_source' => 'name',
                'a'            => 'meta_a',
            ],
            'imp-1',
            'post',
            ['a'],
        );
        self::assertSame('failed', $result->status);
        self::assertSame('identity_unresolved', $result->error);
    }

    public function test_first_call_with_extra_garbage_does_not_explode(): void
    {
        // smoke check: full mapping with all bucket types resolved
        $result = $this->engine->import(
            ['name' => 'Hi', 'code' => 'A1', 'tag' => ['news']],
            [
                'title_source' => 'name',
                'code'         => 'meta_sku',
                'tag'          => 'tax_post_tag',
            ],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('created', $result->status);
    }
}
```

(The first test method is intentionally written as two `import` calls so it doubles as a sanity check — only the second result is asserted; the first call only verifies `import` accepts six positional args without exploding.)

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportEngineTest.php`
Expected: class not found / signature mismatch.

- [ ] **Step 3: Implement `ImportEngine`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ImportEngine
{
    private const RESERVED_KEYS = [
        'post_type', 'unique_fields', 'unique_field',
        'content_template', 'title_source',
        'filters', 'filter_logic',
        'importer_id',
    ];

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly PostDestination $destination,
    ) {
    }

    /**
     * @param array<string, mixed>     $record
     * @param array<string, mixed>     $mapping
     * @param list<string>|null        $uniqueFields
     */
    public function import(
        array $record,
        array $mapping,
        string $importerId,
        string $postType = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null,
    ): ImportResult {
        $title = $this->resolveTitle($record, $mapping);
        if (null === $title) {
            return ImportResult::failed('title_required');
        }

        $content = $this->resolveContent($record, $mapping);

        $buckets = $this->walkRules($record, $mapping);

        $identityFields = $this->resolveIdentityFields($mapping, $uniqueFields, $legacyUniqueField);
        if ([] === $identityFields) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }
        $identity = $this->composeIdentity($identityFields, $buckets['meta']);
        if (null === $identity) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }

        $result = $this->destination->upsert(
            $identity,
            $importerId,
            $title,
            $content,
            $buckets['core'],
            $buckets['meta'],
            $buckets['tax'],
            $postType,
        );

        if ([] === $buckets['warnings']) {
            return $result;
        }
        $merged = array_merge($buckets['warnings'], $result->warnings);
        return new ImportResult($result->status, $result->postId, $result->error, $merged);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveTitle(array $record, array $mapping): ?string
    {
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_title' === $dest) {
                $value = $this->getValue($record, (string) $sourceField);
                return null === $value ? null : (string) $value;
            }
        }
        $titleSource = $mapping['title_source'] ?? null;
        if (is_string($titleSource) && '' !== $titleSource) {
            $value = $this->getValue($record, $titleSource);
            return null === $value ? null : (string) $value;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveContent(array $record, array $mapping): string
    {
        $template = $mapping['content_template'] ?? null;
        if (is_string($template) && '' !== $template) {
            return (string) preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
                function (array $m) use ($record): string {
                    $value = $this->getValue($record, $m[1]);
                    return null === $value ? '' : (string) $value;
                },
                $template
            );
        }
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_content' === $dest) {
                $value = $this->getValue($record, (string) $sourceField);
                return null === $value ? '' : (string) $value;
            }
        }
        return '';
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{core: array<string, mixed>, meta: array<string, mixed>, tax: array<string, list<mixed>>, warnings: list<string>}
     */
    private function walkRules(array $record, array $mapping): array
    {
        $core = [];
        $meta = [];
        $tax = [];
        $warnings = [];

        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            $transformName = is_array($rule) ? (string) ($rule['transform'] ?? '') : '';

            if ('' === $dest || 'post_title' === $dest || 'post_content' === $dest) {
                continue;
            }

            $value = $this->getValue($record, (string) $sourceField);
            if ('' !== $transformName) {
                if (! $this->transforms->has($transformName)) {
                    $warnings[] = 'unknown_transform:' . $transformName;
                } else {
                    $value = $this->transforms->apply($transformName, $value);
                }
            }

            if (str_starts_with($dest, 'post_')) {
                $core[$dest] = $value;
                continue;
            }
            if (str_starts_with($dest, 'meta_')) {
                $meta[substr($dest, 5)] = $value;
                continue;
            }
            if (str_starts_with($dest, 'tax_')) {
                $taxonomy = substr($dest, 4);
                $tax[$taxonomy] = is_array($value) ? array_values($value) : [$value];
                continue;
            }

            $warnings[] = 'unknown_destination:' . $dest;
        }

        return ['core' => $core, 'meta' => $meta, 'tax' => $tax, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed> $mapping
     * @param  list<string>|null    $uniqueFields
     * @return list<string>
     */
    private function resolveIdentityFields(array $mapping, ?array $uniqueFields, ?string $legacyUniqueField): array
    {
        if (is_array($uniqueFields) && [] !== $uniqueFields) {
            return array_values(array_map('strval', $uniqueFields));
        }
        $fromMapping = $mapping['unique_fields'] ?? null;
        if (is_array($fromMapping) && [] !== $fromMapping) {
            return array_values(array_map('strval', $fromMapping));
        }
        $legacy = $legacyUniqueField ?? ($mapping['unique_field'] ?? null);
        return is_string($legacy) && '' !== $legacy ? [$legacy] : [];
    }

    /**
     * @param list<string>           $fields
     * @param array<string, mixed>   $meta
     */
    private function composeIdentity(array $fields, array $meta): ?string
    {
        $parts = [];
        foreach ($fields as $field) {
            $value = $meta[$field] ?? null;
            if (null === $value || '' === $value) {
                return null;
            }
            $parts[] = $field . '=' . (string) $value;
        }
        return implode("\x1f", $parts);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getValue(array $record, string $path): mixed
    {
        if ('' === $path) {
            return null;
        }
        $node = $record;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }
        return $node;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportEngineTest.php`
Expected: `OK (15 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Importer/ImportEngine.php tests/Unit/Importer/ImportEngineTest.php
git commit -m "feat(slice-d): add ImportEngine record orchestrator"
```

---

## Task 9: ReconciliationService + ReconciliationResult — TDD

**Files:**
- Create: `src/Importer/ReconciliationResult.php`
- Create: `src/Importer/ReconciliationService.php`
- Create: `tests/Unit/Importer/ReconciliationServiceTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\PostDestination;
use FluxImporter\Importer\ReconciliationService;
use PHPUnit\Framework\TestCase;

final class ReconciliationServiceTest extends TestCase
{
    private ReconciliationService $service;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_update_override'] = null;
        $this->service = new ReconciliationService();
    }

    private function seedPost(int $id, string $importerId, string $compositeIdentity, string $status = 'publish'): void
    {
        $GLOBALS['wp_test_posts'][$id] = ['ID' => $id, 'post_status' => $status, 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][$id][PostDestination::META_IMPORTER_ID] = $importerId;
        $GLOBALS['wp_test_postmeta'][$id][PostDestination::META_UNIQUE_VALUE] = $compositeIdentity;
        $GLOBALS['wp_test_post_id_seq'] = max($GLOBALS['wp_test_post_id_seq'], $id);
    }

    public function test_flags_post_as_removed_when_missing_from_current_set(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $this->seedPost(2, 'imp-1', 'sku=A2');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(1, $result->removed);
        self::assertSame(0, $result->restored);
        self::assertSame('removed', $GLOBALS['wp_test_posts'][2]['post_status']);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_restores_post_when_returning_to_current_set(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1', 'removed');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame(1, $result->restored);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_does_not_touch_unchanged_posts(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame(0, $result->restored);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_ignores_posts_belonging_to_other_importers(): void
    {
        $this->seedPost(1, 'imp-other', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_current_set_is_returned_for_caller(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1'], ['sku' => 'A2']],
            ['sku'],
            'post',
        );
        self::assertContains('sku=A1', $result->currentSet);
        self::assertContains('sku=A2', $result->currentSet);
    }

    public function test_idempotent_on_second_run(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $this->seedPost(2, 'imp-1', 'sku=A2');
        $first = $this->service->reconcile('imp-1', [['sku' => 'A1']], ['sku'], 'post');
        $second = $this->service->reconcile('imp-1', [['sku' => 'A1']], ['sku'], 'post');
        self::assertSame(1, $first->removed);
        self::assertSame(0, $second->removed);
    }

    public function test_composite_identity_supports_multiple_unique_fields(): void
    {
        $this->seedPost(1, 'imp-1', 'a=X' . "\x1f" . 'b=Y');
        $result = $this->service->reconcile(
            'imp-1',
            [['a' => 'X', 'b' => 'Y']],
            ['a', 'b'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertContains('a=X' . "\x1f" . 'b=Y', $result->currentSet);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/ReconciliationServiceTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ReconciliationResult`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ReconciliationResult
{
    /**
     * @param list<string> $currentSet
     */
    public function __construct(
        public readonly int $removed,
        public readonly int $restored,
        public readonly array $currentSet,
    ) {
    }
}
```

- [ ] **Step 4: Implement `ReconciliationService`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use WP_Query;

final class ReconciliationService
{
    /**
     * @param  list<array<string, mixed>> $records
     * @param  list<string>               $uniqueFields
     */
    public function reconcile(
        string $importerId,
        array $records,
        array $uniqueFields,
        string $postType,
    ): ReconciliationResult {
        $currentSet = $this->buildCurrentSet($records, $uniqueFields);
        $previousSet = $this->loadPreviousSet($importerId, $postType);

        $removed = 0;
        $restored = 0;
        foreach ($previousSet as $postId => $entry) {
            $identity = $entry['identity'];
            $status = $entry['status'];
            if (! in_array($identity, $currentSet, true)) {
                if ('removed' !== $status) {
                    wp_update_post(['ID' => $postId, 'post_status' => 'removed'], false);
                    $removed++;
                }
                continue;
            }
            if ('removed' === $status) {
                wp_update_post(['ID' => $postId, 'post_status' => 'publish'], false);
                $restored++;
            }
        }

        return new ReconciliationResult($removed, $restored, $currentSet);
    }

    /**
     * @param  list<array<string, mixed>> $records
     * @param  list<string>               $uniqueFields
     * @return list<string>
     */
    private function buildCurrentSet(array $records, array $uniqueFields): array
    {
        $out = [];
        foreach ($records as $record) {
            $parts = [];
            foreach ($uniqueFields as $field) {
                if (! is_array($record) || ! array_key_exists($field, $record)) {
                    $parts = [];
                    break;
                }
                $value = $record[$field];
                if (null === $value || '' === $value) {
                    $parts = [];
                    break;
                }
                $parts[] = $field . '=' . (string) $value;
            }
            if ([] === $parts) {
                continue;
            }
            $out[] = implode("\x1f", $parts);
        }
        return $out;
    }

    /**
     * @return array<int, array{identity: string, status: string}>
     */
    private function loadPreviousSet(string $importerId, string $postType): array
    {
        $query = new WP_Query([
            'post_type'      => $postType,
            'post_status'    => ['compare' => 'NOT IN', 'value' => ['trash', 'auto-draft']],
            'posts_per_page' => -1,
            'meta_query'     => [
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
            ],
        ]);
        $out = [];
        foreach ($query->posts as $postId) {
            $identity = (string) get_post_meta((int) $postId, PostDestination::META_UNIQUE_VALUE, true);
            if ('' === $identity) {
                continue;
            }
            $status = (string) ($GLOBALS['wp_test_posts'][$postId]['post_status'] ?? 'publish');
            $out[(int) $postId] = ['identity' => $identity, 'status' => $status];
        }
        return $out;
    }
}
```

> **Note for production:** the `$status` lookup uses the test global directly. In production the status comes from `get_post_status((int) $postId)`; the test stub for `get_post_status` mirrors `wp_test_posts`. Replace the global access with `get_post_status` once the stub is in place — see Step 5 below.

- [ ] **Step 5: Add `get_post_status` stub and switch the implementation to use it**

Append to `tests/wp-functions.php`:

```php
if (! function_exists('get_post_status')) {
    function get_post_status(int $postId): string|false
    {
        return $GLOBALS['wp_test_posts'][$postId]['post_status'] ?? false;
    }
}
```

Then in `ReconciliationService::loadPreviousSet`, replace the `$status = (string) ($GLOBALS['wp_test_posts']...)` line with:

```php
            $statusRaw = get_post_status((int) $postId);
            $status = false === $statusRaw ? '' : (string) $statusRaw;
```

- [ ] **Step 6: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/ReconciliationServiceTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 7: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 8: Commit**

```bash
git add src/Importer/ReconciliationResult.php src/Importer/ReconciliationService.php tests/Unit/Importer/ReconciliationServiceTest.php tests/wp-functions.php
git commit -m "feat(slice-d): add ReconciliationService for removed/restored diff"
```

---

## Task 10: LogRepository extension — mergeStats / updateCursor / findActiveByImporter — TDD

**Files:**
- Modify: `src/Storage/Repositories/LogRepository.php`
- Create: `tests/Unit/Storage/Repositories/LogRepositoryCursorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use wpdb;

final class LogRepositoryCursorTest extends TestCase
{
    private LogRepository $repo;
    private wpdb $wpdb;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->repo = new LogRepository($this->wpdb);
    }

    public function test_merge_stats_recursively_merges_into_existing_blob(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'imp-1',
            'stats'       => ['processed' => 5, 'errors' => ['e1']],
        ]);
        self::assertTrue($this->repo->mergeStats($id, ['processed' => 8, 'errors' => ['e1', 'e2']]));
        $row = $this->repo->find($id);
        self::assertSame(8, $row['stats']['processed']);
        self::assertSame(['e1', 'e2'], $row['stats']['errors']);
    }

    public function test_merge_stats_returns_false_for_unknown_id(): void
    {
        self::assertFalse($this->repo->mergeStats(999, ['processed' => 1]));
    }

    public function test_update_cursor_writes_chunk_index_and_offset_into_stats(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'imp-1',
            'stats'       => ['processed' => 0],
        ]);
        self::assertTrue($this->repo->updateCursor($id, 3, 17));
        $row = $this->repo->find($id);
        self::assertSame(3, $row['stats']['cursor']['chunk_index']);
        self::assertSame(17, $row['stats']['cursor']['resume_offset']);
        self::assertSame(0, $row['stats']['processed']);
    }

    public function test_find_active_by_importer_returns_first_active_log(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $running = $this->repo->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $row = $this->repo->findActiveByImporter('imp-1');
        self::assertNotNull($row);
        self::assertSame($running, (int) $row['id']);
    }

    public function test_find_active_by_importer_returns_null_when_no_active_log(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'cancelled']);
        self::assertNull($this->repo->findActiveByImporter('imp-1'));
    }

    public function test_find_active_by_importer_recognises_pending_running_paused(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $row = $this->repo->findActiveByImporter('imp-1');
        self::assertNotNull($row);
        self::assertSame('paused', $row['status']);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/LogRepositoryCursorTest.php`
Expected: method `mergeStats` not found.

- [ ] **Step 3: Extend `LogRepository`**

Add three methods to `src/Storage/Repositories/LogRepository.php` after the existing `delete` method (and before the `private function encodeStats` block):

```php
    /**
     * Merge a partial stats patch into the existing JSON blob.
     *
     * @param array<string, mixed> $patch
     */
    public function mergeStats(int $id, array $patch): bool
    {
        $row = $this->find($id);
        if (null === $row) {
            return false;
        }
        $current = is_array($row['stats'] ?? null) ? $row['stats'] : [];
        $merged = $this->deepMerge($current, $patch);
        $this->wpdb->update(
            $this->table(),
            $this->encodeStats(['stats' => $merged]),
            ['id' => $id]
        );
        return true;
    }

    public function updateCursor(int $id, int $chunkIndex, int $resumeOffset): bool
    {
        return $this->mergeStats($id, [
            'cursor' => [
                'chunk_index'   => $chunkIndex,
                'resume_offset' => $resumeOffset,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveByImporter(string $importerId): ?array
    {
        foreach ($this->findByImporter($importerId) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (in_array($status, ['pending', 'running', 'paused'], true)) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param  array<string, mixed> $base
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function deepMerge(array $base, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = $this->deepMerge($base[$key], $value);
                continue;
            }
            $base[$key] = $value;
        }
        return $base;
    }
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/LogRepositoryCursorTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Storage/Repositories/LogRepository.php tests/Unit/Storage/Repositories/LogRepositoryCursorTest.php
git commit -m "feat(slice-d): extend LogRepository with mergeStats/updateCursor/findActiveByImporter"
```

---

## Task 11: ChunkedProcessor + ChunkResult DTO — TDD

**Files:**
- Create: `src/Importer/ChunkResult.php`
- Create: `src/Importer/ChunkedProcessor.php`
- Create: `tests/Unit/Importer/ChunkedProcessorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\PostDestination;
use FluxImporter\Queue\TransientChunkQueue;
use PHPUnit\Framework\TestCase;

final class ChunkedProcessorTest extends TestCase
{
    private TransientChunkQueue $queue;
    private ChunkedProcessor $processor;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_cache_flushes'] = 0;

        $this->queue = new TransientChunkQueue();
        $this->processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new PostDestination()),
            $this->budget(),
        );
    }

    private function budget(bool $exhausted = false): ImportBudget
    {
        $now = 1000.0;
        return new ImportBudget(
            now: static function () use (&$now, $exhausted): float {
                $now += $exhausted ? 100.0 : 0.001;
                return $now;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
    }

    public function test_processes_full_chunk_in_one_call(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1', 0, 0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );

        self::assertSame('completed', $result->status);
        self::assertSame(1, $result->nextChunkIndex);
        self::assertSame(0, $result->resumeOffset);
        self::assertSame(3, $result->stats['processed']);
        self::assertSame(3, $result->stats['created']);
    }

    public function test_returns_chunk_not_found_for_missing_index(): void
    {
        $result = $this->processor->processChunk(
            'imp-1', 0, 0, ['title_source' => 'name', 'sku' => 'meta_sku'], 'imp-1', 'post', ['sku'],
        );
        self::assertSame('chunk_not_found', $result->status);
    }

    public function test_pauses_mid_chunk_when_budget_exhausted(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new PostDestination()),
            $this->budget(exhausted: true),
        );
        $result = $processor->processChunk(
            'imp-1', 0, 0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );

        self::assertSame('paused', $result->status);
        self::assertSame(0, $result->nextChunkIndex);
        self::assertSame(1, $result->resumeOffset, 'first record processed before pause');
        self::assertSame('time', $result->reason);
        self::assertSame(1, $result->stats['processed']);
    }

    public function test_resume_from_offset_skips_processed_records(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1', 0, 2,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('completed', $result->status);
        self::assertSame(1, $result->stats['processed']);
        self::assertSame(1, $result->stats['created']);
    }

    public function test_failed_records_dont_break_chunk_completion(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'no-sku'], // identity_unresolved
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1', 0, 0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame('completed', $result->status);
        self::assertSame(3, $result->stats['processed']);
        self::assertSame(2, $result->stats['created']);
        self::assertSame(1, $result->stats['failed']);
    }

    public function test_cache_flush_runtime_called_every_ten_records(): void
    {
        $records = [];
        for ($i = 1; $i <= 25; $i++) {
            $records[] = ['name' => "R{$i}", 'sku' => "s{$i}"];
        }
        $this->queue->enqueue('imp-1', 0, $records);
        $this->processor->processChunk(
            'imp-1', 0, 0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            ['sku'],
        );
        self::assertSame(2, $GLOBALS['wp_test_cache_flushes']);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/ChunkedProcessorTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ChunkResult`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ChunkResult
{
    /**
     * @param 'completed'|'paused'|'chunk_not_found' $status
     * @param array<string, mixed>                    $stats
     */
    public function __construct(
        public readonly string $status,
        public readonly int $nextChunkIndex,
        public readonly int $resumeOffset,
        public readonly array $stats,
        public readonly ?string $reason = null,
    ) {
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function completed(int $nextChunkIndex, array $stats): self
    {
        return new self('completed', $nextChunkIndex, 0, $stats);
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function paused(int $chunkIndex, int $resumeOffset, string $reason, array $stats): self
    {
        return new self('paused', $chunkIndex, $resumeOffset, $stats, $reason);
    }

    public static function chunkNotFound(int $chunkIndex): self
    {
        return new self('chunk_not_found', $chunkIndex, 0, []);
    }
}
```

- [ ] **Step 4: Implement `ChunkedProcessor`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Queue\ChunkQueueInterface;

final class ChunkedProcessor
{
    public const DEFAULT_CHUNK_SIZE   = 50;
    public const CACHE_CLEAR_INTERVAL = 10;

    public function __construct(
        private readonly ChunkQueueInterface $queue,
        private readonly ImportEngine $engine,
        private readonly ImportBudget $budget,
    ) {
    }

    /**
     * @param  array<string, mixed> $mapping
     * @param  list<string>|null    $uniqueFields
     */
    public function processChunk(
        string $importerId,
        int $chunkIndex,
        int $resumeOffset,
        array $mapping,
        string $importerIdentifier,
        string $postType = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null,
    ): ChunkResult {
        $records = $this->queue->dequeue($importerId, $chunkIndex);
        if (null === $records) {
            return ChunkResult::chunkNotFound($chunkIndex);
        }

        $this->budget->start();
        $stats = $this->emptyStats();

        $total = count($records);
        for ($i = $resumeOffset; $i < $total; $i++) {
            $result = $this->engine->import(
                $records[$i],
                $mapping,
                $importerIdentifier,
                $postType,
                $uniqueFields,
                $legacyUniqueField,
            );
            $this->recordResult($stats, $result);

            $nextOffset = $i + 1;
            if (0 === ($nextOffset - $resumeOffset) % self::CACHE_CLEAR_INTERVAL) {
                if (function_exists('wp_cache_flush_runtime')) {
                    wp_cache_flush_runtime();
                }
            }

            if ($nextOffset >= $total) {
                break;
            }
            if ($this->budget->exhausted()) {
                return ChunkResult::paused($chunkIndex, $nextOffset, $this->budget->reason(), $stats);
            }
        }

        return ChunkResult::completed($chunkIndex + 1, $stats);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyStats(): array
    {
        return [
            'processed' => 0,
            'created'   => 0,
            'updated'   => 0,
            'skipped'   => 0,
            'failed'    => 0,
            'errors'    => [],
            'warnings'  => [],
        ];
    }

    /**
     * @param array<string, mixed> $stats
     */
    private function recordResult(array &$stats, ImportResult $result): void
    {
        $stats['processed']++;
        $statusKey = match ($result->status) {
            'created' => 'created',
            'updated' => 'updated',
            'skipped' => 'skipped',
            'failed'  => 'failed',
            default   => 'processed',
        };
        $stats[$statusKey]++;

        if ('failed' === $result->status && null !== $result->error) {
            /** @var list<string> $errors */
            $errors = $stats['errors'];
            if (count($errors) < 100) {
                $errors[] = $result->error;
                $stats['errors'] = $errors;
            }
        }
        if ([] !== $result->warnings) {
            /** @var list<string> $warnings */
            $warnings = $stats['warnings'];
            foreach ($result->warnings as $warning) {
                if (count($warnings) < 100) {
                    $warnings[] = $warning;
                }
            }
            $stats['warnings'] = $warnings;
        }
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Importer/ChunkedProcessorTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 6: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 7: Commit**

```bash
git add src/Importer/ChunkResult.php src/Importer/ChunkedProcessor.php tests/Unit/Importer/ChunkedProcessorTest.php
git commit -m "feat(slice-d): add ChunkedProcessor with budget-driven pause loop"
```

---

## Task 12: PrepareImportEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/PrepareImportEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PrepareImportEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class PrepareImportEndpointTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private FileRepository $files;
    private TransientChunkQueue $queue;
    private PrepareImportEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $this->files = new FileRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $this->endpoint = new PrepareImportEndpoint(
            $this->importers,
            $this->logs,
            new SourceFactory(),
            new FileResolver($this->files),
            new ImporterValidator(new SourceFactory(), new FileResolver($this->files)),
            new RecordFilter(),
            new ReconciliationService(),
            $this->queue,
        );
    }

    private function publishedApiImporter(string $url, string $unique = 'sku'): string
    {
        return $this->importers->create([
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => $url],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => $unique,
            'status'        => 'published',
        ]);
    }

    public function test_register_registers_prepare_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/prepare/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_happy_path_returns_log_id_and_chunks(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $id = $this->publishedApiImporter('https://api.example/data');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertArrayHasKey('log_id', $data);
        self::assertSame(2, $data['total_records']);
        self::assertSame(1, $data['total_chunks']);
        self::assertArrayHasKey('reconciliation', $data);
    }

    public function test_purges_queue_before_enqueue(): void
    {
        $this->queue->enqueue('stale', 0, [['x' => 1]]);
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $this->queue->enqueue($id, 99, [['stale' => true]]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $this->endpoint->handle($req);

        self::assertNull($this->queue->dequeue($id, 99));
    }

    public function test_rejects_when_active_log_exists(): void
    {
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $this->logs->create(['importer_id' => $id, 'status' => 'running']);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('run_in_progress', $resp->get_error_code());
    }

    public function test_rejects_when_importer_not_published(): void
    {
        $id = $this->importers->create([
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'draft',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_publishable', $resp->get_error_code());
    }

    public function test_rejects_unknown_importer_with_404(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'does-not-exist');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('importer_not_found', $resp->get_error_code());
    }

    public function test_records_reconciliation_summary_in_response(): void
    {
        // Seed an existing post for the importer that will not appear in the new fetch.
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');

        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_posts'][1] = ['ID' => 1, 'post_status' => 'publish', 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][1] = [
            '_flux_importer_id'  => $id,
            '_flux_unique_value' => 'sku=stale',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 1;

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertSame(1, $data['reconciliation']['removed']);
        self::assertSame(0, $data['reconciliation']['restored']);
    }

    public function test_filters_apply_before_chunking(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1', 'status' => 'pub'],
            ['name' => 'B', 'sku' => 'b1', 'status' => 'draft'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->importers->create([
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => [
                'title_source' => 'name',
                'sku'          => 'meta_sku',
                'filters'      => [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type'    => 'post',
            'unique_field' => 'sku',
            'status'       => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame(1, $data['total_records']);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `PrepareImportEndpoint`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PrepareImportEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs,
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly ImporterValidator $validator,
        private readonly RecordFilter $filter,
        private readonly ReconciliationService $reconciliation,
        private readonly ChunkQueueInterface $queue,
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/prepare/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handle']]
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        $importer = $this->importers->find($importerId);
        if (null === $importer) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        if ('published' !== ($importer['status'] ?? '')) {
            return $this->error('not_publishable', 'Importer must be published before running', 400);
        }

        if (null !== $this->logs->findActiveByImporter($importerId)) {
            return $this->error('run_in_progress', 'A run is already pending, running, or paused', 409);
        }

        try {
            $resolvedConfig = $this->resolver->resolve(is_array($importer['source_config'] ?? null) ? $importer['source_config'] : []);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        $resolvedImporter = $importer;
        $resolvedImporter['source_config'] = $resolvedConfig;
        $errors = $this->validator->validateForPublish($resolvedImporter);
        if ([] !== $errors) {
            return $this->error('invalid_importer', 'Importer failed validation', 422, ['errors' => $errors]);
        }

        try {
            $source = $this->factory->create((string) $importer['source_type'], $resolvedConfig);
        } catch (SourceFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        try {
            $records = $source->fetch();
        } catch (\Throwable $e) {
            return $this->error('source_fetch_failed', $e->getMessage(), 502);
        }

        $mapping = is_array($importer['field_mapping'] ?? null) ? $importer['field_mapping'] : [];
        if (isset($mapping['filters']) && is_array($mapping['filters']) && array_is_list($mapping['filters'])) {
            $logic = (string) ($mapping['filter_logic'] ?? 'AND');
            /** @var list<array<string, mixed>> $filters */
            $filters = $mapping['filters'];
            /** @var list<array<string, mixed>> $records */
            $records = $this->filter->apply($records, $filters, $logic);
        }

        $uniqueFields = $this->resolveUniqueFields($importer, $mapping);
        $reconciliation = $this->reconciliation->reconcile(
            $importerId,
            $records,
            $uniqueFields,
            (string) ($importer['post_type'] ?? 'post'),
        );

        $this->queue->purge($importerId);
        $chunks = array_chunk($records, ChunkedProcessor::DEFAULT_CHUNK_SIZE);
        foreach ($chunks as $i => $chunk) {
            /** @var list<array<string, mixed>> $chunk */
            $this->queue->enqueue($importerId, $i, $chunk);
        }

        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => count($records),
            'total_chunks'  => count($chunks),
            'stats'         => [
                'cursor'         => ['chunk_index' => 0, 'resume_offset' => 0],
                'reconciliation' => [
                    'removed'  => $reconciliation->removed,
                    'restored' => $reconciliation->restored,
                ],
                'processed' => 0,
                'created'   => 0,
                'updated'   => 0,
                'skipped'   => 0,
                'failed'    => 0,
                'errors'    => [],
                'warnings'  => [],
            ],
        ]);

        return $this->success([
            'log_id'         => $logId,
            'total_records'  => count($records),
            'total_chunks'   => count($chunks),
            'reconciliation' => [
                'removed'  => $reconciliation->removed,
                'restored' => $reconciliation->restored,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed> $importer
     * @param  array<string, mixed> $mapping
     * @return list<string>
     */
    private function resolveUniqueFields(array $importer, array $mapping): array
    {
        if (isset($mapping['unique_fields']) && is_array($mapping['unique_fields']) && [] !== $mapping['unique_fields']) {
            return array_values(array_map('strval', $mapping['unique_fields']));
        }
        $legacy = (string) ($importer['unique_field'] ?? '');
        return '' === $legacy ? [] : [$legacy];
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`
Expected: `OK (8 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/PrepareImportEndpoint.php tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php
git commit -m "feat(slice-d): add PrepareImportEndpoint (POST import/prepare/{id})"
```

---

## Task 13: ProcessImportEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/ProcessImportEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ProcessImportEndpoint;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\PostDestination;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ProcessImportEndpointTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private TransientChunkQueue $queue;
    private ProcessImportEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new PostDestination()),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );
        $this->endpoint = new ProcessImportEndpoint(
            $this->importers,
            $this->logs,
            $processor,
        );
    }

    private function setupRun(int $totalChunks = 1, int $totalRecords = 2): array
    {
        $importerId = $this->importers->create([
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        for ($i = 0; $i < $totalChunks; $i++) {
            $this->queue->enqueue(
                $importerId,
                $i,
                [
                    ['name' => "A{$i}", 'sku' => "a{$i}"],
                    ['name' => "B{$i}", 'sku' => "b{$i}"],
                ],
            );
        }
        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => $totalRecords,
            'total_chunks'  => $totalChunks,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);
        return [$importerId, $logId];
    }

    public function test_register_registers_process_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/process', $routes);
    }

    public function test_first_call_advances_state_to_running(): void
    {
        [$importerId, $logId] = $this->setupRun();
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertSame('completed', $data['status']);
        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status']);
        self::assertNotNull($row['started_at']);
        self::assertNotNull($row['completed_at']);
    }

    public function test_missing_offset_returns_400(): void
    {
        [$importerId, ] = $this->setupRun();
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('missing_offset', $resp->get_error_code());
    }

    public function test_missing_importer_id_returns_400(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('missing_importer_id', $resp->get_error_code());
    }

    public function test_no_active_log_returns_409(): void
    {
        $importerId = $this->importers->create([
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_runnable', $resp->get_error_code());
    }

    public function test_advances_to_next_chunk_when_more_chunks_remain(): void
    {
        [$importerId, $logId] = $this->setupRun(totalChunks: 3, totalRecords: 6);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame('running', $data['status']);
        self::assertSame(1, $data['next_chunk_index']);
        self::assertSame(0, $data['resume_offset']);
        $row = $this->logs->find($logId);
        self::assertSame('running', $row['status']);
        self::assertSame(1, $row['stats']['cursor']['chunk_index']);
    }

    public function test_returns_pause_response_when_processor_pauses(): void
    {
        [$importerId, $logId] = $this->setupRun();
        // Force budget exhaustion via wired-up endpoint
        $exhausted = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new PostDestination()),
            new ImportBudget(
                now: static function (): float { static $t = 1000.0; $t += 100; return $t; },
                mem: static fn (): int => 1024,
                memoryLimitBytes: 1024 * 1024,
            ),
        );
        $endpoint = new ProcessImportEndpoint($this->importers, $this->logs, $exhausted);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $data = $endpoint->handle($req)->get_data()['data'];
        self::assertSame('paused', $data['status']);
        self::assertSame(0, $data['chunk_index']);
        self::assertSame(1, $data['resume_offset']);
        $row = $this->logs->find($logId);
        self::assertSame('paused', $row['status']);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ProcessImportEndpoint`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ProcessImportEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs,
        private readonly ChunkedProcessor $processor,
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/process',
            ['methods' => 'POST', 'callback' => [$this, 'handle']]
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) ($request->get_param('importer_id') ?? '');
        if ('' === $importerId) {
            return $this->error('missing_importer_id', 'importer_id is required', 400);
        }

        $offsetRaw = $request->get_param('resume_offset');
        if (null === $offsetRaw) {
            return $this->error('missing_offset', 'resume_offset is required', 400);
        }
        $resumeOffset = (int) $offsetRaw;
        $chunkIndex = (int) ($request->get_param('chunk_index') ?? 0);

        $importer = $this->importers->find($importerId);
        if (null === $importer) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            return $this->error('not_runnable', 'No active run for this importer', 409);
        }
        $logId = (int) $log['id'];

        $update = ['status' => 'running'];
        if ('pending' === $log['status']) {
            $update['started_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->logs->update($logId, $update);

        $mapping = is_array($importer['field_mapping'] ?? null) ? $importer['field_mapping'] : [];
        $uniqueFields = isset($mapping['unique_fields']) && is_array($mapping['unique_fields'])
            ? array_values(array_map('strval', $mapping['unique_fields']))
            : null;
        $legacy = (string) ($importer['unique_field'] ?? '');

        $result = $this->processor->processChunk(
            $importerId,
            $chunkIndex,
            $resumeOffset,
            $mapping,
            $importerId,
            (string) ($importer['post_type'] ?? 'post'),
            $uniqueFields,
            '' === $legacy ? null : $legacy,
        );

        $this->logs->mergeStats($logId, $result->stats);
        $this->logs->updateCursor($logId, $result->nextChunkIndex, $result->resumeOffset);

        $totalChunks = (int) ($log['total_chunks'] ?? 0);

        if ('chunk_not_found' === $result->status) {
            $this->logs->update($logId, [
                'status'       => 'completed',
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            return $this->success([
                'status' => 'completed',
                'stats'  => $this->logs->find($logId)['stats'] ?? [],
            ]);
        }

        if ('paused' === $result->status) {
            $this->logs->update($logId, ['status' => 'paused']);
            return $this->success([
                'status'        => 'paused',
                'reason'        => $result->reason,
                'chunk_index'   => $result->nextChunkIndex,
                'resume_offset' => $result->resumeOffset,
                'stats'         => $this->logs->find($logId)['stats'] ?? [],
            ]);
        }

        if ($result->nextChunkIndex >= $totalChunks) {
            $this->logs->update($logId, [
                'status'       => 'completed',
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            return $this->success([
                'status' => 'completed',
                'stats'  => $this->logs->find($logId)['stats'] ?? [],
            ]);
        }

        return $this->success([
            'status'           => 'running',
            'next_chunk_index' => $result->nextChunkIndex,
            'resume_offset'    => 0,
            'stats'            => $this->logs->find($logId)['stats'] ?? [],
        ]);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/ProcessImportEndpoint.php tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php
git commit -m "feat(slice-d): add ProcessImportEndpoint (POST import/process)"
```

---

## Task 14: ImportControlEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/ImportControlEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/ImportControlEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportControlEndpoint;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImportControlEndpointTest extends TestCase
{
    private wpdb $wpdb;
    private LogRepository $logs;
    private TransientChunkQueue $queue;
    private ImportControlEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $this->wpdb = new wpdb();
        $this->logs = new LogRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();
        $this->endpoint = new ImportControlEndpoint($this->logs, $this->queue);
    }

    private function makeRequest(string $action, string $importerId): WP_REST_Request
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $req->set_param('action', $action);
        return $req;
    }

    public function test_register_registers_three_control_routes(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/pause/(?P<id>[a-z0-9-]+)', $routes);
        self::assertContains('/import/resume/(?P<id>[a-z0-9-]+)', $routes);
        self::assertContains('/import/cancel/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_pause_transitions_running_to_paused(): void
    {
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertSame('paused', $resp->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('paused', $row['status']);
    }

    public function test_pause_rejects_when_not_running(): void
    {
        $this->logs->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_state', $resp->get_error_code());
    }

    public function test_resume_transitions_paused_to_running(): void
    {
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $resp = $this->endpoint->handleResume($this->makeRequest('resume', 'imp-1'));
        self::assertSame('running', $resp->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('running', $row['status']);
    }

    public function test_cancel_transitions_any_active_state_and_purges_queue(): void
    {
        $this->queue->enqueue('imp-1', 0, [['x' => 1]]);
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $resp = $this->endpoint->handleCancel($this->makeRequest('cancel', 'imp-1'));
        self::assertSame('cancelled', $resp->get_data()['data']['status']);
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_no_active_log_returns_409(): void
    {
        $this->logs->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_runnable', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportControlEndpointTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ImportControlEndpoint`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportControlEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly LogRepository $logs,
        private readonly ChunkQueueInterface $queue,
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/pause/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handlePause']]
        );
        $this->registerRoute(
            'import/resume/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handleResume']]
        );
        $this->registerRoute(
            'import/cancel/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handleCancel']]
        );
    }

    public function handlePause(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->transition($request, fromStates: ['running'], to: 'paused');
    }

    public function handleResume(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->transition($request, fromStates: ['paused'], to: 'running');
    }

    public function handleCancel(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $result = $this->transition(
            $request,
            fromStates: ['pending', 'running', 'paused'],
            to: 'cancelled',
        );
        if (! ($result instanceof WP_Error)) {
            $this->queue->purge((string) $request->get_param('id'));
        }
        return $result;
    }

    /**
     * @param list<string> $fromStates
     */
    private function transition(WP_REST_Request $request, array $fromStates, string $to): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            return $this->error('not_runnable', 'No active run for this importer', 409);
        }
        $current = (string) ($log['status'] ?? '');
        if (! in_array($current, $fromStates, true)) {
            return $this->error('invalid_state', "Cannot transition from {$current} to {$to}", 409);
        }
        $this->logs->update((int) $log['id'], ['status' => $to]);
        return $this->success([
            'status' => $to,
            'log_id' => (int) $log['id'],
        ]);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportControlEndpointTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/ImportControlEndpoint.php tests/Unit/Api/Endpoints/ImportControlEndpointTest.php
git commit -m "feat(slice-d): add ImportControlEndpoint (pause/resume/cancel)"
```

---

## Task 15: ImportStatusEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/ImportStatusEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/ImportStatusEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportStatusEndpoint;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImportStatusEndpointTest extends TestCase
{
    private LogRepository $logs;
    private ImportStatusEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->logs = new LogRepository(new wpdb());
        $this->endpoint = new ImportStatusEndpoint($this->logs);
    }

    public function test_register_registers_status_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/status/(?P<id>\d+)', $routes);
    }

    public function test_returns_decoded_log_row(): void
    {
        $logId = $this->logs->create([
            'importer_id'   => 'imp-1',
            'status'        => 'running',
            'total_records' => 50,
            'total_chunks'  => 1,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 12]],
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $logId);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame('running', $data['status']);
        self::assertSame(50, (int) $data['total_records']);
        self::assertSame(12, $data['stats']['cursor']['resume_offset']);
    }

    public function test_returns_404_when_log_missing(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 9999);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('log_not_found', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportStatusEndpointTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `ImportStatusEndpoint`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportStatusEndpoint extends BaseEndpoint
{
    public function __construct(private readonly LogRepository $logs)
    {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/status/(?P<id>\d+)',
            ['methods' => 'GET', 'callback' => [$this, 'handle']]
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $logId = (int) $request->get_param('id');
        $row = $this->logs->find($logId);
        if (null === $row) {
            return $this->error('log_not_found', 'Log not found', 404);
        }
        return $this->success($row);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportStatusEndpointTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/ImportStatusEndpoint.php tests/Unit/Api/Endpoints/ImportStatusEndpointTest.php
git commit -m "feat(slice-d): add ImportStatusEndpoint (GET import/status/{id})"
```

---

## Task 16: Plugin wiring — bind queue, services, endpoints

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Add failing container assertions**

Append to `tests/Unit/PluginTest.php` inside an existing container test (or add a dedicated `test_container_resolves_slice_d_services` method):

```php
    public function test_container_resolves_slice_d_services(): void
    {
        $plugin = new \FluxImporter\Plugin(__DIR__ . '/../fixtures/plugin.php');
        $plugin->boot();
        $c = $plugin->container();

        self::assertInstanceOf(\FluxImporter\Queue\ChunkQueueFactory::class, $c->get(\FluxImporter\Queue\ChunkQueueFactory::class));
        self::assertInstanceOf(\FluxImporter\Queue\ChunkQueueInterface::class, $c->get(\FluxImporter\Queue\ChunkQueueInterface::class));
        self::assertInstanceOf(\FluxImporter\Importer\ImportBudget::class, $c->get(\FluxImporter\Importer\ImportBudget::class));
        self::assertInstanceOf(\FluxImporter\Importer\MappingTransforms::class, $c->get(\FluxImporter\Importer\MappingTransforms::class));
        self::assertInstanceOf(\FluxImporter\Importer\PostDestination::class, $c->get(\FluxImporter\Importer\PostDestination::class));
        self::assertInstanceOf(\FluxImporter\Importer\ImportEngine::class, $c->get(\FluxImporter\Importer\ImportEngine::class));
        self::assertInstanceOf(\FluxImporter\Importer\ReconciliationService::class, $c->get(\FluxImporter\Importer\ReconciliationService::class));
        self::assertInstanceOf(\FluxImporter\Importer\ChunkedProcessor::class, $c->get(\FluxImporter\Importer\ChunkedProcessor::class));
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\PrepareImportEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\PrepareImportEndpoint::class));
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\ProcessImportEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\ProcessImportEndpoint::class));
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\ImportControlEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\ImportControlEndpoint::class));
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\ImportStatusEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\ImportStatusEndpoint::class));
    }
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: container exception — bindings missing.

- [ ] **Step 3: Add bindings to `Plugin::registerCoreServices`**

In `src/Plugin.php::registerCoreServices`, after the existing Slice C bindings, add:

```php
        $this->container->set(
            \FluxImporter\Queue\ChunkQueueFactory::class,
            static fn (): \FluxImporter\Queue\ChunkQueueFactory =>
                new \FluxImporter\Queue\ChunkQueueFactory(),
        );
        $this->container->set(
            \FluxImporter\Queue\ChunkQueueInterface::class,
            static fn (Container $c): \FluxImporter\Queue\ChunkQueueInterface =>
                $c->get(\FluxImporter\Queue\ChunkQueueFactory::class)->create(),
        );
        $this->container->set(
            \FluxImporter\Importer\ImportBudget::class,
            static fn (): \FluxImporter\Importer\ImportBudget =>
                new \FluxImporter\Importer\ImportBudget(),
        );
        $this->container->set(
            \FluxImporter\Importer\MappingTransforms::class,
            static fn (): \FluxImporter\Importer\MappingTransforms =>
                new \FluxImporter\Importer\MappingTransforms(),
        );
        $this->container->set(
            \FluxImporter\Importer\PostDestination::class,
            static fn (): \FluxImporter\Importer\PostDestination =>
                new \FluxImporter\Importer\PostDestination(),
        );
        $this->container->set(
            \FluxImporter\Importer\ImportEngine::class,
            static fn (Container $c): \FluxImporter\Importer\ImportEngine =>
                new \FluxImporter\Importer\ImportEngine(
                    $c->get(\FluxImporter\Importer\MappingTransforms::class),
                    $c->get(\FluxImporter\Importer\PostDestination::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Importer\ReconciliationService::class,
            static fn (): \FluxImporter\Importer\ReconciliationService =>
                new \FluxImporter\Importer\ReconciliationService(),
        );
        $this->container->set(
            \FluxImporter\Importer\ChunkedProcessor::class,
            static fn (Container $c): \FluxImporter\Importer\ChunkedProcessor =>
                new \FluxImporter\Importer\ChunkedProcessor(
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                    $c->get(\FluxImporter\Importer\ImportEngine::class),
                    $c->get(\FluxImporter\Importer\ImportBudget::class),
                ),
        );

        $this->container->set(
            \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\PrepareImportEndpoint =>
                new \FluxImporter\Api\Endpoints\PrepareImportEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Core\ImporterValidator::class),
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                    $c->get(\FluxImporter\Importer\ReconciliationService::class),
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ProcessImportEndpoint =>
                new \FluxImporter\Api\Endpoints\ProcessImportEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(\FluxImporter\Importer\ChunkedProcessor::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ImportControlEndpoint =>
                new \FluxImporter\Api\Endpoints\ImportControlEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                    $c->get(\FluxImporter\Queue\ChunkQueueInterface::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ImportStatusEndpoint =>
                new \FluxImporter\Api\Endpoints\ImportStatusEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                ),
        );
```

Append the four new endpoint classes to the `$endpoints` array passed into `RestController`:

```php
        $endpoints = [
            \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
            \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
            \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
            \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
        ];
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: all container tests pass.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git commit -m "feat(slice-d): bind queue, services, and four import endpoints in container"
```

---

## Task 17: Integration test — full importer run round-trip

**Files:**
- Create: `tests/Integration/ImporterRunTest.php`

- [ ] **Step 1: Write the integration test**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Integration;

use FluxImporter\Api\Endpoints\PrepareImportEndpoint;
use FluxImporter\Api\Endpoints\ProcessImportEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\PostDestination;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImporterRunTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private TransientChunkQueue $queue;
    private PrepareImportEndpoint $prepare;
    private ProcessImportEndpoint $process;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $files = new FileRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $factory = new SourceFactory();
        $resolver = new FileResolver($files);
        $validator = new ImporterValidator($factory, $resolver);
        $reconciliation = new ReconciliationService();
        $filter = new RecordFilter();
        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new PostDestination()),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );

        $this->prepare = new PrepareImportEndpoint(
            $this->importers, $this->logs, $factory, $resolver, $validator, $filter, $reconciliation, $this->queue,
        );
        $this->process = new ProcessImportEndpoint($this->importers, $this->logs, $processor);
    }

    public function test_full_run_creates_posts_and_completes_log(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $importerId = $this->importers->create([
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // Prepare
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $resp = $this->prepare->handle($req);
        $logId = (int) $resp->get_data()['data']['log_id'];
        self::assertSame(3, $resp->get_data()['data']['total_records']);

        // Process — single chunk
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status']);
        self::assertSame(3, $row['stats']['processed']);
        self::assertSame(3, $row['stats']['created']);
        self::assertCount(3, $GLOBALS['wp_test_posts']);
    }

    public function test_second_run_with_one_fewer_record_flags_removed(): void
    {
        $first = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
        ]);
        $second = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => $first, 'status' => 200],
            ['body' => $second, 'status' => 200],
        ];

        $importerId = $this->importers->create([
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // First run — populate
        $this->runOnce($importerId);

        // Second run — one record gone
        $resp = $this->prepare->handle((new WP_REST_Request('POST', ''))->set_param('id', $importerId)->set_param('id', $importerId) ?? new WP_REST_Request('POST', ''));
        // The above one-liner pattern is a workaround for fluent setters in WP_REST_Request; recreate cleanly:
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $resp = $this->prepare->handle($req);
        self::assertSame(1, $resp->get_data()['data']['reconciliation']['removed']);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->process->handle($req);

        $statuses = array_column($GLOBALS['wp_test_posts'], 'post_status');
        self::assertContains('removed', $statuses);
    }

    public function test_multi_chunk_run_completes_across_two_process_calls(): void
    {
        $records = [];
        for ($i = 0; $i < 75; $i++) {
            $records[] = ['name' => "R{$i}", 'sku' => "s{$i}"];
        }
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode($records), 'status' => 200]];

        $importerId = $this->importers->create([
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        self::assertSame(2, $prep->get_data()['data']['total_chunks']);
        $logId = (int) $prep->get_data()['data']['log_id'];

        // Chunk 0
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('running', $resp->get_data()['data']['status']);

        // Chunk 1
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 1);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        $row = $this->logs->find($logId);
        self::assertSame(75, $row['stats']['processed']);
    }

    private function runOnce(string $importerId): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $this->prepare->handle($req);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->process->handle($req);
    }
}
```

> **Note:** the second test contains one no-op `$resp` assignment as a placeholder pattern; remove it during implementation. The actual assertion uses the cleanly recreated `$req`/`$resp` pair below it.

- [ ] **Step 2: Run integration test**

Run: `vendor/bin/phpunit tests/Integration/ImporterRunTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 3: Run full suite**

Run: `composer test`
Expected: full suite green; integration tests round-trip the pipeline end-to-end.

- [ ] **Step 4: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 5: Commit**

```bash
git add tests/Integration/ImporterRunTest.php
git commit -m "test(slice-d): cover full prepare->process round-trip in integration"
```

---

## Task 18: Final gate + PR

- [ ] **Step 1: Run full suite**

Run: `composer test`
Expected: `OK (~315 tests)`. (C ended at ~216; D adds 99 — give or take with helper coverage.)

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan`
Expected: level 8 clean. Nothing new in `phpstan-baseline.neon`.

- [ ] **Step 3: Run PHPCS**

Run: `composer style:check`
Expected: Itineris clean.

- [ ] **Step 4: If any gate fails**

Fix inline, re-run only the failing gate, then re-run `composer test` to confirm no regressions. Commit each fix as its own commit: `fix(slice-d): <what>`.

- [ ] **Step 5: Push branch and open PR**

```bash
git push -u origin slice-d-import-pipeline
gh pr create --base main --title "Slice D: Chunked Import Pipeline + Post Destination" --body "$(cat <<'EOF'
## Summary
- Adds polymorphic `ChunkQueueInterface` with `Transient` (24h TTL) and `Redis` impls; `ChunkQueueFactory` probes `FLUXIMPORTER_REDIS_HOST` + `\Redis` + ping.
- Adds the chunked import pipeline: `ImportBudget` (time + memory), `MappingTransforms` (registry + `flux_importer/mapping_transforms` filter), `ImportEngine` (record orchestrator), `PostDestination` (the only `wp_*` post writer), `ReconciliationService` (removed/restored diff), and `ChunkedProcessor` (one chunk per call).
- Adds four REST endpoints: `POST import/prepare/{id}`, `POST import/process`, `POST import/pause|resume|cancel/{id}`, `GET import/status/{id}`.
- Extends `LogRepository` with `mergeStats`, `updateCursor`, `findActiveByImporter`. Cursor lives in `stats.cursor` JSON — no schema migration.
- Pause/resume is client-authoritative: `resume_offset` is always required and represents the zero-based index of the next record to process.
- One active run per importer is enforced via `409 run_in_progress`; `prepare` purges the queue before enqueue.

## Test plan
- [x] `composer test` — ~315 tests green
- [x] `composer phpstan` — level 8 clean
- [x] `composer style:check` — Itineris clean
- [x] `ImporterRunTest` round-trips a full importer run (single-chunk, multi-chunk, removed-on-rerun)

🤖 Generated with [Claude Code](https://claude.com/claude-code)
EOF
)"
```

---

## Self-Review Notes

- **Spec coverage:** Every numbered decision in `2026-04-26-slice-d-import-pipeline-design.md` maps to a task. `ChunkQueueInterface` + impls (Tasks 2-3); factory (Task 4); one-active-run + prepare-purges-before-enqueue (Task 12); stateless processor + DTO (Task 11); pause/resume contract (Tasks 11 + 13); `ImportBudget` testable seam (Task 5); `ImportEngine` flow incl. R1 + C1 + D1 + identity (Task 8); `MappingTransforms` registry (Task 6); `PostDestination` contract incl. composite identity meta keys + default `publish` (Task 7); `ReconciliationService` in `prepare` before chunking (Task 9, used in Task 12); endpoint contracts (Tasks 12-15); container bindings (Task 16).
- **Out-of-scope items preserved:** No `DestinationInterface` registry; engine depends on `PostDestination` directly. No WP-CLI command. No schema migration — cursor stays in `stats.cursor`. No `prepare` pause/resume. No concurrent runs (forbidden via 409). No retry-failed-records flow. No admin run-progress UI. No async/cron processing.
- **Consistency:** `processChunk(string, int, int, array, string, string, ?list<string>, ?string)` and `import(array, array, string, string, ?list<string>, ?string)` signatures stay aligned across processor/engine/endpoints. `ChunkResult` field names (`status`/`nextChunkIndex`/`resumeOffset`/`stats`/`reason`) are wire-mapped to JSON keys (`status`/`next_chunk_index`/`resume_offset`/`stats`/`reason`) in `ProcessImportEndpoint`. Identity composite uses `\x1f` everywhere (engine, reconciliation, destination meta).
- **WP stub coverage:** Task 1 introduces every stub later tasks need (`wp_insert_post`, `wp_update_post`, `update_post_meta`, `get_post_meta`, `wp_set_object_terms`, transients, `WP_Query` with two-key `meta_query`). `get_post_status` is added in Task 9 alongside `ReconciliationService` because it's the only consumer.
- **Test count sanity check:** Task 1 (0) + Task 2 (7) + Task 3 (5) + Task 4 (4) + Task 5 (5) + Task 6 (12) + Task 7 (10) + Task 8 (15) + Task 9 (7) + Task 10 (6) + Task 11 (6) + Task 12 (8) + Task 13 (7) + Task 14 (6) + Task 15 (3) + Task 16 (1 new test) + Task 17 (3) ≈ 105 new tests. Plus the existing 216 from C → ~321 total, comfortably matching the spec's ~315 expectation.
- **Asymmetric reads:** `ProcessImportEndpoint` reads the importer + active log on every call (cheap; both are uuid-keyed) and the full updated log row at the end of every response so `stats` is fresh; this is acceptable for the polling cadence the wizard uses.
- **Risk acknowledged in plan:** Task 12 explicitly purges before enqueue, so a stale `failed`/`cancelled` run can never leave chunks for a new prepare to trip over. The integration test in Task 17 doesn't simulate this directly, but the unit test `test_purges_queue_before_enqueue` does.

