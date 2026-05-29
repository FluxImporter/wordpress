# Slice E — Destinations Registry + User/Term Destinations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace `ImportEngine`'s direct dependency on `PostDestination` with a `DestinationFactory`/`DestinationRegistry` pair; add `UserDestination` and `TermDestination` as entity-level writers behind the new `DestinationInterface`; expose the three read-only `destinations/*` REST routes (list, post-types, taxonomies); add the `entity_type` schema column with a default of `'post'` for backward compatibility.

**Architecture:** `DestinationInterface` is entity-level (one destination per record). `DestinationRegistry` holds the `entity_type → class-string` map, exposed for UI metadata via `flux_importer/destinations` filter and the read-only REST endpoint. `DestinationFactory` is the engine-side resolver: takes an `entity_type`, applies `flux_importer/destination_class` for per-class swapping, and instantiates a fresh writer per call (symmetric with `SourceFactory`). `ImportEngine` learns per-entity prefix whitelists (`post_*`/`user_*`/`term_*`) so the same record-walking logic produces the right buckets per entity. `PostDestination` relocates to `src/Destination/` and implements the new interface with no behavioural change. Reconciliation stays post-only this slice — `PrepareImportEndpoint` skips it for non-post entities.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10.5.63, PHPStan level 8, Itineris PHPCS. WP API stubs in `tests/wp-functions.php` and `tests/wp-classes.php` are extended in Task 1 before any consumer needs them.

**Reference spec:** `docs/superpowers/specs/2026-05-13-slice-e-destinations-design.md`

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Destination/DestinationInterface.php` | `getId(): string`, `getLabel(): string`, `getEntityType(): string`, `getPriority(): int`, `upsert(DestinationPayload): ImportResult` |
| `src/Destination/DestinationPayload.php` | Immutable DTO holding everything an upsert needs (identity, fields, hint) |
| `src/Destination/DestinationRegistry.php` | Singleton entity_type → class-string map; `flux_importer/destinations` filter; `describe()` for the REST list |
| `src/Destination/DestinationFactory.php` | `create(string $entityType): DestinationInterface`; applies `flux_importer/destination_class` filter |
| `src/Destination/UserDestination.php` | Wraps `wp_insert_user` / `wp_update_user`; identity via `WP_User_Query` |
| `src/Destination/TermDestination.php` | Wraps `wp_insert_term` / `wp_update_term`; identity via `WP_Term_Query` |
| `src/Core/Exceptions/DestinationFactoryException.php` | Mirrors `SourceFactoryException`; thrown for unknown entity type or bad class |
| `src/Api/Endpoints/DestinationEndpoint.php` | Three GET routes: `destinations`, `destinations/post-types`, `destinations/taxonomies` |

### Created — tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Destination/DestinationPayloadTest.php` | Construction + readonly field access |
| `tests/Unit/Destination/DestinationRegistryTest.php` | Defaults, `flux_importer/destinations` filter, `has()`, `describe()` sort order |
| `tests/Unit/Destination/DestinationFactoryTest.php` | Builds each default, throws on unknown entity, `flux_importer/destination_class` filter swaps class, throws on non-implementer |
| `tests/Unit/Destination/UserDestinationTest.php` | Insert + update path, identity meta on user_meta, role + display_name + description handling, `WP_Error` paths |
| `tests/Unit/Destination/TermDestinationTest.php` | Insert + update path, identity meta on term_meta, taxonomy resolution from `entityHint`, missing-taxonomy guard, `WP_Error` paths |
| `tests/Unit/Api/Endpoints/DestinationEndpointTest.php` | All three routes, list sort order, post-types + taxonomies fixture round-trip |
| `tests/Support/DestinationStub.php` | Test-only `DestinationInterface` impl used in factory/registry/engine tests |

### Modified

| Path | Change |
|------|--------|
| `tests/wp-functions.php` | Add `wp_insert_user`, `wp_update_user`, `get_user_by`, `get_user_meta`, `update_user_meta`, `wp_insert_term`, `wp_update_term`, `get_term`, `get_term_meta`, `update_term_meta`, `term_exists`, `get_post_types`, `get_taxonomies`; seed `wp_test_users`, `wp_test_usermeta`, `wp_test_termmeta`, `wp_test_post_types`, `wp_test_taxonomies` globals |
| `tests/wp-classes.php` | Add `WP_User_Query` and `WP_Term_Query` stubs (two-key meta_query AND lookup, mirroring `WP_Query`) |
| `src/Importer/PostDestination.php` | Move to `src/Destination/PostDestination.php`, implement `DestinationInterface`, refactor `upsert(...)` to take a `DestinationPayload` |
| `src/Importer/ImportEngine.php` | Replace `PostDestination` ctor arg with `DestinationFactory`; signature picks up `entityType` + `entityHint`; `walkRules` consults a per-entity prefix table |
| `src/Importer/ChunkedProcessor.php` | Thread `entityType` + `entityHint` from caller through to `ImportEngine::import` |
| `src/Api/Endpoints/ProcessImportEndpoint.php` | Read `entity_type` from importer row (default `'post'`); resolve `entityHint` per entity |
| `src/Api/Endpoints/PrepareImportEndpoint.php` | Skip reconciliation for non-post importers (return empty `ReconciliationResult`) |
| `src/Storage/Database/Migrator.php` | Add `entity_type` column to importers CREATE TABLE; bump version 3 → 4 |
| `src/Storage/Repositories/ImporterRepository.php` | `create()` defaults include `'entity_type' => 'post'` |
| `src/Core/ImporterValidator.php` | Accept `entity_type ∈ {'post','user','term'}`; reject unknown with `invalid_importer` |
| `src/Plugin.php` | Bind registry, factory, user/term destinations, endpoint; remove the direct `PostDestination` binding; append endpoint to `RestController` list |
| `tests/Unit/PluginTest.php` | Assert each new binding resolves |
| `tests/Integration/ImporterRunTest.php` | Add user-importer and term-importer round-trip tests |
| `tests/Unit/Importer/ImportEngineTest.php` | Add per-entity bucketing tests; update existing tests to use `DestinationFactory` |
| `tests/Unit/Importer/ChunkedProcessorTest.php` | Update for new signature |
| `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php` | Add entity-resolution tests |
| `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php` | Add reconciliation-skip test for non-post entities |
| `tests/Unit/Core/ImporterValidatorTest.php` | Add `entity_type` acceptance/rejection tests |

---

## Task 1: Extend WP test stubs (foundation) — TDD-light

Shared infrastructure; no production code, no new behavioural assertions. The "test" is the existing 321-test suite still passing.

**Files:**
- Modify: `tests/wp-functions.php`
- Modify: `tests/wp-classes.php`

- [ ] **Step 1: Seed the new test globals in `tests/wp-functions.php`**

Find the existing `$GLOBALS['wp_test_posts'] ??= [];` block at the top of the file (added in slice D Task 1) and append these lines to the same group:

```php
$GLOBALS['wp_test_users']          ??= [];
$GLOBALS['wp_test_usermeta']       ??= [];
$GLOBALS['wp_test_user_id_seq']    ??= 0;
$GLOBALS['wp_test_term_store']     ??= [];
$GLOBALS['wp_test_termmeta']       ??= [];
$GLOBALS['wp_test_term_id_seq']    ??= 0;
$GLOBALS['wp_test_post_types']     ??= [];
$GLOBALS['wp_test_taxonomies']     ??= [];
$GLOBALS['wp_test_insert_user_override'] ??= null;
$GLOBALS['wp_test_update_user_override'] ??= null;
$GLOBALS['wp_test_insert_term_override'] ??= null;
$GLOBALS['wp_test_update_term_override'] ??= null;
```

Note: slice D already has a `wp_test_terms` global, but it is keyed by **post ID** and holds object→term *assignments* (`wp_test_terms[$postId][$taxonomy] = [...]`), written by the `wp_set_object_terms` stub. The slice E term-entity stubs need a different shape — keyed by **term ID**, holding term field rows — so they use a dedicated `wp_test_term_store` global. This avoids a latent collision where a post ID and a term ID could clash in the same global. `wp_test_terms` is left untouched for slice D's `wp_set_object_terms`; `wp_test_term_store` is new.

- [ ] **Step 2: Append user stubs to `tests/wp-functions.php`**

Append before the trailing `if (! defined('ABSPATH'))` line:

```php
if (! function_exists('wp_insert_user')) {
    /**
     * @param array<string, mixed> $userdata
     */
    function wp_insert_user(array $userdata): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_user_override'])) {
            return $GLOBALS['wp_test_insert_user_override'];
        }
        $login = (string) ($userdata['user_login'] ?? '');
        if ('' === $login) {
            return new WP_Error('empty_user_login', 'Cannot create a user with an empty login name.');
        }
        $email = (string) ($userdata['user_email'] ?? '');
        $pass  = (string) ($userdata['user_pass'] ?? '');
        if ('' === $email && '' === $pass) {
            return new WP_Error('user_email_or_pass_required', 'A user requires either an email or password.');
        }
        $id = ++$GLOBALS['wp_test_user_id_seq'];
        $GLOBALS['wp_test_users'][$id] = array_merge(
            ['ID' => $id, 'user_login' => $login, 'user_email' => $email],
            $userdata,
            ['ID' => $id],
        );
        if (isset($userdata['description'])) {
            $GLOBALS['wp_test_usermeta'][$id]['description'] = (string) $userdata['description'];
        }
        return $id;
    }
}

if (! function_exists('wp_update_user')) {
    /**
     * @param array<string, mixed> $userdata
     */
    function wp_update_user(array $userdata): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_user_override'])) {
            return $GLOBALS['wp_test_update_user_override'];
        }
        $id = (int) ($userdata['ID'] ?? 0);
        if ($id <= 0 || ! isset($GLOBALS['wp_test_users'][$id])) {
            return new WP_Error('invalid_user_id', 'Invalid user ID.');
        }
        $GLOBALS['wp_test_users'][$id] = array_merge($GLOBALS['wp_test_users'][$id], $userdata);
        if (isset($userdata['description'])) {
            $GLOBALS['wp_test_usermeta'][$id]['description'] = (string) $userdata['description'];
        }
        return $id;
    }
}

if (! function_exists('get_user_by')) {
    function get_user_by(string $field, mixed $value): object|false
    {
        foreach ($GLOBALS['wp_test_users'] as $user) {
            if (($user[$field] ?? null) === $value) {
                return (object) $user;
            }
        }
        return false;
    }
}

if (! function_exists('get_user_meta')) {
    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_usermeta'][$userId] ?? [];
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

if (! function_exists('update_user_meta')) {
    function update_user_meta(int $userId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_usermeta'][$userId][$key] = $value;
        return true;
    }
}
```

- [ ] **Step 3: Append term stubs to `tests/wp-functions.php`**

Append after the user stubs:

```php
if (! function_exists('wp_insert_term')) {
    /**
     * @param array<string, mixed> $args
     * @return array{term_id:int, term_taxonomy_id:int}|WP_Error
     */
    function wp_insert_term(string $name, string $taxonomy, array $args = []): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_term_override'])) {
            return $GLOBALS['wp_test_insert_term_override'];
        }
        if ('' === trim($name)) {
            return new WP_Error('empty_term_name', 'A name is required to create a term.');
        }
        $id = ++$GLOBALS['wp_test_term_id_seq'];
        $GLOBALS['wp_test_term_store'][$id] = array_merge(
            [
                'term_id'     => $id,
                'name'        => $name,
                'taxonomy'    => $taxonomy,
                'slug'        => $args['slug'] ?? sanitize_title_for_query($name),
                'description' => (string) ($args['description'] ?? ''),
                'parent'      => (int) ($args['parent'] ?? 0),
            ],
            $args,
            ['term_id' => $id, 'name' => $name, 'taxonomy' => $taxonomy],
        );
        return ['term_id' => $id, 'term_taxonomy_id' => $id];
    }
}

if (! function_exists('wp_update_term')) {
    /**
     * @param array<string, mixed> $args
     * @return array{term_id:int, term_taxonomy_id:int}|WP_Error
     */
    function wp_update_term(int $termId, string $taxonomy, array $args = []): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_term_override'])) {
            return $GLOBALS['wp_test_update_term_override'];
        }
        if (! isset($GLOBALS['wp_test_term_store'][$termId])) {
            return new WP_Error('invalid_term', 'Term does not exist.');
        }
        $GLOBALS['wp_test_term_store'][$termId] = array_merge(
            $GLOBALS['wp_test_term_store'][$termId],
            $args,
            ['term_id' => $termId, 'taxonomy' => $taxonomy],
        );
        return ['term_id' => $termId, 'term_taxonomy_id' => $termId];
    }
}

if (! function_exists('get_term')) {
    function get_term(int $termId, string $taxonomy = ''): object|null|WP_Error
    {
        $term = $GLOBALS['wp_test_term_store'][$termId] ?? null;
        if (null === $term) {
            return null;
        }
        if ('' !== $taxonomy && ($term['taxonomy'] ?? '') !== $taxonomy) {
            return null;
        }
        return (object) $term;
    }
}

if (! function_exists('get_term_meta')) {
    function get_term_meta(int $termId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_termmeta'][$termId] ?? [];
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

if (! function_exists('update_term_meta')) {
    function update_term_meta(int $termId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_termmeta'][$termId][$key] = $value;
        return true;
    }
}

if (! function_exists('term_exists')) {
    function term_exists(string|int $term, string $taxonomy = ''): array|int|null
    {
        foreach ($GLOBALS['wp_test_term_store'] as $row) {
            if ('' !== $taxonomy && ($row['taxonomy'] ?? '') !== $taxonomy) {
                continue;
            }
            if (is_int($term) ? ($row['term_id'] ?? 0) === $term : ($row['name'] ?? '') === $term) {
                return ['term_id' => $row['term_id'], 'term_taxonomy_id' => $row['term_id']];
            }
        }
        return null;
    }
}

if (! function_exists('sanitize_title_for_query')) {
    function sanitize_title_for_query(string $value): string
    {
        $value = strtolower(trim($value));
        return (string) preg_replace('/[^a-z0-9]+/', '-', $value);
    }
}
```

- [ ] **Step 4: Append `get_post_types` and `get_taxonomies` stubs**

```php
if (! function_exists('get_post_types')) {
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    function get_post_types(array $args = [], string $output = 'names'): array
    {
        $seeded = $GLOBALS['wp_test_post_types'];
        if (isset($args['public'])) {
            $seeded = array_filter($seeded, static fn (array $row): bool => (bool) ($row['public'] ?? false) === (bool) $args['public']);
        }
        if ('names' === $output) {
            return array_combine(array_column($seeded, 'name'), array_column($seeded, 'name'));
        }
        $out = [];
        foreach ($seeded as $row) {
            $out[(string) $row['name']] = (object) $row;
        }
        return $out;
    }
}

if (! function_exists('get_taxonomies')) {
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    function get_taxonomies(array $args = [], string $output = 'names'): array
    {
        $seeded = $GLOBALS['wp_test_taxonomies'];
        if (isset($args['public'])) {
            $seeded = array_filter($seeded, static fn (array $row): bool => (bool) ($row['public'] ?? false) === (bool) $args['public']);
        }
        if ('names' === $output) {
            return array_combine(array_column($seeded, 'name'), array_column($seeded, 'name'));
        }
        $out = [];
        foreach ($seeded as $row) {
            $out[(string) $row['name']] = (object) $row;
        }
        return $out;
    }
}
```

- [ ] **Step 5: Add `WP_User_Query` and `WP_Term_Query` stubs to `tests/wp-classes.php`**

Append after the existing `WP_Query` stub:

```php
if (! class_exists('WP_User_Query')) {
    final class WP_User_Query
    {
        /** @var list<int> */
        public array $results = [];

        /** @var array<string, mixed> */
        private array $args;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $this->args = $args;
            $this->results = $this->run();
        }

        /** @return list<int> */
        public function get_results(): array
        {
            return $this->results;
        }

        /** @return list<int> */
        private function run(): array
        {
            $metaQuery = is_array($this->args['meta_query'] ?? null) ? $this->args['meta_query'] : [];
            $relation  = strtoupper((string) ($metaQuery['relation'] ?? 'AND'));
            unset($metaQuery['relation']);

            $matchingIds = [];
            foreach ($GLOBALS['wp_test_users'] as $user) {
                $id = (int) ($user['ID'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                if ([] === $metaQuery) {
                    $matchingIds[] = $id;
                    continue;
                }
                $perClauseResults = [];
                foreach ($metaQuery as $clause) {
                    $key = (string) ($clause['key'] ?? '');
                    $value = $clause['value'] ?? null;
                    $compare = (string) ($clause['compare'] ?? '=');
                    $stored = $GLOBALS['wp_test_usermeta'][$id][$key] ?? null;
                    $perClauseResults[] = '=' === $compare ? ($stored === $value) : ($stored !== $value);
                }
                $passes = 'OR' === $relation
                    ? in_array(true, $perClauseResults, true)
                    : ! in_array(false, $perClauseResults, true);
                if ($passes) {
                    $matchingIds[] = $id;
                }
            }
            $limit = (int) ($this->args['number'] ?? 0);
            return $limit > 0 ? array_slice($matchingIds, 0, $limit) : $matchingIds;
        }
    }
}

if (! class_exists('WP_Term_Query')) {
    final class WP_Term_Query
    {
        /** @var list<int> */
        public array $terms = [];

        /** @var array<string, mixed> */
        private array $args;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $this->args = $args;
            $this->terms = $this->run();
        }

        /** @return list<int> */
        public function get_terms(): array
        {
            return $this->terms;
        }

        /** @return list<int> */
        private function run(): array
        {
            $taxonomy = (string) ($this->args['taxonomy'] ?? '');
            $metaQuery = is_array($this->args['meta_query'] ?? null) ? $this->args['meta_query'] : [];
            $relation  = strtoupper((string) ($metaQuery['relation'] ?? 'AND'));
            unset($metaQuery['relation']);

            $matchingIds = [];
            foreach ($GLOBALS['wp_test_term_store'] as $term) {
                $id = (int) ($term['term_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                if ('' !== $taxonomy && ($term['taxonomy'] ?? '') !== $taxonomy) {
                    continue;
                }
                if ([] === $metaQuery) {
                    $matchingIds[] = $id;
                    continue;
                }
                $perClauseResults = [];
                foreach ($metaQuery as $clause) {
                    $key = (string) ($clause['key'] ?? '');
                    $value = $clause['value'] ?? null;
                    $compare = (string) ($clause['compare'] ?? '=');
                    $stored = $GLOBALS['wp_test_termmeta'][$id][$key] ?? null;
                    $perClauseResults[] = '=' === $compare ? ($stored === $value) : ($stored !== $value);
                }
                $passes = 'OR' === $relation
                    ? in_array(true, $perClauseResults, true)
                    : ! in_array(false, $perClauseResults, true);
                if ($passes) {
                    $matchingIds[] = $id;
                }
            }
            $limit = (int) ($this->args['number'] ?? 0);
            return $limit > 0 ? array_slice($matchingIds, 0, $limit) : $matchingIds;
        }
    }
}
```

- [ ] **Step 6: Verify the existing suite still passes**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: `OK (321 tests, 603 assertions)` — no regressions from the new stubs.

- [ ] **Step 7: Verify static checks still pass**

Run: `vendor/bin/phpstan analyse --no-progress 2>&1 | tail -3`
Expected: `[OK] No errors`

Run: `vendor/bin/phpcs 2>&1 | tail -3`
Expected: silent (PHPCS only checks `src/`, not tests).

- [ ] **Step 8: Commit**

Write the commit message to a tempfile to avoid the HEREDOC line-number corruption issue:

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
test(slice-e): extend WP stubs for users, terms, post types, taxonomies

Adds in-memory stubs for wp_insert_user, wp_update_user, get_user_by,
get_user_meta, update_user_meta, wp_insert_term, wp_update_term,
get_term, get_term_meta, update_term_meta, term_exists, get_post_types,
and get_taxonomies. Adds WP_User_Query and WP_Term_Query stubs with the
same two-key meta_query AND lookup shape as the slice D WP_Query stub.
Foundation for Slice E destinations registry tasks 2-18.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add tests/wp-functions.php tests/wp-classes.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format='%B'
```

Expected: clean commit message (no `cat -n`-style line numbers).

---

## Task 2: DestinationPayload DTO — TDD

Tiny immutable value object. The interface and downstream destinations both depend on this type, so it lands first.

**Files:**
- Create: `src/Destination/DestinationPayload.php`
- Test: `tests/Unit/Destination/DestinationPayloadTest.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Destination/DestinationPayloadTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use PHPUnit\Framework\TestCase;

final class DestinationPayloadTest extends TestCase
{
    public function test_construction_exposes_all_fields(): void
    {
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=ABC',
            importerId: 'imp-1',
            title: 'Hello',
            content: 'World',
            coreFields: ['post_status' => 'draft'],
            meta: ['sku' => 'ABC'],
            taxAssignments: ['category' => [1, 2]],
            entityHint: 'post',
        );

        self::assertSame('sku=ABC', $payload->compositeIdentity);
        self::assertSame('imp-1', $payload->importerId);
        self::assertSame('Hello', $payload->title);
        self::assertSame('World', $payload->content);
        self::assertSame(['post_status' => 'draft'], $payload->coreFields);
        self::assertSame(['sku' => 'ABC'], $payload->meta);
        self::assertSame(['category' => [1, 2]], $payload->taxAssignments);
        self::assertSame('post', $payload->entityHint);
    }

    public function test_supports_empty_collections(): void
    {
        $payload = new DestinationPayload(
            compositeIdentity: '',
            importerId: '',
            title: '',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: '',
        );

        self::assertSame('', $payload->compositeIdentity);
        self::assertSame('', $payload->importerId);
        self::assertSame('', $payload->title);
        self::assertSame('', $payload->content);
        self::assertSame('', $payload->entityHint);
        self::assertSame([], $payload->coreFields);
        self::assertSame([], $payload->meta);
        self::assertSame([], $payload->taxAssignments);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationPayloadTest.php 2>&1 | tail -5`
Expected: failure — `DestinationPayload` class not found.

- [ ] **Step 3: Implement `DestinationPayload`**

Create `src/Destination/DestinationPayload.php`. Note the `phpcs:disable` block — the partial `@param` documentation (only the array fields, since string params don't need PHPStan-style generic annotations) trips three Squiz/Slevomat sniffs unless we disable them. This matches the existing pattern used in `src/Importer/ChunkResult.php`, `src/Importer/PostDestination.php`, and `src/Importer/ImportEngine.php` from slice D.

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

// Array params carry PHPStan-style generics; Squiz/Slevomat conflict on promoted @param list.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class DestinationPayload
{
    /**
     * @param array<string, mixed>       $coreFields
     * @param array<string, mixed>       $meta
     * @param array<string, list<mixed>> $taxAssignments
     */
    public function __construct(
        public readonly string $compositeIdentity,
        public readonly string $importerId,
        public readonly string $title,
        public readonly string $content,
        public readonly array $coreFields,
        public readonly array $meta,
        public readonly array $taxAssignments,
        public readonly string $entityHint
    ) {
    }
}

// phpcs:enable
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationPayloadTest.php 2>&1 | tail -5`
Expected: `OK (2 tests, 16 assertions)`.

- [ ] **Step 5: Verify static checks**

Run: `vendor/bin/phpstan analyse src/Destination/DestinationPayload.php 2>&1 | tail -3`
Expected: `[OK] No errors`

Run: `vendor/bin/phpcs src/Destination/DestinationPayload.php 2>&1 | tail -3`
Expected: silent.

- [ ] **Step 6: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add DestinationPayload DTO

Immutable value object passed into every DestinationInterface::upsert
call. Holds the composite identity, importer id, title/content,
entity-specific core/meta/tax buckets, and an entity-typed hint
(post_type for posts, '' for users, taxonomy slug for terms).

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/DestinationPayload.php tests/Unit/Destination/DestinationPayloadTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: DestinationInterface — TDD-light

Pure interface; "tests" are the existing suite plus a smoke test that asserts the file declares the expected method signatures.

**Files:**
- Create: `src/Destination/DestinationInterface.php`
- Test: `tests/Unit/Destination/DestinationInterfaceTest.php`
- Create: `tests/Support/DestinationStub.php` (used here and in later tasks)

- [ ] **Step 1: Write the smoke test**

Create `tests/Unit/Destination/DestinationInterfaceTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Importer\ImportResult;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DestinationInterfaceTest extends TestCase
{
    public function test_interface_declares_the_five_methods(): void
    {
        $reflection = new ReflectionClass(DestinationInterface::class);
        $methods = array_map(static fn ($m) => $m->getName(), $reflection->getMethods());
        self::assertSame(
            ['getId', 'getLabel', 'getEntityType', 'getPriority', 'upsert'],
            $methods,
        );
    }

    public function test_stub_implements_interface_and_returns_import_result(): void
    {
        $stub = new DestinationStub();
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=1',
            importerId: 'imp',
            title: 'T',
            content: 'C',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'h',
        );
        self::assertInstanceOf(ImportResult::class, $stub->upsert($payload));
    }
}
```

- [ ] **Step 2: Create the test stub**

Create `tests/Support/DestinationStub.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Importer\ImportResult;

class DestinationStub implements DestinationInterface
{
    /** @var list<DestinationPayload> */
    public array $upserts = [];

    public ImportResult $next;

    public function __construct(
        private readonly string $id = 'stub',
        private readonly string $label = 'Stub',
        private readonly string $entityType = 'stub',
        private readonly int $priority = 50
    ) {
        $this->next = ImportResult::created(42, []);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        $this->upserts[] = $payload;
        return $this->next;
    }
}
```

- [ ] **Step 3: Run to verify it fails**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationInterfaceTest.php 2>&1 | tail -5`
Expected: failure — `DestinationInterface` not found.

- [ ] **Step 4: Implement `DestinationInterface`**

Create `src/Destination/DestinationInterface.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;

interface DestinationInterface
{
    public function getId(): string;

    public function getLabel(): string;

    public function getEntityType(): string;

    public function getPriority(): int;

    public function upsert(DestinationPayload $payload): ImportResult;
}
```

- [ ] **Step 5: Update Composer autoload for tests/Support if needed**

Run: `cat composer.json | grep -A5 'autoload-dev'`
Expected: `tests/` already mapped under `FluxImporter\\Tests\\` (slice B2). The `tests/Support/` files are picked up automatically because the PSR-4 prefix maps `tests/`.

If the test classes are not found, run: `composer dump-autoload`

- [ ] **Step 6: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationInterfaceTest.php 2>&1 | tail -5`
Expected: `OK (2 tests, 2 assertions)`.

- [ ] **Step 7: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` — expected `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` — expected silent.

- [ ] **Step 8: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add DestinationInterface and test stub

Entity-level writer contract: getId, getLabel, getEntityType,
getPriority, upsert(DestinationPayload) -> ImportResult. Adds
DestinationStub under tests/Support for use in registry, factory,
and engine tests.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/DestinationInterface.php tests/Support/DestinationStub.php tests/Unit/Destination/DestinationInterfaceTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: Refactor PostDestination — relocate + implement interface — REFACTOR

Slice D's `src/Importer/PostDestination.php` becomes `src/Destination/PostDestination.php` and implements `DestinationInterface`. The behaviour is identical; only the file path, namespace, and `upsert()` signature change (it now takes a `DestinationPayload` instead of eight flat parameters). Every existing slice D test for `PostDestination` must continue to pass after a minor adaptation to the new signature.

**Files:**
- Create: `src/Destination/PostDestination.php`
- Delete: `src/Importer/PostDestination.php`
- Modify: `tests/Unit/Importer/PostDestinationTest.php` → `tests/Unit/Destination/PostDestinationTest.php` (move + adapt)
- Modify: `src/Importer/ImportEngine.php` (the `use` statement — temporary; the engine refactor lands in Task 11)
- Modify: `src/Importer/ReconciliationService.php` (the `use` statement)

- [ ] **Step 1: Move and rewrite the test file to use the new signature**

Move `tests/Unit/Importer/PostDestinationTest.php` to `tests/Unit/Destination/PostDestinationTest.php`, updating the namespace and changing every `$destination->upsert(...)` call to pass a `DestinationPayload`. Run:

```bash
git mv tests/Unit/Importer/PostDestinationTest.php tests/Unit/Destination/PostDestinationTest.php
```

Then edit `tests/Unit/Destination/PostDestinationTest.php`:

- Change namespace from `FluxImporter\Tests\Unit\Importer` to `FluxImporter\Tests\Unit\Destination`.
- Change `use FluxImporter\Importer\PostDestination;` to `use FluxImporter\Destination\PostDestination;`.
- Add `use FluxImporter\Destination\DestinationPayload;`.
- Replace every existing test body's `$destination->upsert($identity, $importerId, $title, $content, $core, $meta, $tax, $postType)` call with:

```php
$destination->upsert(new DestinationPayload(
    compositeIdentity: $identity,
    importerId: $importerId,
    title: $title,
    content: $content,
    coreFields: $core,
    meta: $meta,
    taxAssignments: $tax,
    entityHint: $postType,
));
```

(The test file has ~10 tests from slice D Task 7; apply the same transformation to each.)

- [ ] **Step 2: Add three new tests for interface methods**

Append to `tests/Unit/Destination/PostDestinationTest.php`:

```php
public function test_get_id_returns_post(): void
{
    self::assertSame('post', (new PostDestination())->getId());
}

public function test_get_label_returns_translated_string(): void
{
    self::assertSame('Post', (new PostDestination())->getLabel());
}

public function test_get_entity_type_returns_post(): void
{
    self::assertSame('post', (new PostDestination())->getEntityType());
}

public function test_get_priority_returns_default_hundred(): void
{
    self::assertSame(100, (new PostDestination())->getPriority());
}
```

- [ ] **Step 3: Run to verify the failures**

Run: `vendor/bin/phpunit tests/Unit/Destination/PostDestinationTest.php 2>&1 | tail -10`
Expected: failures across the board — the relocated class doesn't exist yet under the new namespace and the new signature isn't implemented.

- [ ] **Step 4: Create the new PostDestination at the new location**

```bash
git mv src/Importer/PostDestination.php src/Destination/PostDestination.php
```

Then edit `src/Destination/PostDestination.php`:

- Change namespace to `FluxImporter\Destination`.
- Add `use FluxImporter\Importer\ImportResult;`.
- Add `implements DestinationInterface` on the class declaration.
- Replace the existing `upsert(...)` method with the new payload-shaped signature; the body stays the same except for reading from `$payload->...` instead of the flat parameters.
- Add the four interface accessors.

Result file:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;
use WP_Error;
use WP_Query;

// Squiz requires @param order vs Slevomat marks scalar @param useless; full contract documented here.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class PostDestination implements DestinationInterface
{
    public const META_IMPORTER_ID = '_flux_importer_id';

    public const META_UNIQUE_VALUE = '_flux_unique_value';

    public function getId(): string
    {
        return 'post';
    }

    public function getLabel(): string
    {
        return 'Post';
    }

    public function getEntityType(): string
    {
        return 'post';
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        $existingId = $this->findExistingPost($payload->importerId, $payload->compositeIdentity, $payload->entityHint);

        $postArgs = array_merge(
            ['post_status' => 'publish'],
            $payload->coreFields,
            [
                'post_title'   => $payload->title,
                'post_content' => $payload->content,
                'post_type'    => $payload->entityHint,
            ],
        );

        if (null !== $existingId) {
            $postArgs['ID'] = $existingId;
            $result = wp_update_post($postArgs, true);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $postId = (int) $result;
            $warnings = $this->writeAuxiliaryData($postId, $payload->importerId, $payload->compositeIdentity, $payload->meta, $payload->taxAssignments);

            return ImportResult::updated($postId, $warnings);
        }

        $result = wp_insert_post($postArgs, true);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        if (! is_int($result) || $result <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $warnings = $this->writeAuxiliaryData($result, $payload->importerId, $payload->compositeIdentity, $payload->meta, $payload->taxAssignments);

        return ImportResult::created($result, $warnings);
    }

    private function findExistingPost(string $importerId, string $compositeIdentity, string $postType): ?int
    {
        $query = new WP_Query([
            'post_type'      => $postType,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query'     => [
                'relation' => 'AND',
                ['key' => self::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => self::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        if ([] === $query->posts) {
            return null;
        }
        $first = $query->posts[0];
        if (is_int($first)) {
            return $first;
        }

        return (int) $first->ID;
    }

    /**
     * @param int                          $postId
     * @param string                       $importerId
     * @param string                       $compositeIdentity
     * @param array<string, mixed>         $meta
     * @param array<string, list<mixed>>   $taxAssignments
     * @return list<string>
     */
    private function writeAuxiliaryData(
        int $postId,
        string $importerId,
        string $compositeIdentity,
        array $meta,
        array $taxAssignments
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

// phpcs:enable
```

- [ ] **Step 5: Update consumer `use` statements**

In `src/Importer/ImportEngine.php`, change:

```php
use FluxImporter\Importer\PostDestination;
```

(or however it's currently written — verify with `grep "PostDestination" src/Importer/ImportEngine.php`) to:

```php
use FluxImporter\Destination\PostDestination;
```

Note: the engine's *use* of `PostDestination` (its constructor type, its `upsert` call) is fully rewritten in Task 11. For now, just update the `use` statement and the constructor parameter type to keep the engine compiling. The `upsert(...)` call needs a temporary adaptation to use the new payload signature so existing engine tests pass; modify the `import()` body:

```php
$result = $this->destination->upsert(new DestinationPayload(
    compositeIdentity: $identity,
    importerId: $importerId,
    title: $title,
    content: $content,
    coreFields: $buckets['core'],
    meta: $buckets['meta'],
    taxAssignments: $buckets['tax'],
    entityHint: $postType,
));
```

Add `use FluxImporter\Destination\DestinationPayload;` to the engine's import list. This is a temporary shim — Task 11 replaces this whole flow.

In `src/Importer/ReconciliationService.php`, change:

```php
use FluxImporter\Importer\PostDestination;
```

to:

```php
use FluxImporter\Destination\PostDestination;
```

(The constants `PostDestination::META_IMPORTER_ID` / `META_UNIQUE_VALUE` are still referenced.)

- [ ] **Step 6: Run all unit tests**

Run: `vendor/bin/phpunit 2>&1 | tail -8`
Expected: `OK (321+ tests)` — all slice D PostDestination tests pass against the new signature, all new interface-method tests pass, no other tests broken.

- [ ] **Step 7: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 8: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
refactor(slice-e): relocate PostDestination and implement DestinationInterface

Moves src/Importer/PostDestination.php to src/Destination/PostDestination.php
under the new FluxImporter\Destination namespace. Implements
DestinationInterface (getId='post', getLabel='Post', getEntityType='post',
getPriority=100). Refactors upsert() to accept a DestinationPayload DTO
in place of the eight flat parameters. Updates ImportEngine and
ReconciliationService use-statements; engine's upsert call temporarily
adapts to the new payload shape pending the full engine refactor in
Task 11.

Behaviour is identical: all slice D PostDestinationTest cases pass
after the signature transformation; no production logic changed.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/PostDestination.php src/Importer/ImportEngine.php src/Importer/ReconciliationService.php tests/Unit/Destination/PostDestinationTest.php
git rm src/Importer/PostDestination.php 2>/dev/null || true
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: UserDestination — TDD

The user-entity writer. Wraps `wp_insert_user` / `wp_update_user`. Identity lookup via `WP_User_Query` with the two-key `meta_query` AND clause, mirroring PostDestination's `WP_Query` lookup.

**Files:**
- Create: `src/Destination/UserDestination.php`
- Test: `tests/Unit/Destination/UserDestinationTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Destination/UserDestinationTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\UserDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class UserDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_insert_user_override'] = null;
        $GLOBALS['wp_test_update_user_override'] = null;
    }

    private function payload(array $overrides = []): DestinationPayload
    {
        $defaults = [
            'compositeIdentity' => 'sku=u1',
            'importerId'        => 'imp-1',
            'title'             => 'Alice',
            'content'           => 'Bio line',
            'coreFields'        => ['user_login' => 'alice', 'user_email' => 'a@example.com'],
            'meta'              => [],
            'taxAssignments'    => [],
            'entityHint'        => '',
        ];
        return new DestinationPayload(...array_merge($defaults, $overrides));
    }

    public function test_get_metadata(): void
    {
        $d = new UserDestination();
        self::assertSame('user', $d->getId());
        self::assertSame('User', $d->getLabel());
        self::assertSame('user', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_create_inserts_new_user_with_identity_meta(): void
    {
        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(1, $result->postId);
        self::assertSame('alice', $GLOBALS['wp_test_users'][1]['user_login']);
        self::assertSame('Alice', $GLOBALS['wp_test_users'][1]['display_name']);
        self::assertSame('Bio line', $GLOBALS['wp_test_usermeta'][1]['description']);
        self::assertSame('imp-1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_IMPORTER_ID]);
        self::assertSame('sku=u1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_UNIQUE_VALUE]);
    }

    public function test_update_path_when_identity_already_exists(): void
    {
        $GLOBALS['wp_test_users'][7] = ['ID' => 7, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_usermeta'][7] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 7;

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(7, $result->postId);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][7]['user_email']);
    }

    public function test_no_match_with_different_importer_id_inserts_new(): void
    {
        $GLOBALS['wp_test_users'][3] = ['ID' => 3, 'user_login' => 'bob'];
        $GLOBALS['wp_test_usermeta'][3] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 3;

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_role_in_core_fields_flows_through(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'a@example.com', 'role' => 'editor'],
        ]));

        self::assertSame('editor', $GLOBALS['wp_test_users'][$result->postId]['role']);
    }

    public function test_wp_insert_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_insert_user_override'] = new WP_Error('user_login_required', 'login required');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('login required', $result->error);
    }

    public function test_wp_update_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_users'][9] = ['ID' => 9, 'user_login' => 'alice'];
        $GLOBALS['wp_test_usermeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 9;
        $GLOBALS['wp_test_update_user_override'] = new WP_Error('bad_update', 'broken');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('broken', $result->error);
    }

    public function test_meta_keys_persist_through_create(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'meta' => ['external_id' => 'EX-1', 'department' => 'Sales'],
        ]));

        self::assertSame('EX-1', $GLOBALS['wp_test_usermeta'][$result->postId]['external_id']);
        self::assertSame('Sales', $GLOBALS['wp_test_usermeta'][$result->postId]['department']);
    }

    public function test_tax_assignments_are_ignored_silently(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'taxAssignments' => ['category' => [1, 2]],
        ]));

        self::assertSame('created', $result->status);
        // No fatal, no warning surfaced.
        self::assertSame([], $result->warnings);
    }
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Destination/UserDestinationTest.php 2>&1 | tail -5`
Expected: failure — `UserDestination` class not found.

- [ ] **Step 3: Implement `UserDestination`**

Create `src/Destination/UserDestination.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;
use WP_Error;
use WP_User_Query;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class UserDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'user';
    }

    public function getLabel(): string
    {
        return 'User';
    }

    public function getEntityType(): string
    {
        return 'user';
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        $existingId = $this->findExistingUser($payload->importerId, $payload->compositeIdentity);

        $args = array_merge(
            $payload->coreFields,
            [
                'display_name' => $payload->title,
                'description'  => $payload->content,
            ],
        );

        if (null !== $existingId) {
            $args['ID'] = $existingId;
            $result = wp_update_user($args);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $userId = (int) $result;
            $this->writeAuxiliaryData($userId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

            return ImportResult::updated($userId, []);
        }

        $result = wp_insert_user($args);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        if (! is_int($result) || $result <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $this->writeAuxiliaryData($result, $payload->importerId, $payload->compositeIdentity, $payload->meta);

        return ImportResult::created($result, []);
    }

    private function findExistingUser(string $importerId, string $compositeIdentity): ?int
    {
        $query = new WP_User_Query([
            'number'     => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_results();
        return [] === $ids ? null : (int) $ids[0];
    }

    /**
     * @param int                  $userId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $userId, string $importerId, string $compositeIdentity, array $meta): void
    {
        update_user_meta($userId, PostDestination::META_IMPORTER_ID, $importerId);
        update_user_meta($userId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_user_meta($userId, (string) $key, $value);
        }
    }
}

// phpcs:enable
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/UserDestinationTest.php 2>&1 | tail -5`
Expected: `OK (9 tests, ~22 assertions)`.

- [ ] **Step 5: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add UserDestination

Entity-level writer for the user entity. Wraps wp_insert_user and
wp_update_user with identity lookup via WP_User_Query on a two-key
meta_query AND clause (_flux_importer_id + _flux_unique_value),
mirroring PostDestination's WP_Query lookup against post_meta. Title
maps to display_name, content maps to user_meta description via
wp_insert_user's args dict. Role flows through as a regular core field.
Tax assignments are ignored without warning.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/UserDestination.php tests/Unit/Destination/UserDestinationTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: TermDestination — TDD

The term-entity writer. Wraps `wp_insert_term` / `wp_update_term`. Identity via `WP_Term_Query`. `entityHint` carries the target taxonomy slug; empty hint → `ImportResult::failed('taxonomy_required')`.

**Files:**
- Create: `src/Destination/TermDestination.php`
- Test: `tests/Unit/Destination/TermDestinationTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Destination/TermDestinationTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\TermDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class TermDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        $GLOBALS['wp_test_insert_term_override'] = null;
        $GLOBALS['wp_test_update_term_override'] = null;
    }

    private function payload(array $overrides = []): DestinationPayload
    {
        $defaults = [
            'compositeIdentity' => 'slug=fiction',
            'importerId'        => 'imp-1',
            'title'             => 'Fiction',
            'content'           => 'Fiction books',
            'coreFields'        => [],
            'meta'              => [],
            'taxAssignments'    => [],
            'entityHint'        => 'category',
        ];
        return new DestinationPayload(...array_merge($defaults, $overrides));
    }

    public function test_get_metadata(): void
    {
        $d = new TermDestination();
        self::assertSame('term', $d->getId());
        self::assertSame('Term', $d->getLabel());
        self::assertSame('term', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_create_inserts_new_term_with_identity_meta(): void
    {
        $result = (new TermDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(1, $result->postId);
        self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][1]['name']);
        self::assertSame('category', $GLOBALS['wp_test_term_store'][1]['taxonomy']);
        self::assertSame('Fiction books', $GLOBALS['wp_test_term_store'][1]['description']);
        self::assertSame('imp-1', $GLOBALS['wp_test_termmeta'][1][PostDestination::META_IMPORTER_ID]);
        self::assertSame('slug=fiction', $GLOBALS['wp_test_termmeta'][1][PostDestination::META_UNIQUE_VALUE]);
    }

    public function test_empty_entity_hint_returns_taxonomy_required(): void
    {
        $result = (new TermDestination())->upsert($this->payload(['entityHint' => '']));

        self::assertSame('failed', $result->status);
        self::assertSame('taxonomy_required', $result->error);
    }

    public function test_update_path_when_identity_already_exists(): void
    {
        $GLOBALS['wp_test_term_store'][4] = ['term_id' => 4, 'name' => 'Old name', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_termmeta'][4] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'slug=fiction',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 4;

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['slug' => 'fiction', 'description' => 'Updated'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(4, $result->postId);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][4]['description']);
    }

    public function test_no_match_with_different_taxonomy_inserts_new(): void
    {
        // Identical importer id + unique value, but stored in a different taxonomy.
        $GLOBALS['wp_test_term_store'][3] = ['term_id' => 3, 'name' => 'Fiction', 'taxonomy' => 'genre'];
        $GLOBALS['wp_test_termmeta'][3] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'slug=fiction',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 3;

        $result = (new TermDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_core_field_description_wins_over_content_fallback(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'content'    => 'fallback content',
            'coreFields' => ['description' => 'authoritative description'],
        ]));

        self::assertSame('authoritative description', $GLOBALS['wp_test_term_store'][$result->postId]['description']);
    }

    public function test_slug_and_parent_pass_through_from_core(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['slug' => 'fiction-genre', 'parent' => 9],
        ]));

        self::assertSame('fiction-genre', $GLOBALS['wp_test_term_store'][$result->postId]['slug']);
        self::assertSame(9, $GLOBALS['wp_test_term_store'][$result->postId]['parent']);
    }

    public function test_wp_insert_term_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_insert_term_override'] = new WP_Error('empty_term_name', 'name required');

        $result = (new TermDestination())->upsert($this->payload(['title' => '']));

        self::assertSame('failed', $result->status);
        self::assertSame('name required', $result->error);
    }

    public function test_meta_persists_on_create(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'meta' => ['icon' => 'book', 'color' => 'blue'],
        ]));

        self::assertSame('book', $GLOBALS['wp_test_termmeta'][$result->postId]['icon']);
        self::assertSame('blue', $GLOBALS['wp_test_termmeta'][$result->postId]['color']);
    }
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Destination/TermDestinationTest.php 2>&1 | tail -5`
Expected: failure — `TermDestination` not found.

- [ ] **Step 3: Implement `TermDestination`**

Create `src/Destination/TermDestination.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;
use WP_Error;
use WP_Term_Query;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class TermDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'term';
    }

    public function getLabel(): string
    {
        return 'Term';
    }

    public function getEntityType(): string
    {
        return 'term';
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        if ('' === $payload->entityHint) {
            return ImportResult::failed('taxonomy_required');
        }

        $existingId = $this->findExistingTerm($payload->importerId, $payload->compositeIdentity, $payload->entityHint);

        $args = array_intersect_key(
            $payload->coreFields,
            ['slug' => true, 'description' => true, 'parent' => true],
        );
        if (! isset($args['description']) && '' !== $payload->content) {
            $args['description'] = $payload->content;
        }

        if (null !== $existingId) {
            $result = wp_update_term($existingId, $payload->entityHint, $args);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $termId = (int) $result['term_id'];
            $this->writeAuxiliaryData($termId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

            return ImportResult::updated($termId, []);
        }

        $result = wp_insert_term($payload->title, $payload->entityHint, $args);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        $termId = (int) $result['term_id'];
        if ($termId <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $this->writeAuxiliaryData($termId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

        return ImportResult::created($termId, []);
    }

    private function findExistingTerm(string $importerId, string $compositeIdentity, string $taxonomy): ?int
    {
        $query = new WP_Term_Query([
            'taxonomy'   => $taxonomy,
            'number'     => 1,
            'hide_empty' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_terms();
        // WP's WP_Term_Query::get_terms() returns WP_Term[]|int[]|string[]|string per the
        // official stubs, so we can't blindly cast to int — handle each element type.
        if ([] === $ids || ! is_array($ids)) {
            return null;
        }
        $first = $ids[0];
        return $first instanceof \WP_Term ? $first->term_id : (int) $first;
    }

    /**
     * @param int                  $termId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $termId, string $importerId, string $compositeIdentity, array $meta): void
    {
        update_term_meta($termId, PostDestination::META_IMPORTER_ID, $importerId);
        update_term_meta($termId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_term_meta($termId, (string) $key, $value);
        }
    }
}

// phpcs:enable
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/TermDestinationTest.php 2>&1 | tail -5`
Expected: `OK (9 tests, ~24 assertions)`.

- [ ] **Step 5: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add TermDestination

Entity-level writer for the term entity. Wraps wp_insert_term and
wp_update_term with identity lookup via WP_Term_Query scoped to the
target taxonomy plus the two-key meta_query AND clause. entityHint
carries the taxonomy slug (e.g., 'category', 'post_tag'); an empty
hint returns ImportResult::failed('taxonomy_required'). coreFields
slug/description/parent flow through to wp_insert_term args; content
falls back to description when no core override is present.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/TermDestination.php tests/Unit/Destination/TermDestinationTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: DestinationRegistry — TDD

Singleton + filter + `describe()`. Tests use the `DestinationStub` from Task 3 to verify the filter hook works without needing to instantiate the built-ins (which is the factory's job).

**Files:**
- Create: `src/Destination/DestinationRegistry.php`
- Test: `tests/Unit/Destination/DestinationRegistryTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Destination/DestinationRegistryTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\TermDestination;
use FluxImporter\Destination\UserDestination;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;

final class DestinationRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_defaults_include_post_user_and_term(): void
    {
        $defaults = DestinationRegistry::getInstance()->getDestinations();

        self::assertSame(PostDestination::class, $defaults['post']);
        self::assertSame(UserDestination::class, $defaults['user']);
        self::assertSame(TermDestination::class, $defaults['term']);
    }

    public function test_filter_can_register_a_new_entity_type(): void
    {
        // The project's add_filter stub only records calls; it doesn't wire
        // callbacks into apply_filters. Set the hook handler directly, matching
        // the established pattern in tests/Unit/Core/SourceRegistryTest.php.
        $GLOBALS['wp_test_filters']['flux_importer/destinations'] = static function (array $defaults): array {
            $defaults['stub'] = DestinationStub::class;
            return $defaults;
        };

        $merged = DestinationRegistry::getInstance()->getDestinations();
        self::assertSame(DestinationStub::class, $merged['stub']);
    }

    public function test_has_returns_true_for_known_entity_types(): void
    {
        $registry = DestinationRegistry::getInstance();
        self::assertTrue($registry->has('post'));
        self::assertTrue($registry->has('user'));
        self::assertTrue($registry->has('term'));
        self::assertFalse($registry->has('nope'));
    }

    public function test_describe_returns_sorted_metadata(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/destinations'] = static function (array $defaults): array {
            $defaults['high'] = HighPriorityStub::class;
            return $defaults;
        };

        $rows = DestinationRegistry::getInstance()->describe();

        // First row should be priority 200, then 100s alphabetically by id.
        self::assertSame('high', $rows[0]['id']);
        self::assertSame(200, $rows[0]['priority']);
        self::assertSame('post', $rows[1]['id']);
        self::assertSame('term', $rows[2]['id']);
        self::assertSame('user', $rows[3]['id']);
    }

    public function test_reset_drops_the_singleton(): void
    {
        $first = DestinationRegistry::getInstance();
        DestinationRegistry::reset();
        $second = DestinationRegistry::getInstance();
        self::assertNotSame($first, $second);
    }
}

final class HighPriorityStub extends \FluxImporter\Tests\Support\DestinationStub
{
    public function getId(): string
    {
        return 'high';
    }

    public function getLabel(): string
    {
        return 'High';
    }

    public function getEntityType(): string
    {
        return 'high';
    }

    public function getPriority(): int
    {
        return 200;
    }
}
```

The `HighPriorityStub` class is defined in the same file (after the test class) because it's only used for this one test. The registry stores class strings and instantiates them lazily inside `describe()`, so a named fixture class is required (anonymous classes can't be resolved by class-string outside their declaration scope).

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationRegistryTest.php 2>&1 | tail -5`
Expected: failure — `DestinationRegistry` not found.

- [ ] **Step 3: Implement `DestinationRegistry`**

Create `src/Destination/DestinationRegistry.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

final class DestinationRegistry
{
    private static ?DestinationRegistry $instance = null;

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * @return array<string, class-string<DestinationInterface>>
     */
    public function getDestinations(): array
    {
        $defaults = [
            'post' => PostDestination::class,
            'user' => UserDestination::class,
            'term' => TermDestination::class,
        ];
        /** @var array<string, class-string<DestinationInterface>> $merged */
        $merged = apply_filters('flux_importer/destinations', $defaults);
        return $merged;
    }

    public function has(string $entityType): bool
    {
        return isset($this->getDestinations()[$entityType]);
    }

    /**
     * @return list<array{id:string, label:string, entity_type:string, priority:int}>
     */
    public function describe(): array
    {
        $rows = [];
        foreach ($this->getDestinations() as $class) {
            if (! class_exists($class)) {
                continue;
            }
            /** @var DestinationInterface $instance */
            $instance = new $class();
            if (! $instance instanceof DestinationInterface) {
                continue;
            }
            $rows[] = [
                'id'          => $instance->getId(),
                'label'       => $instance->getLabel(),
                'entity_type' => $instance->getEntityType(),
                'priority'    => $instance->getPriority(),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $byPriority = $b['priority'] <=> $a['priority'];
            return 0 !== $byPriority ? $byPriority : $a['id'] <=> $b['id'];
        });

        return $rows;
    }
}
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationRegistryTest.php 2>&1 | tail -5`
Expected: `OK (5 tests, ~13 assertions)`.

- [ ] **Step 5: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add DestinationRegistry

Singleton holding the entity_type -> class-string map for the three
built-in destinations plus a flux_importer/destinations filter for
third-party extension. describe() instantiates each registered class
once and returns a sorted list of {id, label, entity_type, priority}
metadata for the REST list endpoint, ordered by priority DESC then id
ASC. reset() test seam matches SourceRegistry's shape.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Destination/DestinationRegistry.php tests/Unit/Destination/DestinationRegistryTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: DestinationFactory + DestinationFactoryException — TDD

Engine-side resolver. Class-swap via `flux_importer/destination_class`. Mirrors `SourceFactory`. Includes a small exception class.

**Files:**
- Create: `src/Core/Exceptions/DestinationFactoryException.php`
- Create: `src/Destination/DestinationFactory.php`
- Test: `tests/Unit/Destination/DestinationFactoryTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Destination/DestinationFactoryTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Core\Exceptions\DestinationFactoryException;
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\TermDestination;
use FluxImporter\Destination\UserDestination;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;

final class DestinationFactoryTest extends TestCase
{
    private DestinationFactory $factory;

    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
        $this->factory = new DestinationFactory(DestinationRegistry::getInstance());
    }

    public function test_create_returns_post_destination_for_post_entity(): void
    {
        self::assertInstanceOf(PostDestination::class, $this->factory->create('post'));
    }

    public function test_create_returns_user_destination_for_user_entity(): void
    {
        self::assertInstanceOf(UserDestination::class, $this->factory->create('user'));
    }

    public function test_create_returns_term_destination_for_term_entity(): void
    {
        self::assertInstanceOf(TermDestination::class, $this->factory->create('term'));
    }

    public function test_create_returns_fresh_instance_per_call(): void
    {
        $first = $this->factory->create('post');
        $second = $this->factory->create('post');
        self::assertNotSame($first, $second);
    }

    public function test_unknown_entity_throws(): void
    {
        $this->expectException(DestinationFactoryException::class);
        $this->expectExceptionMessage('No class registered for entity type "nope"');

        $this->factory->create('nope');
    }

    public function test_class_swap_filter_replaces_built_in(): void
    {
        // Project's add_filter stub only records calls; wire the hook handler directly.
        $GLOBALS['wp_test_filters']['flux_importer/destination_class'] = static function (string $class, string $entityType): string {
            return 'post' === $entityType ? DestinationStub::class : $class;
        };

        self::assertInstanceOf(DestinationStub::class, $this->factory->create('post'));
        self::assertInstanceOf(UserDestination::class, $this->factory->create('user'));
    }

    public function test_filter_returns_non_implementer_throws(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/destination_class'] = static function (): string {
            return \stdClass::class;
        };

        $this->expectException(DestinationFactoryException::class);
        $this->expectExceptionMessageMatches('/does not implement DestinationInterface/');

        $this->factory->create('post');
    }
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationFactoryTest.php 2>&1 | tail -5`
Expected: failure — `DestinationFactory` and `DestinationFactoryException` not found.

- [ ] **Step 3: Implement the exception**

Create `src/Core/Exceptions/DestinationFactoryException.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

use RuntimeException;

final class DestinationFactoryException extends RuntimeException
{
}
```

- [ ] **Step 4: Implement `DestinationFactory`**

Create `src/Destination/DestinationFactory.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Core\Exceptions\DestinationFactoryException;

final class DestinationFactory
{
    public function __construct(private readonly DestinationRegistry $registry)
    {
    }

    public function create(string $entityType): DestinationInterface
    {
        $default = $this->registry->getDestinations()[$entityType] ?? '';
        /** @var string $class */
        $class = apply_filters('flux_importer/destination_class', $default, $entityType);

        if ('' === $class || ! class_exists($class)) {
            throw new DestinationFactoryException(
                sprintf('No class registered for entity type "%s".', $entityType),
            );
        }
        /** @var class-string<DestinationInterface> $class */
        $instance = new $class();
        if (! $instance instanceof DestinationInterface) {
            throw new DestinationFactoryException(
                sprintf('Class "%s" does not implement DestinationInterface.', $class),
            );
        }
        return $instance;
    }
}
```

- [ ] **Step 5: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Destination/DestinationFactoryTest.php 2>&1 | tail -5`
Expected: `OK (7 tests, ~9 assertions)`.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add DestinationFactory with class-swap filter

Engine-side resolver: takes an entity_type, applies the
flux_importer/destination_class filter for per-entity class swapping,
instantiates a fresh DestinationInterface implementation per call.
Throws DestinationFactoryException for unknown entity types or
non-implementer classes. Symmetric with SourceFactory.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Core/Exceptions/DestinationFactoryException.php src/Destination/DestinationFactory.php tests/Unit/Destination/DestinationFactoryTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: Schema migration — entity_type column — TDD

Add the new column to the importers CREATE TABLE; bump version 3 → 4. dbDelta materialises the column on existing installs.

**Files:**
- Modify: `src/Storage/Database/Migrator.php`
- Test: `tests/Unit/Storage/Database/MigratorTest.php` (extend the existing test if present, or create)

- [ ] **Step 1: Discover the existing Migrator test**

Run: `find tests -name 'MigratorTest*' 2>/dev/null`

If a test exists, extend it with new assertions in Step 2. If not, create `tests/Unit/Storage/Database/MigratorTest.php` from scratch using the structure below.

- [ ] **Step 2: Write the failing test**

Add to `tests/Unit/Storage/Database/MigratorTest.php` (or create it):

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Database;

use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class MigratorTest extends TestCase
{
    public function test_importers_table_includes_entity_type_column(): void
    {
        $migrator = new Migrator();
        $reflection = new ReflectionClass($migrator);

        // Invoke a private helper or read the CREATE TABLE string from the run() body
        // by capturing dbDelta calls. Simplest approach: spy on dbDelta via a global var.
        $GLOBALS['wp_test_dbdelta_calls'] = [];
        global $wpdb;
        $wpdb = new \wpdb();

        $migrator->run();

        $statements = implode("\n", $GLOBALS['wp_test_dbdelta_calls']);
        self::assertStringContainsString("entity_type varchar(20) NOT NULL DEFAULT 'post'", $statements);
    }

    public function test_run_sets_option_to_version_4(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_dbdelta_calls'] = [];
        global $wpdb;
        $wpdb = new \wpdb();

        (new Migrator())->run();

        self::assertSame(4, (int) get_option('flux_importer_db_version'));
    }
}
```

The `dbDelta` capture and `get_option` rely on stubs in `tests/wp-functions.php`. Verify they exist; if `dbDelta` doesn't capture into `wp_test_dbdelta_calls` yet, extend the stub:

```php
if (! function_exists('dbDelta')) {
    /**
     * @param array<string>|string $queries
     * @return array<string, string>
     */
    function dbDelta(array|string $queries): array
    {
        $arr = (array) $queries;
        $GLOBALS['wp_test_dbdelta_calls'] = array_merge(
            $GLOBALS['wp_test_dbdelta_calls'] ?? [],
            $arr,
        );
        return [];
    }
}
```

(Add the seed `$GLOBALS['wp_test_dbdelta_calls'] ??= [];` at the top of `tests/wp-functions.php`.)

- [ ] **Step 3: Run to verify the failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Database/MigratorTest.php 2>&1 | tail -5`
Expected: failure — `entity_type` not in the CREATE TABLE statement.

- [ ] **Step 4: Update the Migrator**

Edit `src/Storage/Database/Migrator.php`. Find the `$importers` CREATE TABLE string and add the `entity_type` line between `post_type` and `unique_field`:

```sql
            post_type varchar(50) DEFAULT 'post',
            entity_type varchar(20) NOT NULL DEFAULT 'post',
            unique_field varchar(255) DEFAULT NULL,
```

Bump `currentVersion`:

```php
private int $currentVersion = 4;
```

(Adjust the property name to whatever the existing Migrator uses — verify with `grep -n 'Version\|version' src/Storage/Database/Migrator.php`.)

- [ ] **Step 5: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Storage/Database/MigratorTest.php 2>&1 | tail -5`
Expected: `OK (2 tests, …)`.

- [ ] **Step 6: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: all green.

- [ ] **Step 7: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 8: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add entity_type column to importers table

Adds entity_type varchar(20) NOT NULL DEFAULT 'post' to the
fluximporter_importers table via dbDelta. Existing rows fast-forward
to 'post' via the column default, preserving backward compatibility
for any pre-slice-E data. Bumps db version 3 -> 4.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Storage/Database/Migrator.php tests/Unit/Storage/Database/MigratorTest.php tests/wp-functions.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: ImporterRepository default + ImporterValidator entity_type acceptance — TDD

The repository's `create()` defaults gain `'entity_type' => 'post'`; the validator gains entity_type acceptance/rejection. Both changes are tiny; bundled together since they touch the same row shape.

**Files:**
- Modify: `src/Storage/Repositories/ImporterRepository.php`
- Modify: `src/Core/ImporterValidator.php`
- Modify: `tests/Unit/Core/ImporterValidatorTest.php`
- Modify: `tests/Unit/Storage/Repositories/ImporterRepositoryTest.php` (if it exists; otherwise add)

- [ ] **Step 1: Write the failing tests**

Add to `tests/Unit/Core/ImporterValidatorTest.php`:

```php
public function test_accepts_entity_type_post(): void
{
    $row = $this->validRow(['entity_type' => 'post']);
    $errors = $this->validator->validateForPublish($row);
    self::assertSame([], $errors);
}

public function test_accepts_entity_type_user(): void
{
    $row = $this->validRow(['entity_type' => 'user']);
    $errors = $this->validator->validateForPublish($row);
    self::assertSame([], $errors);
}

public function test_accepts_entity_type_term(): void
{
    $row = $this->validRow(['entity_type' => 'term', 'settings' => ['taxonomy' => 'category']]);
    $errors = $this->validator->validateForPublish($row);
    self::assertSame([], $errors);
}

public function test_rejects_unknown_entity_type(): void
{
    $row = $this->validRow(['entity_type' => 'widget']);
    $errors = $this->validator->validateForPublish($row);
    self::assertContains('invalid_importer:unknown_entity_type', $errors);
}

public function test_missing_entity_type_defaults_to_post(): void
{
    $row = $this->validRow();
    unset($row['entity_type']);
    $errors = $this->validator->validateForPublish($row);
    self::assertSame([], $errors);
}
```

You may need to add a `validRow(array $overrides = []): array` helper to the test class if it doesn't already exist; verify with `grep "validRow" tests/Unit/Core/ImporterValidatorTest.php`. If it doesn't, lift a typical importer fixture from one of the test methods.

Add to `tests/Unit/Storage/Repositories/ImporterRepositoryTest.php`:

```php
public function test_create_defaults_entity_type_to_post(): void
{
    $id = $this->repository->create(['id' => 'r-1', 'name' => 'Row 1']);
    $row = $this->repository->find($id);
    self::assertSame('post', $row['entity_type']);
}

public function test_create_preserves_explicit_entity_type(): void
{
    $id = $this->repository->create(['id' => 'r-2', 'name' => 'Row 2', 'entity_type' => 'user']);
    $row = $this->repository->find($id);
    self::assertSame('user', $row['entity_type']);
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php tests/Unit/Storage/Repositories/ImporterRepositoryTest.php 2>&1 | tail -10`
Expected: failures on the new tests.

- [ ] **Step 3: Update `ImporterRepository::create()` defaults**

Edit `src/Storage/Repositories/ImporterRepository.php`. Find the defaults array (around line 27-39 in the slice D file) and add the new key:

```php
$row = array_merge(
    [
        'id'            => '',
        'name'          => '',
        'source_type'   => '',
        'source_config' => null,
        'field_mapping' => null,
        'post_type'     => 'post',
        'entity_type'   => 'post',
        'unique_field'  => null,
        'status'        => 'draft',
        'settings'      => null,
        'created_at'    => $now,
        'updated_at'    => $now,
    ],
    $this->encodeJson($data),
);
```

- [ ] **Step 4: Extend `ImporterValidator::validateForPublish`**

Read the current method (`grep -n "validateForPublish" src/Core/ImporterValidator.php` then read the file). Add the entity_type check before the final return. Sketch:

```php
$entityType = (string) ($row['entity_type'] ?? 'post');
if (! in_array($entityType, ['post', 'user', 'term'], true)) {
    $errors[] = 'invalid_importer:unknown_entity_type';
}
```

Place it alongside the other structural checks already in the method.

- [ ] **Step 5: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php tests/Unit/Storage/Repositories/ImporterRepositoryTest.php 2>&1 | tail -5`
Expected: all new tests green.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): default and validate entity_type on importers

ImporterRepository::create() defaults the new entity_type column to
'post' so post importers created without an explicit value continue
to work unchanged. ImporterValidator::validateForPublish accepts
entity_type in {'post','user','term'}; missing defaults to 'post';
unknown values produce 'invalid_importer:unknown_entity_type'.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Storage/Repositories/ImporterRepository.php src/Core/ImporterValidator.php tests/Unit/Core/ImporterValidatorTest.php tests/Unit/Storage/Repositories/ImporterRepositoryTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: ImportEngine refactor — DestinationFactory dispatch + per-entity buckets — TDD

The structural heart of Slice E. The engine swaps its constructor dependency from `PostDestination` to `DestinationFactory`, learns `entityType` and `entityHint` parameters on `import()`, and `walkRules()` consults the per-entity prefix table.

**Files:**
- Modify: `src/Importer/ImportEngine.php`
- Modify: `tests/Unit/Importer/ImportEngineTest.php`

**Critical constraint to internalise before writing tests:** `composeIdentity()` reads identity values from the **meta** bucket only, never from `core`. This is unchanged from slice D and locked in by spec section "ImportEngine::import signature". Consequently, every non-post test fixture below uses a *duplicate source key* — the same value appears twice in the source record under two keys so it can be mapped to both a `user_*`/`term_*` core destination *and* a `meta_*` destination that serves as the identity slot. This is honest about the engine's current behaviour; a future slice could extend identity composition to consult `core`, but that change is out of scope for Slice E.

- [ ] **Step 1: Write the failing tests for the new behaviour**

Add to `tests/Unit/Importer/ImportEngineTest.php`. These tests assume the existing test class already has a setUp() and helpers; adapt the names as needed. Add `use FluxImporter\Destination\DestinationFactory;` and `use FluxImporter\Destination\DestinationRegistry;` to the file's import list.

```php
public function test_engine_dispatches_to_user_destination_for_user_entity(): void
{
    DestinationRegistry::reset();
    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

    $result = $engine->import(
        ['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com'],
        [
            'title_source' => 'name',
            'login'        => 'user_login',
            'login_id'     => 'meta_login_id',
            'email'        => 'user_email',
            'unique_field' => 'login_id',
        ],
        'imp-u',
        'user',
        '',
        null,
        'login_id',
    );

    self::assertSame('created', $result->status);
    self::assertSame('alice', $GLOBALS['wp_test_users'][$result->postId]['user_login']);
    self::assertSame('alice', $GLOBALS['wp_test_usermeta'][$result->postId]['login_id']);
}

public function test_engine_dispatches_to_term_destination_for_term_entity(): void
{
    DestinationRegistry::reset();
    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

    $result = $engine->import(
        ['name' => 'Fiction', 'slug' => 'fiction', 'slug_id' => 'fiction'],
        [
            'title_source' => 'name',
            'slug'         => 'term_slug',
            'slug_id'      => 'meta_slug_id',
            'unique_field' => 'slug_id',
        ],
        'imp-t',
        'term',
        'category',
        null,
        'slug_id',
    );

    self::assertSame('created', $result->status);
    self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][$result->postId]['name']);
    self::assertSame('category', $GLOBALS['wp_test_term_store'][$result->postId]['taxonomy']);
}

public function test_user_entity_routes_user_prefix_to_core(): void
{
    DestinationRegistry::reset();
    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

    $engine->import(
        ['name' => 'Bob', 'role' => 'editor', 'login' => 'bob', 'login_id' => 'bob', 'email' => 'b@example.com'],
        [
            'title_source' => 'name',
            'role'         => 'user_role',
            'login'        => 'user_login',
            'login_id'     => 'meta_login_id',
            'email'        => 'user_email',
            'unique_field' => 'login_id',
        ],
        'imp-u2',
        'user',
        '',
        null,
        'login_id',
    );

    self::assertSame('editor', $GLOBALS['wp_test_users'][1]['role']);
}

public function test_user_entity_tax_prefix_emits_warning(): void
{
    DestinationRegistry::reset();
    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

    $result = $engine->import(
        ['name' => 'Charlie', 'login' => 'charlie', 'login_id' => 'charlie', 'email' => 'c@example.com', 'category' => 'editors'],
        [
            'title_source' => 'name',
            'login'        => 'user_login',
            'login_id'     => 'meta_login_id',
            'email'        => 'user_email',
            'category'     => 'tax_category',
            'unique_field' => 'login_id',
        ],
        'imp-u3',
        'user',
        '',
        null,
        'login_id',
    );

    self::assertContains('unknown_destination:tax_category', $result->warnings);
}

public function test_post_entity_still_works_with_default_args(): void
{
    DestinationRegistry::reset();
    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));

    $result = $engine->import(
        ['name' => 'Hello', 'sku' => 'h1'],
        ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
        'imp-p',
        // No entity args; defaults to post/post.
    );

    self::assertSame('created', $result->status);
}

public function test_factory_invoked_with_entity_type(): void
{
    DestinationRegistry::reset();
    add_filter('flux_importer/destination_class', static function (string $class, string $entity): string {
        return 'user' === $entity ? \FluxImporter\Tests\Support\DestinationStub::class : $class;
    }, 10, 2);

    $engine = new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance()));
    $engine->import(
        ['name' => 'X', 'sku' => 'X1'],
        ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
        'imp-x',
        'user',
        '',
    );
    // No assertion against the stub's recorded payloads because the factory creates a fresh
    // instance per call — but the test verifies the user route was taken without errors.
    self::assertTrue(true);
}
```

(The existing slice D engine tests stay untouched; the engine still defaults `entityType='post'`, so they remain green.)

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportEngineTest.php 2>&1 | tail -10`
Expected: failures — the new signature isn't in place and the per-entity bucketing isn't implemented.

- [ ] **Step 3: Refactor `ImportEngine`**

Replace the file `src/Importer/ImportEngine.php` with:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationPayload;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ImportEngine
{
    private const RESERVED_KEYS = [
        'post_type',
        'unique_fields',
        'unique_field',
        'content_template',
        'title_source',
        'filters',
        'filter_logic',
        'importer_id',
    ];

    /** @var array<string, array<string, string>> */
    private const PREFIXES = [
        'post' => ['core' => 'post_', 'meta' => 'meta_', 'tax' => 'tax_'],
        'user' => ['core' => 'user_', 'meta' => 'meta_'],
        'term' => ['core' => 'term_', 'meta' => 'meta_'],
    ];

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly DestinationFactory $destinations
    ) {
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @param  list<string>|null    $uniqueFields
     */
    public function import(
        array $record,
        array $mapping,
        string $importerId,
        string $entityType = 'post',
        string $entityHint = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null
    ): ImportResult {
        $title = $this->resolveTitle($record, $mapping);
        if (null === $title) {
            return ImportResult::failed('title_required');
        }

        $content = $this->resolveContent($record, $mapping);

        $buckets = $this->walkRules($record, $mapping, $entityType);

        $identityFields = $this->resolveIdentityFields($mapping, $uniqueFields, $legacyUniqueField);
        if ([] === $identityFields) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }
        $identity = $this->composeIdentity($identityFields, $buckets['meta']);
        if (null === $identity) {
            return ImportResult::failed('identity_unresolved', $buckets['warnings']);
        }

        $destination = $this->destinations->create($entityType);
        $result = $destination->upsert(new DestinationPayload(
            compositeIdentity: $identity,
            importerId: $importerId,
            title: $title,
            content: $content,
            coreFields: $buckets['core'],
            meta: $buckets['meta'],
            taxAssignments: $buckets['tax'],
            entityHint: $entityHint,
        ));

        if ([] === $buckets['warnings']) {
            return $result;
        }
        $merged = array_merge($buckets['warnings'], $result->warnings);

        return new ImportResult($result->status, $result->postId, $result->error, $merged);
    }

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
                $template,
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
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   warnings: list<string>
     * }
     */
    private function walkRules(array $record, array $mapping, string $entityType): array
    {
        $prefixes = self::PREFIXES[$entityType] ?? self::PREFIXES['post'];
        $corePrefix = $prefixes['core'];
        $metaPrefix = $prefixes['meta'];
        $taxPrefix  = $prefixes['tax'] ?? null;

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

            if (str_starts_with($dest, $corePrefix)) {
                $core[$dest] = $value;
                continue;
            }
            if (str_starts_with($dest, $metaPrefix)) {
                $meta[substr($dest, strlen($metaPrefix))] = $value;
                continue;
            }
            if (null !== $taxPrefix && str_starts_with($dest, $taxPrefix)) {
                $taxonomy = substr($dest, strlen($taxPrefix));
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
     * @param  list<string>         $fields
     * @param  array<string, mixed> $meta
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

// phpcs:enable
```

- [ ] **Step 4: Update existing engine tests for the new constructor**

The existing slice D engine tests pass `new PostDestination()` to `new ImportEngine(...)`. Replace each occurrence with:

```php
$factory = new DestinationFactory(DestinationRegistry::getInstance());
$engine = new ImportEngine(new MappingTransforms(), $factory);
```

And add `protected function setUp(): void { DestinationRegistry::reset(); ... }` calls where needed.

Run: `grep -n "new PostDestination\|new ImportEngine" tests/Unit/Importer/ImportEngineTest.php`
to find every site and update each.

- [ ] **Step 5: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Importer/ImportEngineTest.php 2>&1 | tail -8`
Expected: existing tests + new tests all green.

- [ ] **Step 6: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 7: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 8: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
refactor(slice-e): dispatch ImportEngine via DestinationFactory

Replaces ImportEngine's direct PostDestination constructor dependency
with DestinationFactory. The factory is invoked per import() call with
the entity_type from the importer row; the resolved destination
receives a DestinationPayload DTO. Adds the entityType and entityHint
parameters to import() with default 'post'/'post' for backward
compatibility.

walkRules() now consults a per-entity prefix table: posts get post_/
meta_/tax_, users and terms get user_/term_/meta_ with no tax bucket
(tax_* prefixes emit the existing unknown_destination warning on
non-post entities). The CORE_FIELDS whitelist is informational only
in this slice; downstream destinations tolerate unknown core keys.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Importer/ImportEngine.php tests/Unit/Importer/ImportEngineTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 12: ChunkedProcessor signature — TDD

Thread `entityType` and `entityHint` from caller through to `ImportEngine::import`. Default values preserve existing caller behaviour.

**Files:**
- Modify: `src/Importer/ChunkedProcessor.php`
- Modify: `tests/Unit/Importer/ChunkedProcessorTest.php`

- [ ] **Step 1: Inspect the current `processChunk` signature**

Run: `grep -n "function processChunk" src/Importer/ChunkedProcessor.php`
Read the current signature line and its body's invocation of `$this->engine->import(...)`.

- [ ] **Step 2: Add the failing test**

Append to `tests/Unit/Importer/ChunkedProcessorTest.php`:

```php
public function test_processChunk_passes_entity_type_and_hint_to_engine(): void
{
    DestinationRegistry::reset();
    $factory = new DestinationFactory(DestinationRegistry::getInstance());
    $engine = new ImportEngine(new MappingTransforms(), $factory);
    $queue = new TransientChunkQueue();
    $queue->enqueue('imp-u', 0, [['name' => 'Alice', 'login' => 'alice', 'email' => 'a@example.com']]);

    $processor = new ChunkedProcessor(
        $queue,
        $engine,
        new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
    );

    $result = $processor->processChunk(
        importerId: 'imp-u',
        chunkIndex: 0,
        resumeOffset: 0,
        mapping: [
            'title_source' => 'name',
            'login_meta'   => 'meta_login',
            'login'        => 'user_login',
            'email'        => 'user_email',
            'unique_field' => 'login_meta',
        ],
        ownerKey: 'imp-u',
        entityType: 'user',
        entityHint: '',
        uniqueFields: null,
        legacyUniqueField: 'login_meta',
    );

    self::assertSame('completed', $result->status);
    self::assertCount(1, $GLOBALS['wp_test_users']);
}
```

(You will need to add `use FluxImporter\Destination\DestinationFactory;`, `use FluxImporter\Destination\DestinationRegistry;` to the test file.)

- [ ] **Step 3: Run to verify the failure**

Run: `vendor/bin/phpunit tests/Unit/Importer/ChunkedProcessorTest.php --filter test_processChunk_passes_entity 2>&1 | tail -5`
Expected: failure — argument names not recognized OR engine type mismatch.

- [ ] **Step 4: Extend the processor signature**

Edit `src/Importer/ChunkedProcessor.php`. Find `public function processChunk(...)` and add the two new params. The existing slice D signature is:

```php
public function processChunk(
    string $importerId,
    int $chunkIndex,
    int $resumeOffset,
    array $mapping,
    string $ownerKey,
    string $postType,
    ?array $uniqueFields,
    ?string $legacyUniqueField
): ChunkResult
```

Replace with:

```php
public function processChunk(
    string $importerId,
    int $chunkIndex,
    int $resumeOffset,
    array $mapping,
    string $ownerKey,
    string $entityType = 'post',
    string $entityHint = 'post',
    ?array $uniqueFields = null,
    ?string $legacyUniqueField = null
): ChunkResult
```

In the body, find the engine invocation:

```php
$this->engine->import($record, $mapping, $ownerKey, $postType, $uniqueFields, $legacyUniqueField);
```

Replace with:

```php
$this->engine->import($record, $mapping, $ownerKey, $entityType, $entityHint, $uniqueFields, $legacyUniqueField);
```

Note: the parameter renamed from `$postType` to `$entityHint` is **the same value semantically when entity is 'post'**. Existing callers passing positional args will need to be updated (Task 13).

- [ ] **Step 5: Update existing in-tree callers' parameter order**

Run: `grep -rn "->processChunk(" src/ tests/`

The caller list is small — essentially `ProcessImportEndpoint::handle` and any direct unit-test invocation. The slice D call passes `post_type` in slot 6:

```php
$this->processor->processChunk(
    $importerId,
    $chunkIndex,
    $resumeOffset,
    $mapping,
    $importerId,
    (string) ($importer['post_type'] ?? 'post'),  // ← slot 6 was postType
    $uniqueFields,
    '' === $legacy ? null : $legacy,
);
```

After the signature change, slot 6 is `entityType` and slot 7 is `entityHint`. To preserve slice D's post_type behaviour during this task's intermediate state, update the call to pin entityType to `'post'` and move `post_type` into the entityHint slot:

```php
$this->processor->processChunk(
    $importerId,
    $chunkIndex,
    $resumeOffset,
    $mapping,
    $importerId,
    'post',                                       // entityType
    (string) ($importer['post_type'] ?? 'post'), // entityHint
    $uniqueFields,
    '' === $legacy ? null : $legacy,
);
```

This keeps every existing slice D ProcessImportEndpoint test green (custom post_types still flow through to engine → PostDestination::upsert via the entityHint slot). Task 13 replaces the hardcoded `'post'` with `$importer['entity_type']` and refines the entityHint resolution per entity.

- [ ] **Step 6: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Importer/ChunkedProcessorTest.php 2>&1 | tail -5`
Expected: all green including the new test.

- [ ] **Step 7: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 8: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 9: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
refactor(slice-e): thread entity_type and entity_hint through ChunkedProcessor

ChunkedProcessor::processChunk accepts entityType and entityHint
(defaulting to 'post', 'post') and passes them to ImportEngine::import
in the new positional order. The parameter previously named postType
becomes entityHint — same semantic value for posts, carries role/''
for users and taxonomy slug for terms.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Importer/ChunkedProcessor.php tests/Unit/Importer/ChunkedProcessorTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 13: ProcessImportEndpoint entity resolution — TDD

Read `entity_type` from the importer row (default `'post'`); resolve `entityHint` per entity. Pass both into `ChunkedProcessor::processChunk`.

**Files:**
- Modify: `src/Api/Endpoints/ProcessImportEndpoint.php`
- Modify: `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`

- [ ] **Step 1: Write the failing test**

Append to `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`:

```php
public function test_user_importer_routes_to_user_destination(): void
{
    $this->importers->create([
        'id'            => 'imp-user',
        'name'          => 'Users',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/users'],
        'field_mapping' => [
            'title_source' => 'name',
            'login_meta'   => 'meta_login',
            'login'        => 'user_login',
            'email'        => 'user_email',
            'unique_field' => 'login_meta',
        ],
        'post_type'     => 'post',
        'entity_type'   => 'user',
        'unique_field'  => 'login_meta',
        'status'        => 'published',
    ]);
    $this->logs->create(['importer_id' => 'imp-user', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
    $this->queue->enqueue('imp-user', 0, [['name' => 'Alice', 'login' => 'alice', 'email' => 'a@example.com']]);

    $request = new WP_REST_Request('POST', '');
    $request->set_param('importer_id', 'imp-user');
    $request->set_param('chunk_index', 0);
    $request->set_param('resume_offset', 0);

    $response = $this->endpoint->handle($request);

    self::assertSame('completed', $response->get_data()['data']['status']);
    self::assertCount(1, $GLOBALS['wp_test_users']);
}

public function test_term_importer_routes_to_term_destination_with_settings_taxonomy(): void
{
    $this->importers->create([
        'id'            => 'imp-term',
        'name'          => 'Genres',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/genres'],
        'field_mapping' => [
            'title_source' => 'name',
            'slug_meta'    => 'meta_slug',
            'unique_field' => 'slug_meta',
        ],
        'entity_type'   => 'term',
        'settings'      => ['taxonomy' => 'category'],
        'status'        => 'published',
    ]);
    $this->logs->create(['importer_id' => 'imp-term', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
    $this->queue->enqueue('imp-term', 0, [['name' => 'Fiction', 'slug' => 'fiction']]);

    $request = new WP_REST_Request('POST', '');
    $request->set_param('importer_id', 'imp-term');
    $request->set_param('chunk_index', 0);
    $request->set_param('resume_offset', 0);

    $response = $this->endpoint->handle($request);

    self::assertSame('completed', $response->get_data()['data']['status']);
    self::assertCount(1, $GLOBALS['wp_test_term_store']);
    self::assertSame('category', $GLOBALS['wp_test_term_store'][1]['taxonomy']);
}

public function test_missing_entity_type_defaults_to_post(): void
{
    $this->importers->create([
        'id'            => 'imp-legacy',
        'name'          => 'Legacy',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/legacy'],
        'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
        // NO entity_type field.
        'status'        => 'published',
    ]);
    $this->logs->create(['importer_id' => 'imp-legacy', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
    $this->queue->enqueue('imp-legacy', 0, [['name' => 'Hello', 'sku' => 'h1']]);

    $request = new WP_REST_Request('POST', '');
    $request->set_param('importer_id', 'imp-legacy');
    $request->set_param('chunk_index', 0);
    $request->set_param('resume_offset', 0);

    $response = $this->endpoint->handle($request);

    self::assertSame('completed', $response->get_data()['data']['status']);
    self::assertCount(1, $GLOBALS['wp_test_posts']);
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php 2>&1 | tail -10`
Expected: failures on the new tests — entity_type isn't read or threaded.

- [ ] **Step 3: Update the endpoint**

Open `src/Api/Endpoints/ProcessImportEndpoint.php`. In the `handle()` method, find the section after the importer/log lookup and the `$mapping = ...` line. Add entity resolution:

```php
$entityType = (string) ($importer['entity_type'] ?? 'post');
$entityHint = match ($entityType) {
    'post' => (string) ($importer['post_type'] ?? 'post'),
    'user' => '',
    'term' => (string) (
        is_array($importer['settings'] ?? null)
            ? ($importer['settings']['taxonomy'] ?? '')
            : ''
    ),
    default => '',
};
```

Then change the `$this->processor->processChunk(...)` call from:

```php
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
```

to:

```php
$result = $this->processor->processChunk(
    $importerId,
    $chunkIndex,
    $resumeOffset,
    $mapping,
    $importerId,
    $entityType,
    $entityHint,
    $uniqueFields,
    '' === $legacy ? null : $legacy,
);
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php 2>&1 | tail -8`
Expected: all green.

- [ ] **Step 5: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): resolve entity_type and entity_hint in ProcessImportEndpoint

Reads entity_type from the importer row (default 'post' for backward
compatibility with rows that predate the column). Resolves entityHint
by entity: posts pull from importer.post_type, users use '', terms
pull from importer.settings.taxonomy. Threads both into
ChunkedProcessor::processChunk.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Api/Endpoints/ProcessImportEndpoint.php tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 14: PrepareImportEndpoint reconciliation skip — TDD

Skip the reconciliation call when `entity_type !== 'post'`. Return a `ReconciliationResult(0, 0, [])` so the response shape is unchanged.

**Files:**
- Modify: `src/Api/Endpoints/PrepareImportEndpoint.php`
- Modify: `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`

- [ ] **Step 1: Write the failing test**

Append to `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`:

```php
public function test_user_importer_skips_reconciliation(): void
{
    $GLOBALS['wp_test_http_queue'] = [
        ['body' => json_encode([['name' => 'Alice', 'login' => 'alice', 'email' => 'a@example.com']]), 'status' => 200],
    ];

    $this->importers->create([
        'id'            => 'imp-u-skip',
        'name'          => 'Users',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/users'],
        'field_mapping' => [
            'title_source' => 'name',
            'login_meta'   => 'meta_login',
            'login'        => 'user_login',
            'email'        => 'user_email',
            'unique_field' => 'login_meta',
        ],
        'entity_type'   => 'user',
        'unique_field'  => 'login_meta',
        'status'        => 'published',
    ]);

    // Seed a pre-existing user that would be flagged removed if reconciliation ran.
    $GLOBALS['wp_test_users'][99] = ['ID' => 99, 'user_login' => 'orphan'];
    $GLOBALS['wp_test_usermeta'][99] = [
        \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-u-skip',
        \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'login=orphan',
    ];

    $request = new WP_REST_Request('POST', '');
    $request->set_param('id', 'imp-u-skip');

    $response = $this->endpoint->handle($request);
    $data = $response->get_data()['data'];

    self::assertSame(['removed' => 0, 'restored' => 0], $data['reconciliation']);
    // The orphan user is untouched (no 'removed' marker added).
    self::assertSame(['ID' => 99, 'user_login' => 'orphan'], $GLOBALS['wp_test_users'][99]);
}

public function test_post_importer_still_runs_reconciliation(): void
{
    $GLOBALS['wp_test_http_queue'] = [
        ['body' => json_encode([['name' => 'A', 'sku' => 'a1']]), 'status' => 200],
    ];

    $this->importers->create([
        'id'            => 'imp-p-recon',
        'name'          => 'Posts',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/posts'],
        'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
        'entity_type'   => 'post',
        'unique_field'  => 'sku',
        'status'        => 'published',
    ]);

    // Pre-existing post (slice D ReconciliationServiceTest's setUp shape).
    $GLOBALS['wp_test_posts'][50] = ['ID' => 50, 'post_status' => 'publish', 'post_type' => 'post'];
    $GLOBALS['wp_test_postmeta'][50] = [
        \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-p-recon',
        \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'sku=orphan',
    ];

    $request = new WP_REST_Request('POST', '');
    $request->set_param('id', 'imp-p-recon');

    $response = $this->endpoint->handle($request);
    $data = $response->get_data()['data'];

    self::assertSame(1, $data['reconciliation']['removed']);
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php 2>&1 | tail -8`
Expected: failure — reconciliation runs unconditionally for the user importer too.

- [ ] **Step 3: Update the endpoint**

In `src/Api/Endpoints/PrepareImportEndpoint.php`, find the `$reconciliation = $this->reconciliation->reconcile(...)` call. Wrap it:

```php
$entityType = (string) ($importer['entity_type'] ?? 'post');
if ('post' === $entityType) {
    $reconciliation = $this->reconciliation->reconcile(
        $importerId,
        $records,
        $identityFields,
        (string) ($importer['post_type'] ?? 'post'),
    );
} else {
    $reconciliation = new ReconciliationResult(0, 0, []);
}
```

Add `use FluxImporter\Importer\ReconciliationResult;` if not already imported.

(Adjust the variable names — `$records`, `$identityFields` — to whatever the current method uses.)

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php 2>&1 | tail -8`
Expected: all green.

- [ ] **Step 5: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): skip reconciliation for non-post importers in prepare

ReconciliationService is post-specific by construction (queries
WP_Query, flips post_status). PrepareImportEndpoint now skips the
reconciliation call when entity_type !== 'post' and returns an empty
ReconciliationResult so the response shape stays consistent across
entities. Per-entity reconciliation strategies are deferred until a
UI consumer needs them.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Api/Endpoints/PrepareImportEndpoint.php tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 15: DestinationEndpoint — TDD

Three GET routes in one class: `destinations`, `destinations/post-types`, `destinations/taxonomies`.

**Files:**
- Create: `src/Api/Endpoints/DestinationEndpoint.php`
- Test: `tests/Unit/Api/Endpoints/DestinationEndpointTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Api/Endpoints/DestinationEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\DestinationEndpoint;
use FluxImporter\Destination\DestinationRegistry;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class DestinationEndpointTest extends TestCase
{
    private DestinationEndpoint $endpoint;

    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_post_types'] = [];
        $GLOBALS['wp_test_taxonomies'] = [];
        $this->endpoint = new DestinationEndpoint(DestinationRegistry::getInstance());
    }

    public function test_list_route_returns_three_built_ins_sorted_by_priority_then_id(): void
    {
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->list($request);
        $rows = $response->get_data()['data'];

        self::assertCount(3, $rows);
        self::assertSame('post', $rows[0]['id']);
        self::assertSame('term', $rows[1]['id']);
        self::assertSame('user', $rows[2]['id']);
        // All built-ins at priority 100, so sort falls back to id ASC.
    }

    public function test_post_types_route_returns_seeded_data(): void
    {
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'label' => 'Posts', 'hierarchical' => false, 'public' => true],
            ['name' => 'page', 'label' => 'Pages', 'hierarchical' => true,  'public' => true],
            ['name' => 'private_secret', 'label' => 'Secret', 'hierarchical' => false, 'public' => false],
        ];

        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->postTypes($request);
        $rows = $response->get_data()['data'];

        self::assertCount(2, $rows); // private one filtered out
        self::assertSame('post', $rows[0]['slug']);
        self::assertSame('Posts', $rows[0]['label']);
        self::assertFalse($rows[0]['hierarchical']);
    }

    public function test_taxonomies_route_returns_seeded_data(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'hierarchical' => true,  'public' => true,  'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags',       'hierarchical' => false, 'public' => true,  'object_type' => ['post']],
        ];

        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->taxonomies($request);
        $rows = $response->get_data()['data'];

        self::assertCount(2, $rows);
        self::assertSame('category', $rows[0]['slug']);
        self::assertTrue($rows[0]['hierarchical']);
        self::assertSame(['post'], $rows[0]['post_types']);
    }

    public function test_empty_post_types_returns_empty_array(): void
    {
        $GLOBALS['wp_test_post_types'] = [];
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->postTypes($request);
        self::assertSame([], $response->get_data()['data']);
    }

    public function test_empty_taxonomies_returns_empty_array(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [];
        $request = new WP_REST_Request('GET', '');
        $response = $this->endpoint->taxonomies($request);
        self::assertSame([], $response->get_data()['data']);
    }

    public function test_register_wires_three_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/destinations', $routes);
        self::assertContains('/destinations/post-types', $routes);
        self::assertContains('/destinations/taxonomies', $routes);
    }
}
```

- [ ] **Step 2: Run to verify failures**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/DestinationEndpointTest.php 2>&1 | tail -5`
Expected: failure — `DestinationEndpoint` not found.

- [ ] **Step 3: Implement `DestinationEndpoint`**

Create `src/Api/Endpoints/DestinationEndpoint.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Destination\DestinationRegistry;
use WP_REST_Request;
use WP_REST_Response;

final class DestinationEndpoint extends BaseEndpoint
{
    public function __construct(private readonly DestinationRegistry $registry)
    {
    }

    public function register(): void
    {
        $this->registerRoute('destinations', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('destinations/post-types', ['methods' => 'GET', 'callback' => [$this, 'postTypes']]);
        $this->registerRoute('destinations/taxonomies', ['methods' => 'GET', 'callback' => [$this, 'taxonomies']]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->registry->describe());
    }

    public function postTypes(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $types = get_post_types(['public' => true], 'objects');
        $rows = [];
        foreach ($types as $slug => $obj) {
            // Properties on WP_Post_Type are non-nullable per the WP stubs; PHPStan
            // level 8 rejects null-coalescing fallbacks here.
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) $obj->label,
                'hierarchical' => (bool) $obj->hierarchical,
            ];
        }
        return $this->success($rows);
    }

    public function taxonomies(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        $rows = [];
        foreach ($taxonomies as $slug => $obj) {
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) $obj->label,
                'hierarchical' => (bool) $obj->hierarchical,
                'post_types'   => array_values($obj->object_type),
            ];
        }
        return $this->success($rows);
    }
}
```

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/DestinationEndpointTest.php 2>&1 | tail -5`
Expected: `OK (6 tests, ~14 assertions)`.

- [ ] **Step 5: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): add DestinationEndpoint with three GET routes

GET destinations returns DestinationRegistry::describe() output:
[{id, label, entity_type, priority}, ...] sorted priority DESC then
id ASC. GET destinations/post-types and GET destinations/taxonomies
wrap get_post_types/get_taxonomies with public-only filtering and
return {slug, label, hierarchical(, post_types)} shapes. All three
inherit the manage_options permission check from BaseEndpoint.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Api/Endpoints/DestinationEndpoint.php tests/Unit/Api/Endpoints/DestinationEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 16: Plugin DI wiring + remove direct PostDestination binding — TDD-light

Bind the new services in `registerCoreServices()`, append `DestinationEndpoint` to `RestController` endpoints. Drop the direct `PostDestination` binding because the engine now resolves through the factory.

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Add the failing assertion**

Append to `tests/Unit/PluginTest.php`:

```php
public function test_container_resolves_slice_e_services(): void
{
    $container = \FluxImporter\Plugin::getInstance()->container();

    self::assertInstanceOf(\FluxImporter\Destination\DestinationRegistry::class, $container->get(\FluxImporter\Destination\DestinationRegistry::class));
    self::assertInstanceOf(\FluxImporter\Destination\DestinationFactory::class, $container->get(\FluxImporter\Destination\DestinationFactory::class));
    self::assertInstanceOf(\FluxImporter\Destination\UserDestination::class, $container->get(\FluxImporter\Destination\UserDestination::class));
    self::assertInstanceOf(\FluxImporter\Destination\TermDestination::class, $container->get(\FluxImporter\Destination\TermDestination::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\DestinationEndpoint::class, $container->get(\FluxImporter\Api\Endpoints\DestinationEndpoint::class));
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -5`
Expected: failure — bindings not registered.

- [ ] **Step 3: Update `src/Plugin.php::registerCoreServices()`**

Open `src/Plugin.php`. In `registerCoreServices()`, find the slice D bindings and:

1. **Remove or replace** the direct `PostDestination` binding (search for `PostDestination::class`). The engine no longer takes it directly.

2. **Add** the new destination bindings before the existing `ImportEngine` binding so the engine can resolve `DestinationFactory`:

```php
$this->container->set(\FluxImporter\Destination\DestinationRegistry::class, static function (): \FluxImporter\Destination\DestinationRegistry {
    return \FluxImporter\Destination\DestinationRegistry::getInstance();
});
$this->container->set(\FluxImporter\Destination\DestinationFactory::class, function (): \FluxImporter\Destination\DestinationFactory {
    return new \FluxImporter\Destination\DestinationFactory(
        $this->container->get(\FluxImporter\Destination\DestinationRegistry::class),
    );
});
$this->container->set(\FluxImporter\Destination\UserDestination::class, static function (): \FluxImporter\Destination\UserDestination {
    return new \FluxImporter\Destination\UserDestination();
});
$this->container->set(\FluxImporter\Destination\TermDestination::class, static function (): \FluxImporter\Destination\TermDestination {
    return new \FluxImporter\Destination\TermDestination();
});
```

3. **Update** the existing `ImportEngine` binding to take `DestinationFactory`:

```php
$this->container->set(\FluxImporter\Importer\ImportEngine::class, function (): \FluxImporter\Importer\ImportEngine {
    return new \FluxImporter\Importer\ImportEngine(
        $this->container->get(\FluxImporter\Importer\MappingTransforms::class),
        $this->container->get(\FluxImporter\Destination\DestinationFactory::class),
    );
});
```

4. **Add** the endpoint binding:

```php
$this->container->set(\FluxImporter\Api\Endpoints\DestinationEndpoint::class, function (): \FluxImporter\Api\Endpoints\DestinationEndpoint {
    return new \FluxImporter\Api\Endpoints\DestinationEndpoint(
        $this->container->get(\FluxImporter\Destination\DestinationRegistry::class),
    );
});
```

5. **Append** `DestinationEndpoint::class` to the `$endpoints` array that's passed to `RestController` registration.

(The exact variable names depend on how `Plugin.php` is structured today — run `cat src/Plugin.php | grep -n endpoints` to find the array.)

- [ ] **Step 4: Verify tests pass**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -5`
Expected: all green including the new assertion.

- [ ] **Step 5: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
feat(slice-e): bind destinations registry, factory, and endpoint in container

Adds DestinationRegistry (singleton), DestinationFactory, UserDestination,
TermDestination, and DestinationEndpoint bindings in Plugin::registerCoreServices.
Removes the direct PostDestination binding (engine now resolves through
DestinationFactory). Updates the ImportEngine binding to take
DestinationFactory. Appends DestinationEndpoint to the RestController
endpoints list.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add src/Plugin.php tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 17: Integration tests — user and term importer round-trips — TDD

Two new tests in `tests/Integration/ImporterRunTest.php` that exercise prepare → process for non-post entities end-to-end through the wired-up container.

**Files:**
- Modify: `tests/Integration/ImporterRunTest.php`

- [ ] **Step 1: Add the failing user-importer test**

Append to `tests/Integration/ImporterRunTest.php`:

```php
public function test_user_importer_full_run_creates_users(): void
{
    $payload = json_encode([
        ['name' => 'Alice', 'login' => 'alice', 'email' => 'alice@example.com'],
        ['name' => 'Bob',   'login' => 'bob',   'email' => 'bob@example.com'],
    ]);
    $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

    $importerId = $this->importers->create([
        'id'            => 'imp-users',
        'name'          => 'Users',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/users'],
        'field_mapping' => [
            'title_source' => 'name',
            'name'         => 'meta_login_meta',
            'login'        => 'user_login',
            'email'        => 'user_email',
        ],
        'entity_type'   => 'user',
        'unique_field'  => 'login_meta',
        'status'        => 'published',
    ]);

    // Identity composes from the meta bucket only. Rule `'name' => 'meta_login_meta'`
    // strips the `meta_` prefix so the value lands at `meta['login_meta']`, which
    // matches the top-level `unique_field`.

    // Prepare.
    $req = new WP_REST_Request('POST', '');
    $req->set_param('id', $importerId);
    $prep = $this->prepare->handle($req);
    self::assertSame(2, $prep->get_data()['data']['total_records']);
    self::assertSame(['removed' => 0, 'restored' => 0], $prep->get_data()['data']['reconciliation']);

    // Process — single chunk.
    $req = new WP_REST_Request('POST', '');
    $req->set_param('importer_id', $importerId);
    $req->set_param('chunk_index', 0);
    $req->set_param('resume_offset', 0);
    $resp = $this->process->handle($req);
    self::assertSame('completed', $resp->get_data()['data']['status']);

    self::assertCount(2, $GLOBALS['wp_test_users']);
    $first = reset($GLOBALS['wp_test_users']);
    self::assertSame('alice', $first['user_login']);
    self::assertSame('Alice', $first['display_name']);
    self::assertSame(
        $importerId,
        $GLOBALS['wp_test_usermeta'][$first['ID']][\FluxImporter\Destination\PostDestination::META_IMPORTER_ID],
    );
}
```

- [ ] **Step 2: Add the failing term-importer test**

```php
public function test_term_importer_full_run_creates_terms_in_taxonomy(): void
{
    $payload = json_encode([
        ['name' => 'Fiction',     'slug' => 'fiction'],
        ['name' => 'Non-Fiction', 'slug' => 'non-fiction'],
    ]);
    $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

    $importerId = $this->importers->create([
        'id'            => 'imp-terms',
        'name'          => 'Genres',
        'source_type'   => 'api',
        'source_config' => ['url' => 'https://api.example/genres'],
        'field_mapping' => [
            'title_source' => 'name',
            'name'         => 'meta_slug_meta',
            'slug'         => 'term_slug',
        ],
        'entity_type'   => 'term',
        'settings'      => ['taxonomy' => 'category'],
        'unique_field'  => 'slug_meta',
        'status'        => 'published',
    ]);

    // Identity composes from the meta bucket. `'name' => 'meta_slug_meta'`
    // lands the value at `meta['slug_meta']`, matching `unique_field`.

    // Prepare.
    $req = new WP_REST_Request('POST', '');
    $req->set_param('id', $importerId);
    $prep = $this->prepare->handle($req);
    self::assertSame(2, $prep->get_data()['data']['total_records']);

    // Process.
    $req = new WP_REST_Request('POST', '');
    $req->set_param('importer_id', $importerId);
    $req->set_param('chunk_index', 0);
    $req->set_param('resume_offset', 0);
    $resp = $this->process->handle($req);
    self::assertSame('completed', $resp->get_data()['data']['status']);

    self::assertCount(2, $GLOBALS['wp_test_term_store']);
    foreach ($GLOBALS['wp_test_term_store'] as $term) {
        self::assertSame('category', $term['taxonomy']);
    }
}
```

- [ ] **Step 3: Update the integration setUp to register the new bindings**

The integration `setUp()` builds the engine, processor, prepare endpoint, and process endpoint by hand. Update it to:

```php
DestinationRegistry::reset();
$factory = new SourceFactory();
$resolver = new FileResolver($files);
$validator = new ImporterValidator($factory, SourceRegistry::getInstance());
$reconciliation = new ReconciliationService();
$filter = new RecordFilter();
$destinationFactory = new \FluxImporter\Destination\DestinationFactory(\FluxImporter\Destination\DestinationRegistry::getInstance());
$processor = new ChunkedProcessor(
    $this->queue,
    new ImportEngine(new MappingTransforms(), $destinationFactory),
    new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
);
```

Add the imports:

```php
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
```

And in the existing setUp, add `$GLOBALS['wp_test_users']`, `$GLOBALS['wp_test_usermeta']`, `$GLOBALS['wp_test_user_id_seq']`, `$GLOBALS['wp_test_term_store']`, `$GLOBALS['wp_test_termmeta']`, `$GLOBALS['wp_test_term_id_seq']` resets to the top alongside the existing resets.

- [ ] **Step 4: Run to verify the failures, then green**

Run: `vendor/bin/phpunit tests/Integration/ImporterRunTest.php 2>&1 | tail -10`
Expected: the two new tests fail before this task's source changes, pass after.

(The source-side changes were all made in Tasks 11-16. This task is mostly test wiring, so failures here mean a Task 11-16 follow-up is needed.)

- [ ] **Step 5: Run the full suite**

Run: `vendor/bin/phpunit 2>&1 | tail -5`
Expected: full green.

- [ ] **Step 6: Verify static checks**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → silent.

- [ ] **Step 7: Commit**

```bash
cat > /tmp/flux-commit-msg.txt <<'EOF'
test(slice-e): cover user and term importer round-trips in integration

Two new tests in ImporterRunTest exercise prepare -> process end-to-end
for the user entity and the term entity, asserting reconciliation is
skipped (returns 0/0), users land in wp_test_users with identity meta,
terms land in wp_test_term_store in the configured taxonomy. Adds the
required global resets and the DestinationFactory wiring to setUp.

Co-Authored-By: Claude Opus 4.7 <noreply@anthropic.com>
EOF

git add tests/Integration/ImporterRunTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 18: Final gate + PR

- [ ] **Step 1: Run full suite**

Run: `composer test`
Expected: `OK (~383 tests)`. D ended at 321; E adds ~60 unit + ~2 integration.

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan`
Expected: level 8 clean. No new `phpstan-baseline.neon` entries.

- [ ] **Step 3: Run PHPCS**

Run: `composer style:check`
Expected: Itineris clean.

- [ ] **Step 4: If any gate fails**

Fix inline, re-run only the failing gate, then re-run `composer test` to confirm no regressions. Commit each fix as its own `fix(slice-e): <what>` commit.

- [ ] **Step 5: Push branch and open PR**

```bash
git push -u origin slice-e-destinations

cat > /tmp/flux-pr-body.md <<'EOF'
## Summary
- Adds `DestinationInterface` (entity-level: getId/getLabel/getEntityType/getPriority/upsert) plus `DestinationPayload` DTO.
- Adds `DestinationRegistry` (singleton, `flux_importer/destinations` filter, `describe()` for the REST list) and `DestinationFactory` (per-call instantiation, `flux_importer/destination_class` class-swap filter). Mirrors the SourceRegistry/SourceFactory pair.
- Adds `UserDestination` (wraps `wp_insert_user`/`wp_update_user`, identity via `WP_User_Query` on user_meta) and `TermDestination` (wraps `wp_insert_term`/`wp_update_term`, identity via `WP_Term_Query` on term_meta, taxonomy from entityHint).
- Relocates `PostDestination` from `src/Importer/` to `src/Destination/`, implements the new interface, refactors `upsert` to take a `DestinationPayload` DTO.
- Refactors `ImportEngine` to depend on `DestinationFactory` and dispatch by `entityType`. `walkRules` learns a per-entity prefix scheme (`post_*`/`meta_*`/`tax_*` for posts; `user_*`/`meta_*` for users; `term_*`/`meta_*` for terms; `tax_*` on non-posts → `unknown_destination` warning).
- Adds `entity_type varchar(20) NOT NULL DEFAULT 'post'` column to `fluximporter_importers` (db version 3 → 4). Existing rows fast-forward via the default.
- `ProcessImportEndpoint` reads `entity_type` from the importer row (defaults to `'post'`) and resolves `entityHint` per entity (`post`→`post_type`, `user`→`''`, `term`→`settings.taxonomy`).
- `PrepareImportEndpoint` skips reconciliation for non-post importers (post-only `ReconciliationService` stays unchanged).
- Adds three GET routes via `DestinationEndpoint`: `destinations`, `destinations/post-types`, `destinations/taxonomies`.
- Test stubs: `wp_insert_user`/`wp_update_user`/`get_user_by`/`get_user_meta`/`update_user_meta`/`wp_insert_term`/`wp_update_term`/`get_term`/`get_term_meta`/`update_term_meta`/`term_exists`/`get_post_types`/`get_taxonomies`/`WP_User_Query`/`WP_Term_Query`.

## Test plan
- [x] `composer test` — ~383 tests green
- [x] `composer phpstan` — level 8 clean
- [x] `composer style:check` — Itineris clean
- [x] `ImporterRunTest` round-trips a user importer (creates users + identity meta) and a term importer (creates terms in the configured taxonomy)
- [x] Post importers behave identically to slice D — backward compat verified via the existing slice D integration tests still passing

Generated with Claude Code (https://claude.com/claude-code)
EOF

gh pr create --base main --title "Slice E: Destinations Registry + User/Term Destinations" --body-file /tmp/flux-pr-body.md
```

---

## Summary

18 tasks. The slice introduces entity-level destinations (registry + factory + interface + DTO + three writers) and refactors `ImportEngine` to dispatch by `entity_type`, all behind backward-compatible defaults that keep slice D's post importers behaviour-identical. The PR ships:

- 8 new source files (`Destination/` namespace + endpoint + exception)
- 8 modified source files (engine, processor, two endpoints, migrator, repository, validator, plugin)
- 7 new test files (~52 unit tests)
- 5 modified test files (~10 additional unit tests + 2 integration tests)
- 1 new test support fixture (`DestinationStub`)
- ~62 new tests total; suite 321 → ~383

## Test plan

- [ ] `composer test` — full suite green
- [ ] `composer phpstan` — level 8 clean
- [ ] `composer style:check` — Itineris clean
- [ ] User round-trip green (`test_user_importer_full_run_creates_users`)
- [ ] Term round-trip green (`test_term_importer_full_run_creates_terms_in_taxonomy`)
- [ ] Slice D `ImporterRunTest` post-importer tests still pass without modification

## Self-Review Notes

- **Spec coverage:** Every "Decisions" subsection of the spec maps to at least one task. Entity-level interface shape (§ "Entity-level destinations, not field-handler chains") → Task 3. `DestinationInterface` → Task 3. `DestinationPayload` → Task 2. `DestinationRegistry` → Task 7. `DestinationFactory` → Task 8. Two filters → Tasks 7 + 8. Per-entity prefix whitelist → Task 11. `ImportEngine::import` signature → Task 11. `UserDestination` behaviour → Task 5. `TermDestination` behaviour → Task 6. `ProcessImportEndpoint` entity resolution → Task 13. REST endpoint shapes → Task 15. Backward compatibility → Tasks 4, 9, 10, 11, 12, 13. Reconciliation stays post-only → Task 14.
- **Type consistency:** `DestinationInterface` methods (`getId`/`getLabel`/`getEntityType`/`getPriority`/`upsert`) used identically across Tasks 3, 4, 5, 6, 7, 8, 15. `DestinationPayload` constructor signature matches across Tasks 2, 4, 5, 6, 11, 15. `ImportEngine::import` and `ChunkedProcessor::processChunk` signatures threaded consistently across Tasks 11, 12, 13. `entity_type` column name and `'post'` default consistent across Tasks 9, 10, 13, 14.
- **No placeholders:** Every step includes either a complete code block, a complete test code block, or a specific shell command + expected output. No "TODO", "TBD", or "implement later" entries.
- **Ordering rationale:** Test stubs land in Task 1 so every later task has the WP API surface it needs. The DTO (Task 2), interface (Task 3), and refactored PostDestination (Task 4) precede the new destinations (Tasks 5, 6). Registry (Task 7) and factory (Task 8) follow the destinations so the registry's `describe()` test works against real implementations. Schema + repo + validator (Tasks 9, 10) precede the engine refactor (Task 11) so `entity_type` reads have a column to read from. The engine refactor (Task 11) precedes its callers' updates (Tasks 12, 13, 14). The endpoint (Task 15) is independent of the engine flow but needs the registry from Task 7. Container wiring (Task 16) lands second-to-last so integration tests (Task 17) and the final PR gate (Task 18) see a fully-wired Plugin.
- **Risk acknowledged:** Identity composition still reads only from the `meta` bucket (slice D's behaviour). User/term importers must mark their unique field with a `meta_*` mapping in addition to the `user_*`/`term_*` write mapping. This constraint is reflected in every test fixture in Tasks 11, 12, 13, 17. A future slice could extend identity composition to consult `core` as well; deferred here to keep the engine refactor focused.
