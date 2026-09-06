# Slice L — Run Import Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make running an import possible from the admin UI — a Run Import page that publishes a draft importer, drives the chunked pipeline to completion with live counters, supports pause / resume / cancel, recovers an in-flight run after a reload, and reports every error the run hit.

**Architecture:** The page is a **driver, not a poller** — every `import/process` response already carries accumulated `stats`, so the sequential loop is itself the progress feed. The error-prone decision rules (budget-pause vs user-pause, ambiguous `completed`, stalled-offset abort) live in a pure `runDecision.js` module that is table-tested without mocking; `useImportRun` does only I/O and `setState`. One new endpoint `GET import/active/{importerId}` exposes the existing `LogRepository::findActiveByImporter()` so a reloaded page resumes from the durable cursor instead of dead-ending on a 409. Two pre-existing defects are fixed because this page is built directly on them: `stats.errors`/`stats.warnings` being positionally clobbered across chunks, and `restClient` discarding `error.data` (which carries every 422 validation list).

**Tech Stack:** PHP 8.1+, PHPUnit 10.5, PHPStan level 8, Itineris PHPCS. JS toolchain from Slices F–K: `@wordpress/scripts` ^27, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` as devDeps. PHP suite grows 431 → ~448; Jest grows 257 → ~320.

**Reference spec:** `docs/superpowers/specs/2026-07-30-slice-l-run-import-page-design.md`

## Global Constraints

- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails the `@wordpress/scripts` engine constraint).
- After Prettier auto-fix via `npm run lint:js -- --fix`, verify tests still pass — formatting should NEVER change behavior.
- Use `useId()` + sibling `<label htmlFor>` / `<input id>` for `jsx-a11y/label-has-associated-control` compliance (NOT wrapped `<label><span>...<input /></label>`).
- Place `/* translators: */` comments as **real JS line comments inside `sprintf()` directly above the `__()` call** — NOT as JSX `{ /* ... */ }` blocks.
- For ternary chains that ESLint's `no-nested-ternary` rejects, refactor to `if / else if / else`.
- Anchor button-matching regex in tests (e.g. `/^cancel$/i`) to avoid accidental matches on descriptive copy.
- Wrap **all** user-facing strings in `__()` / `sprintf()` (§14 strict UI rule).
- No `console.*` anywhere — `.eslintrc.js:5` sets `no-console: 'error'`.
- Yoda conditions in both PHP and JS: `if ( 'paused' === status )`.
- 120-character line limit in PHP; Prettier governs JS.
- Never use `while ( true )` — ESLint's `no-constant-condition` rejects it. Use `for ( ;; )`.
- `restClient` **throws** a plain object `{code, message, status, data}` — never an `Error`. Do not use `instanceof Error` or read `.stack`.
- All JS tests live flat in `assets/admin/js/__tests__/`; `jest.mock` factories are declared **above** the imports and always set `__esModule: true`.

---

## Backend contract (read before any JS task)

All routes sit under `wp/v2/fluximporter/`, are gated by `manage_options`, and are enveloped as `{success: true, data: …}`. `restClient` unwraps `.data` automatically, so hook code sees the inner payload directly.

`POST import/process` takes `{importer_id, chunk_index, resume_offset}` — **`resume_offset` is required even on the first call, send `0` explicitly** — and returns one of three shapes:

```js
{ status: 'running',   next_chunk_index, resume_offset: 0, stats }
{ status: 'paused',    reason, chunk_index, resume_offset, stats }   // reason: 'time'|'memory'|null
{ status: 'completed', stats }
```

Note the key asymmetry: `running` carries `next_chunk_index`, `paused` carries `chunk_index`, `completed` carries neither.

`stats` is `{processed, created, updated, skipped, failed, errors: string[], warnings: string[], cursor: {chunk_index, resume_offset}, reconciliation: {removed, restored}}`.

Two server behaviours drive the whole design and are **not** obvious from the endpoint names:

1. **`paused` means two unrelated things.** `reason: 'time'|'memory'` is the server hitting `ImportBudget::MAX_EXECUTION_TIME = 25` mid-chunk and asking to be called again — involuntary and routine on large runs. A user clicking Pause is deliberate. Both write log status `'paused'`.
2. **Pause is advisory server-side.** `ProcessImportEndpoint.php:58` unconditionally writes `status: 'running'` with no check for a paused or cancelled log, so the next `process` call flips a paused log straight back to running. **The client's loop must stop itself.**

---

## File Structure

### Created — PHP source

| Path | Responsibility |
|------|---------------|
| `src/Api/Endpoints/ActiveRunEndpoint.php` | `GET import/active/{importerId}` — the active log row, coerced to real types, or `null`. |
| `src/Admin/RunImportPageController.php` | `render()` echoes the `#flux-importer-run` mount point. |

### Created — PHP tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php` | Route, `null` result, coerced payload per status, cursor defaults, 404. |
| `tests/Unit/Admin/RunImportPageControllerTest.php` | Mount id, wrapper class, `<noscript>`. |

### Modified — PHP

| Path | Change |
|------|--------|
| `src/Importer/ChunkedProcessor.php` | Extract `public const MAX_ISSUE_ENTRIES = 100;`, use it in both inline caps. |
| `src/Api/Endpoints/ProcessImportEndpoint.php` | Concatenate `errors`/`warnings` across chunks instead of letting `deepMerge` clobber them by index. |
| `src/Plugin.php` | Container entries for `ActiveRunEndpoint` + `RunImportPageController`; endpoint appended to `$endpoints`; third arg to the `MenuRegistrar` factory. |
| `src/Admin/MenuRegistrar.php` | Third promoted ctor param + the `flux-importer-run` submenu. |
| `src/Admin/AssetEnqueuer.php` | `'flux-importer_page_flux-importer-run' => 'run-import'` in `SCREENS`. |
| `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php` | Regression test for the clobber + cap behaviour. |
| `tests/Unit/Admin/MenuRegistrarTest.php` | Third ctor arg (breaks otherwise) + new submenu assertions. |
| `tests/Unit/Admin/AssetEnqueuerTest.php` | New screen maps to entry `run-import`. |

### Created — build

| Path | Responsibility |
|------|---------------|
| `assets/admin/css/run-import.css` | The three `@tailwind` lines. **Required** — `AssetEnqueuer.php:68-73` enqueues `build/<entry>.css` unconditionally, so an entry emitting no stylesheet 404s. |

### Modified — build

| Path | Change |
|------|--------|
| `webpack.config.js` | Add the `run-import` entry. |

### Created — JS source, all under `assets/admin/js/run-import/`

| Path | Responsibility |
|------|---------------|
| `index.js` | `createRoot` on `#flux-importer-run` with a null guard; imports the CSS. |
| `RunImportPage.jsx` | Reads `importer_id` from the query string, calls `useImportRun`, maps `phase` → panel. |
| `runDecision.js` | **Pure.** `decideNext()` + `RUN_ACTIONS`. No imports. |
| `hooks/useImportRun.js` | The driver: REST calls, phase/stat state, three refs, five actions. |
| `components/RunHeader.jsx` | Importer name + source / entity / status chips. |
| `components/ImporterPicker.jsx` | `phase === 'no-importer'` — list importers, navigate to the deep link. |
| `components/PublishGate.jsx` | `phase === 'draft'` — Publish action + inline 422 validation list. |
| `components/ProgressPanel.jsx` | Progress bar, counter row, throttle note. |
| `components/RunControls.jsx` | Run / Resume / Pause / Cancel, enabled per phase. |
| `components/ConfirmDialog.jsx` | Cancel confirmation; `role="dialog"` + `aria-modal`. |
| `components/IssueList.jsx` | A `string[]` of errors or warnings, with heading and count. |
| `components/CompletionSummary.jsx` | Terminal phases: counters, reconciliation, truncation warning. |

### Modified — JS

| Path | Change |
|------|--------|
| `assets/admin/js/shared/restClient.js` | `normalizeError()` carries `error.data` through. |
| `assets/admin/js/__tests__/restClient.test.js` | Two cases for the new `data` field. |

---

## Task 1: Extract the issue cap and fix the cross-chunk clobber

**Files:**
- Modify: `src/Importer/ChunkedProcessor.php:14-16` (add constant), `:113-129` (use it)
- Modify: `src/Api/Endpoints/ProcessImportEndpoint.php:94-105`
- Test: `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`

**Interfaces:**
- Produces: `ChunkedProcessor::MAX_ISSUE_ENTRIES` (`public const int`, value `100`) — Task 1 is its only consumer, but the constant is public API from here on.

**Background.** `LogRepository::deepMerge()` (`:141-152`) recurses into arrays and assigns list entries **by index**. `ProcessImportEndpoint.php:97` manually sums only the five integer counters, so `errors` and `warnings` fall through to `deepMerge` and get positionally overwritten:

```
chunk 1 errors: ['title_required', 'identity_unresolved']
chunk 2 errors: ['identity_unresolved']
         stored: ['identity_unresolved', 'identity_unresolved']
                        ↑ chunk 2            ↑ stale chunk-1 leftover
```

The count is wrong and `title_required` vanishes entirely. Since the error list is the Run page's primary diagnostic surface, this is fixed before anything is built on it.

- [ ] **Step 1: Write the failing regression test**

Append both tests to `tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php` (inside the class, before the closing brace). The existing `setupRun()` helper enqueues valid records, so these build their own fixtures — records missing `name` fail `title_required` (`ImportEngine.php:39`), records missing `sku` fail `identity_unresolved` (`ImportEngine.php:48`).

```php
    public function test_issue_lists_accumulate_across_chunks_instead_of_being_clobbered(): void
    {
        $createdId = $this->importers->create([
            'id'            => 'imp-issues',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        // chunk 0 produces one title_required and one identity_unresolved
        $this->queue->enqueue($createdId, 0, [['sku' => 'a'], ['name' => 'N1']]);
        // chunk 1 produces one further identity_unresolved
        $this->queue->enqueue($createdId, 1, [['name' => 'N2']]);
        $logId = $this->logs->create([
            'importer_id'   => $createdId,
            'status'        => 'pending',
            'total_records' => 3,
            'total_chunks'  => 2,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);

        foreach ([0, 1] as $chunkIndex) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $createdId);
            $req->set_param('chunk_index', $chunkIndex);
            $req->set_param('resume_offset', 0);
            $this->endpoint->handle($req);
        }

        $row = $this->logs->find($logId);
        self::assertSame(3, $row['stats']['failed']);
        self::assertCount(3, $row['stats']['errors']);
        // the earliest chunk's distinct reason must survive, not be overwritten by index
        self::assertContains('title_required', $row['stats']['errors']);
    }

    public function test_issue_lists_stop_growing_at_the_cap(): void
    {
        $createdId = $this->importers->create([
            'id'            => 'imp-cap',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $this->queue->enqueue($createdId, 0, [['sku' => 'z']]);
        $logId = $this->logs->create([
            'importer_id'   => $createdId,
            'status'        => 'pending',
            'total_records' => 1,
            'total_chunks'  => 1,
            'stats'         => [
                'cursor' => ['chunk_index' => 0, 'resume_offset' => 0],
                'errors' => array_fill(0, ChunkedProcessor::MAX_ISSUE_ENTRIES, 'prior'),
            ],
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $createdId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->endpoint->handle($req);

        $row = $this->logs->find($logId);
        self::assertCount(ChunkedProcessor::MAX_ISSUE_ENTRIES, $row['stats']['errors']);
    }
```

`ChunkedProcessor` is already imported at the top of this test file — no new `use` statement needed.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/phpunit --filter 'test_issue_lists' tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`

Expected: FAIL. The first with `Failed asserting that actual size 2 matches expected size 3`. The second with `Error: Undefined constant FluxImporter\Importer\ChunkedProcessor::MAX_ISSUE_ENTRIES`.

- [ ] **Step 3: Add the constant to `ChunkedProcessor`**

In `src/Importer/ChunkedProcessor.php`, alongside the existing constants near `:14`:

```php
    public const DEFAULT_CHUNK_SIZE = 50;

    public const CACHE_CLEAR_INTERVAL = 10;

    /** Maximum error/warning strings retained per run before further issues are dropped. */
    public const MAX_ISSUE_ENTRIES = 100;
```

Then replace both inline `100` literals. At `:115`:

```php
            if (count($errors) < self::MAX_ISSUE_ENTRIES) {
```

and at `:124`:

```php
                if (count($warnings) < self::MAX_ISSUE_ENTRIES) {
```

- [ ] **Step 4: Fix the accumulation in `ProcessImportEndpoint`**

In `src/Api/Endpoints/ProcessImportEndpoint::handle()`, immediately after the existing counter `foreach` and **before** `$this->logs->mergeStats($logId, $accumulated);`:

```php
        // deepMerge assigns list entries by index, which positionally clobbers earlier chunks'
        // issues; concatenate so a multi-chunk run reports every issue it hit. The accumulated
        // list is always a length-superset of what is stored, so deepMerge rewrites the same
        // leading entries and appends the rest — do NOT narrow this to only the new entries.
        foreach (['errors', 'warnings'] as $list) {
            $prior = is_array($priorStats[$list] ?? null) ? $priorStats[$list] : [];
            $fresh = is_array($result->stats[$list] ?? null) ? $result->stats[$list] : [];
            if ([] === $prior && [] === $fresh) {
                continue;
            }
            $accumulated[$list] = array_slice(
                array_merge($prior, $fresh),
                0,
                ChunkedProcessor::MAX_ISSUE_ENTRIES,
            );
        }
```

`ChunkedProcessor` is already imported in this file (it is a constructor dependency).

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor/bin/phpunit --filter 'test_issue_lists' tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php`
Expected: PASS, 2 tests.

- [ ] **Step 6: Run the full PHP suite plus static analysis**

Run: `composer test && composer phpstan && composer style:check`
Expected: all green. Baseline was 431 tests; expect 433.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
fix(slice-l): accumulate run issue lists across chunks

LogRepository::deepMerge assigns list entries by index, and
ProcessImportEndpoint summed only the five integer counters, so
stats.errors and stats.warnings were positionally clobbered on every
multi-chunk run: chunk 2's entries overwrote chunk 1's at the same
indices and any surplus earlier entries survived as stale leftovers.
A run that hit title_required in chunk 1 and identity_unresolved in
chunk 2 reported two identity_unresolved and lost title_required
entirely.

Concatenate prior + fresh instead, truncated to the retention cap. The
accumulated list is always a length-superset of what is stored, so
deepMerge rewrites identical leading entries and appends the remainder.

Also extracts the previously inline 100 literal as
ChunkedProcessor::MAX_ISSUE_ENTRIES so the cap cannot drift between the
producer and the accumulator.
```

Then:

```bash
git add src/Importer/ChunkedProcessor.php src/Api/Endpoints/ProcessImportEndpoint.php tests/Unit/Api/Endpoints/ProcessImportEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `GET import/active/{importerId}`

**Files:**
- Create: `src/Api/Endpoints/ActiveRunEndpoint.php`
- Modify: `src/Plugin.php` (container entry + `$endpoints` list)
- Test: `tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php`

**Interfaces:**
- Consumes: `LogRepository::findActiveByImporter(string $importerId): ?array` and `ImporterRepository::find(string $id): ?array`, both already existing.
- Produces: route `GET wp/v2/fluximporter/import/active/(?P<id>[a-z0-9-]+)`. Response `data` is `null` when there is no active run, otherwise `{log_id: int, status: string, total_records: int, total_chunks: int, chunk_index: int, resume_offset: int, stats: object, started_at: string|null}`. Error `importer_not_found` (404). Consumed by Task 8.

**Background.** No route currently maps an importer to its in-flight run. `import/status` takes a *numeric log id* (`\d+`), which a reloaded page has no way to learn, so `prepare` just 409s with no escape. `LogRepository::findActiveByImporter()` already exists and already filters to `['pending','running','paused']` (`:126-135`); this endpoint exposes it.

Integers are cast **server-side** because `$wpdb->get_row(…, ARRAY_A)` returns every column as a string in real MySQL — which is why `ImportStatusEndpoint` hands back `total_records: "75"`. This endpoint is new, so it returns correct types rather than inheriting that flaw.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ActiveRunEndpoint;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ActiveRunEndpointTest extends TestCase
{
    private ImporterRepository $importers;

    private LogRepository $logs;

    private ActiveRunEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $wpdb = new wpdb();
        $this->importers = new ImporterRepository($wpdb);
        $this->logs = new LogRepository($wpdb);
        $this->endpoint = new ActiveRunEndpoint($this->importers, $this->logs);
    }

    private function seedImporter(string $id = 'imp-active'): string
    {
        return $this->importers->create([
            'id'          => $id,
            'name'        => 'X',
            'source_type' => 'api',
            'status'      => 'published',
        ]);
    }

    public function test_register_registers_the_active_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/active/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_returns_404_when_importer_is_unknown(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'nope');
        $resp = $this->endpoint->handle($req);
        self::assertSame('importer_not_found', $resp->get_error_code());
    }

    public function test_returns_null_when_there_is_no_active_run(): void
    {
        $id = $this->seedImporter('imp-none');
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertNull($resp->get_data()['data']);
    }

    public function test_returns_null_when_the_only_run_is_terminal(): void
    {
        $id = $this->seedImporter('imp-done');
        $this->logs->create([
            'importer_id'   => $id,
            'status'        => 'completed',
            'total_records' => 5,
            'total_chunks'  => 1,
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertNull($resp->get_data()['data']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function activeStatusProvider(): array
    {
        return ['pending' => ['pending'], 'running' => ['running'], 'paused' => ['paused']];
    }

    /**
     * @dataProvider activeStatusProvider
     */
    public function test_returns_the_active_run_for_each_active_status(string $status): void
    {
        $id = $this->seedImporter('imp-' . $status);
        $logId = $this->logs->create([
            'importer_id'   => $id,
            'status'        => $status,
            'total_records' => 75,
            'total_chunks'  => 2,
            'started_at'    => '2026-07-30 10:00:00',
            'stats'         => [
                'cursor'    => ['chunk_index' => 1, 'resume_offset' => 40],
                'processed' => 40,
                'created'   => 30,
                'updated'   => 10,
            ],
        ]);

        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame($logId, $data['log_id']);
        self::assertSame($status, $data['status']);
        self::assertSame(75, $data['total_records']);
        self::assertSame(2, $data['total_chunks']);
        self::assertSame(1, $data['chunk_index']);
        self::assertSame(40, $data['resume_offset']);
        self::assertSame('2026-07-30 10:00:00', $data['started_at']);
        self::assertSame(40, $data['stats']['processed']);
    }

    public function test_cursor_defaults_to_zero_when_stats_have_no_cursor(): void
    {
        $id = $this->seedImporter('imp-nocursor');
        $this->logs->create([
            'importer_id'   => $id,
            'status'        => 'running',
            'total_records' => 3,
            'total_chunks'  => 1,
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame(0, $data['chunk_index']);
        self::assertSame(0, $data['resume_offset']);
        self::assertSame([], $data['stats']);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php`
Expected: FAIL — `Class "FluxImporter\Api\Endpoints\ActiveRunEndpoint" not found`.

- [ ] **Step 3: Write the endpoint**

Create `src/Api/Endpoints/ActiveRunEndpoint.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Exposes the in-flight run for an importer so a reloaded admin page can resume it.
 *
 * Unlike ImportStatusEndpoint — which is keyed by the numeric log id a fresh page has no way to
 * know — this is keyed by the importer id, matching prepare/pause/resume/cancel.
 */
final class ActiveRunEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/active/(?P<id>[a-z0-9-]+)',
            ['methods' => 'GET', 'callback' => [$this, 'handle']],
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        if (null === $this->importers->find($importerId)) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            // An absent run is a normal state, not an error.
            return $this->success(null);
        }

        $stats = is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $cursor = is_array($stats['cursor'] ?? null) ? $stats['cursor'] : [];

        // $wpdb returns every column as a string; cast here so the client gets real numbers.
        return $this->success([
            'log_id'        => (int) $log['id'],
            'status'        => (string) ($log['status'] ?? ''),
            'total_records' => (int) ($log['total_records'] ?? 0),
            'total_chunks'  => (int) ($log['total_chunks'] ?? 0),
            'chunk_index'   => (int) ($cursor['chunk_index'] ?? 0),
            'resume_offset' => (int) ($cursor['resume_offset'] ?? 0),
            'stats'         => $stats,
            'started_at'    => $log['started_at'] ?? null,
        ]);
    }
}
```

- [ ] **Step 4: Wire it into the container**

In `src/Plugin.php`, add a container entry beside the other import endpoints (after the `ImportStatusEndpoint` block):

```php
        $this->container->set(
            \FluxImporter\Api\Endpoints\ActiveRunEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\ActiveRunEndpoint =>
                new \FluxImporter\Api\Endpoints\ActiveRunEndpoint(
                    $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                    $c->get(\FluxImporter\Storage\Repositories\LogRepository::class),
                ),
        );
```

Then add it to the `$endpoints` array, after `ImportStatusEndpoint::class`:

```php
            \FluxImporter\Api\Endpoints\ActiveRunEndpoint::class,
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php`
Expected: PASS, 8 tests (the data provider contributes 3).

- [ ] **Step 6: Full gates**

Run: `composer test && composer phpstan && composer style:check`
Expected: all green, ~441 tests.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add GET import/active/{importerId}

Nothing mapped an importer to its in-flight run. import/status is keyed
by the numeric log id, which a freshly loaded page cannot know, so a
reload mid-run left the UI with no way to discover the run and no escape
from prepare's 409 run_in_progress.

This exposes the existing LogRepository::findActiveByImporter(), which
already filters to pending/running/paused, keyed by importer id to match
prepare/pause/resume/cancel. Returns null — a normal state, not a 404 —
when no run is active, and surfaces stats.cursor at the top level so a
client can resume from the exact offset.

Integers are cast server-side: $wpdb returns every column as a string,
which is why ImportStatusEndpoint reports total_records as "75". New
surface, so it returns correct types rather than inheriting that.
```

Then:

```bash
git add src/Api/Endpoints/ActiveRunEndpoint.php src/Plugin.php tests/Unit/Api/Endpoints/ActiveRunEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `RunImportPageController`

**Files:**
- Create: `src/Admin/RunImportPageController.php`
- Modify: `src/Plugin.php` (container entry)
- Test: `tests/Unit/Admin/RunImportPageControllerTest.php`

**Interfaces:**
- Produces: `RunImportPageController::render(): void`, echoing a mount point with `id="flux-importer-run"`. Consumed by Task 4 (menu callback) and Task 5 (JS mount target).

**Background.** Views are inline `echo` inside page controllers — there are no separate PHP view files. The `.flux-importer-app` wrapper is load-bearing, not cosmetic: `tailwind.config.js` sets `important: '.flux-importer-app'`, so every utility class is scoped under it to out-specify `wp-admin.css`. Mirror `MainPageController` exactly.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Admin/RunImportPageControllerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\RunImportPageController;
use PHPUnit\Framework\TestCase;

final class RunImportPageControllerTest extends TestCase
{
    public function test_render_outputs_the_run_mount_point(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('id="flux-importer-run"', $html);
    }

    public function test_render_wraps_output_in_the_tailwind_scope_class(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('class="wrap"', $html);
        self::assertStringContainsString('flux-importer-app', $html);
    }

    public function test_render_includes_a_noscript_fallback(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<noscript>', $html);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `vendor/bin/phpunit tests/Unit/Admin/RunImportPageControllerTest.php`
Expected: FAIL — `Class "FluxImporter\Admin\RunImportPageController" not found`.

- [ ] **Step 3: Write the controller**

Create `src/Admin/RunImportPageController.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class RunImportPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-run"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
```

- [ ] **Step 4: Register it in the container**

In `src/Plugin.php`, after the `CreateImportPageController` container entry:

```php
        $this->container->set(
            \FluxImporter\Admin\RunImportPageController::class,
            static fn (): \FluxImporter\Admin\RunImportPageController
                => new \FluxImporter\Admin\RunImportPageController(),
        );
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `vendor/bin/phpunit tests/Unit/Admin/RunImportPageControllerTest.php`
Expected: PASS, 3 tests.

- [ ] **Step 6: Full gates**

Run: `composer test && composer phpstan && composer style:check`
Expected: all green, ~444 tests.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add RunImportPageController

Mount point for the Run Import React app, mirroring MainPageController.
The .flux-importer-app wrapper is load-bearing rather than cosmetic:
tailwind.config.js sets important: '.flux-importer-app', so every
utility is scoped under it to out-specify wp-admin.css.
```

Then:

```bash
git add src/Admin/RunImportPageController.php src/Plugin.php tests/Unit/Admin/RunImportPageControllerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: Register the menu page and its asset screen

**Files:**
- Modify: `src/Admin/MenuRegistrar.php`
- Modify: `src/Admin/AssetEnqueuer.php:21-24`
- Modify: `src/Plugin.php` (third arg to the `MenuRegistrar` factory)
- Test: `tests/Unit/Admin/MenuRegistrarTest.php`, `tests/Unit/Admin/AssetEnqueuerTest.php`

**Interfaces:**
- Consumes: `RunImportPageController` from Task 3.
- Produces: menu slug `flux-importer-run`; screen hook suffix `flux-importer_page_flux-importer-run` mapped to webpack entry `run-import`, giving script handle `flux-importer-run-import`. Consumed by Task 5.

**Critical:** `tests/Unit/Admin/MenuRegistrarTest.php` constructs `new MenuRegistrar($main, $create)` at both `:23` and `:43`. Adding a required third constructor parameter **breaks both existing tests**, so they must be updated in this same commit.

The slug is not a free choice — `ImporterRow.jsx:9-11` already links to `admin.php?page=flux-importer-run&importer_id=…` and `assets/admin/js/__tests__/ImporterRow.test.jsx:39` asserts it.

- [ ] **Step 1: Update the two existing constructor calls and add the new assertions**

In `tests/Unit/Admin/MenuRegistrarTest.php`, add the import:

```php
use FluxImporter\Admin\RunImportPageController;
```

Replace the construction in `test_register_invokes_add_menu_page_with_expected_args` (`:21-23`):

```php
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $registrar = new MenuRegistrar($main, $create, $run);
```

Apply the identical three-line replacement in `test_register_invokes_add_submenu_page_for_wizard` (`:41-43`), then append a new test:

```php
    public function test_register_invokes_add_submenu_page_for_run(): void
    {
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $registrar = new MenuRegistrar($main, $create, $run);

        $registrar->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][1];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Run Import', $submenu['page_title']);
        self::assertSame('Run Import', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-run', $submenu['menu_slug']);
        self::assertSame([$run, 'render'], $submenu['callback']);
    }
```

- [ ] **Step 2: Add the AssetEnqueuer test**

Read `tests/Unit/Admin/AssetEnqueuerTest.php` first to match its existing fixture style (it writes fake `*.asset.php` files into a temp build dir), then append a test asserting the new screen resolves. Follow the shape of the existing create-import screen test, substituting:

- hook suffix `'flux-importer_page_flux-importer-run'`
- entry name `'run-import'`
- expected script handle `'flux-importer-run-import'`

The assertion should confirm `wp_enqueue_script` was called with handle `flux-importer-run-import`, matching however the existing sibling test inspects `$GLOBALS['wp_test_calls']['wp_enqueue_script']`.

- [ ] **Step 3: Run the tests to verify they fail**

Run: `vendor/bin/phpunit tests/Unit/Admin/MenuRegistrarTest.php tests/Unit/Admin/AssetEnqueuerTest.php`
Expected: FAIL — `MenuRegistrar::__construct()` arity error, and the new run screen enqueues nothing.

- [ ] **Step 4: Add the third page to `MenuRegistrar`**

In `src/Admin/MenuRegistrar.php`, extend the constructor:

```php
    public function __construct(
        private readonly MainPageController $mainController,
        private readonly CreateImportPageController $createController,
        private readonly RunImportPageController $runController
    ) {
    }
```

Then append inside `register()`, after the existing Create Import submenu:

```php
        add_submenu_page(
            'flux-importer',
            __('Run Import', 'flux-importer'),
            __('Run Import', 'flux-importer'),
            'manage_options',
            'flux-importer-run',
            [$this->runController, 'render'],
        );
```

- [ ] **Step 5: Map the screen to the webpack entry**

In `src/Admin/AssetEnqueuer.php`, extend `SCREENS`:

```php
    private const SCREENS = [
        'toplevel_page_flux-importer'             => 'main',
        'flux-importer_page_flux-importer-create' => 'create-import',
        'flux-importer_page_flux-importer-run'    => 'run-import',
    ];
```

Keep the `=>` arrows aligned — PHPCS enforces it.

- [ ] **Step 6: Pass the controller into the factory**

In `src/Plugin.php`, extend the `MenuRegistrar` factory:

```php
        $this->container->set(
            \FluxImporter\Admin\MenuRegistrar::class,
            static fn (Container $c): \FluxImporter\Admin\MenuRegistrar =>
                new \FluxImporter\Admin\MenuRegistrar(
                    $c->get(\FluxImporter\Admin\MainPageController::class),
                    $c->get(\FluxImporter\Admin\CreateImportPageController::class),
                    $c->get(\FluxImporter\Admin\RunImportPageController::class),
                ),
        );
```

- [ ] **Step 7: Run the tests to verify they pass**

Run: `vendor/bin/phpunit tests/Unit/Admin/`
Expected: PASS, including the two repaired tests.

- [ ] **Step 8: Full gates**

Run: `composer test && composer phpstan && composer style:check`
Expected: all green, ~446 tests.

- [ ] **Step 9: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): register the Run Import menu page

Adds the flux-importer-run submenu and maps its screen hook suffix to a
new run-import webpack entry, yielding handle flux-importer-run-import.
The slug is not a free choice: ImporterRow already links to
admin.php?page=flux-importer-run&importer_id=… and a Slice F test
asserts it.

MenuRegistrar gains a required third constructor parameter, which breaks
the two existing MenuRegistrarTest constructions, so both are updated
here alongside a new assertion for the submenu.
```

Then:

```bash
git add src/Admin/MenuRegistrar.php src/Admin/AssetEnqueuer.php src/Plugin.php tests/Unit/Admin/MenuRegistrarTest.php tests/Unit/Admin/AssetEnqueuerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: Build plumbing and the page stub

**Files:**
- Create: `assets/admin/css/run-import.css`
- Create: `assets/admin/js/run-import/index.js`
- Create: `assets/admin/js/run-import/RunImportPage.jsx`
- Modify: `webpack.config.js:7-11`
- Test: `assets/admin/js/__tests__/RunImportPage.test.jsx`

**Interfaces:**
- Produces: webpack entry `run-import` emitting `build/run-import.js`, `build/run-import.css`, `build/run-import.asset.php`. `RunImportPage` is exported **named** (`export function RunImportPage`), not default. Task 15 replaces its body with the full orchestrator.

**Background.** The CSS file is **required, not optional**: `AssetEnqueuer.php:68-73` enqueues `build/<entry>.css` unconditionally, so an entry that imports no stylesheet produces a 404. Every entry ships its own full Tailwind build — `build/shared.js` is 75 bytes and shares no JS at runtime, so shared modules are duplicated per bundle by design.

This task lands a deliberate stub so the build is independently verifiable before any behaviour exists.

- [ ] **Step 1: Write the failing test**

Create `assets/admin/js/__tests__/RunImportPage.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { RunImportPage } from '../run-import/RunImportPage.jsx';

describe( 'RunImportPage', () => {
	it( 'renders a level-1 heading', () => {
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: /run import/i } )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- RunImportPage`
Expected: FAIL — cannot resolve `../run-import/RunImportPage.jsx`.

- [ ] **Step 3: Create the stylesheet**

Create `assets/admin/css/run-import.css` with exactly the three directives the sibling entry stylesheets use:

```css
@tailwind base;
@tailwind components;
@tailwind utilities;
```

- [ ] **Step 4: Create the page stub**

Create `assets/admin/js/run-import/RunImportPage.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

/**
 * Run Import page root. Task 15 replaces this body with the phase orchestrator.
 */
export function RunImportPage() {
	return (
		<div className="p-6">
			<h1 className="text-2xl font-semibold">
				{ __( 'Run Import', 'flux-importer' ) }
			</h1>
		</div>
	);
}
```

- [ ] **Step 5: Create the entry**

Create `assets/admin/js/run-import/index.js`, matching `main/index.js` exactly:

```js
import { createRoot } from '@wordpress/element';
import { RunImportPage } from './RunImportPage.jsx';
import '../../css/run-import.css';

const root = document.getElementById( 'flux-importer-run' );
if ( root ) {
	createRoot( root ).render( <RunImportPage /> );
}
```

Use `createRoot` from `@wordpress/element`, never from `react-dom`. The null guard is required — the module is also loaded on screens without the mount node.

- [ ] **Step 6: Add the webpack entry**

In `webpack.config.js`, extend `entry`:

```js
	entry: {
		shared: path.resolve( __dirname, 'assets/admin/js/shared/index.js' ),
		main: path.resolve( __dirname, 'assets/admin/js/main/index.js' ),
		'create-import': path.resolve(
			__dirname,
			'assets/admin/js/create-import/index.js'
		),
		'run-import': path.resolve(
			__dirname,
			'assets/admin/js/run-import/index.js'
		),
	},
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- RunImportPage`
Expected: PASS, 1 test.

- [ ] **Step 8: Verify the build emits the entry**

Run: `nvm use 20 && npm run build && ls build/run-import*`
Expected: `build/run-import.js`, `build/run-import.css`, `build/run-import-rtl.css`, `build/run-import.asset.php` all present. Confirm the asset file declares its dependencies:

Run: `cat build/run-import.asset.php`
Expected: a `dependencies` array including at least `react`, `wp-element`, `wp-i18n`.

- [ ] **Step 9: Lint**

Run: `nvm use 20 && npm run lint:js && npm run lint:css`
Expected: both silent.

- [ ] **Step 10: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add the run-import build entry and page stub

Webpack entry, stylesheet, mount and a heading-only RunImportPage so the
build is verifiable before any behaviour lands. Task 15 replaces the
component body with the phase orchestrator.

The stylesheet is required rather than optional: AssetEnqueuer enqueues
build/<entry>.css unconditionally, so an entry importing no CSS would
404.
```

Then:

```bash
git add webpack.config.js assets/admin/css/run-import.css assets/admin/js/run-import/ assets/admin/js/__tests__/RunImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `restClient` carries error data through

**Files:**
- Modify: `assets/admin/js/shared/restClient.js:23-36`
- Test: `assets/admin/js/__tests__/restClient.test.js`

**Interfaces:**
- Produces: the thrown error object gains a fourth field — `{code: string, message: string, status: number, data: object|null}`. Consumed by Tasks 8 and 11.

**Background.** `normalizeError()` currently returns only `{code, message, status}`, discarding `error.data` entirely. Both 422 paths this page depends on deliver their detail as `data.errors[]`:

- `POST importers/{id}/publish` → `validation_failed` with the reasons the importer cannot be published
- `POST import/prepare/{id}` → `invalid_importer` with the same

Without this, those lists can never be rendered and the publish gate can only show a generic message. The change is purely additive, so every existing consumer reading `code`/`message`/`status` is unaffected.

- [ ] **Step 1: Write the failing tests**

Append to `assets/admin/js/__tests__/restClient.test.js` inside the existing `describe`. The file already mocks `@wordpress/api-fetch` as a function with statics and calls `__resetForTests()` in `beforeEach` — reuse that setup; `apiFetch` is the mocked default export already imported at the top of the file.

```jsx
	it( 'carries error data through so validation lists survive', async () => {
		apiFetch.mockRejectedValue( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			data: {
				status: 422,
				errors: [ 'mapping_required', 'unique_field_required' ],
			},
		} );

		await expect( restClient.post( 'importers/x/publish' ) ).rejects.toEqual(
			{
				code: 'validation_failed',
				message: 'Importer is not valid',
				status: 422,
				data: {
					status: 422,
					errors: [ 'mapping_required', 'unique_field_required' ],
				},
			}
		);
	} );

	it( 'normalizes data to null when the error carries none', async () => {
		apiFetch.mockRejectedValue( {
			code: 'importer_not_found',
			message: 'Importer not found',
		} );

		await expect( restClient.get( 'importers/x' ) ).rejects.toEqual( {
			code: 'importer_not_found',
			message: 'Importer not found',
			status: 0,
			data: null,
		} );
	} );

	it( 'still normalizes a thrown non-REST error', async () => {
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await expect( restClient.get( 'importers' ) ).rejects.toEqual( {
			code: 'network_error',
			message: 'offline',
			status: 0,
			data: null,
		} );
	} );
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `nvm use 20 && npm test -- restClient`
Expected: FAIL — received objects lack the `data` key.

- [ ] **Step 3: Extend `normalizeError`**

In `assets/admin/js/shared/restClient.js`, replace the `normalizeError` function body:

```js
function normalizeError( error ) {
	if ( error && typeof error === 'object' && error.code ) {
		return {
			code: String( error.code ),
			message: String( error.message || 'Request failed' ),
			status: Number( error.data?.status || 0 ),
			// Carried through so 422 responses keep their data.errors[] detail.
			data: error.data ?? null,
		};
	}
	return {
		code: 'network_error',
		message:
			error && error.message ? String( error.message ) : 'Network error',
		status: 0,
		data: null,
	};
}
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `nvm use 20 && npm test -- restClient`
Expected: PASS — all cases in the file, including the pre-existing ones.

- [ ] **Step 5: Run the whole JS suite to confirm no consumer regressed**

Run: `nvm use 20 && npm test`
Expected: PASS. Baseline 257 → 261. Any pre-existing test asserting a rejection with `toEqual` on the exact three-field object will now fail — if one does, update it to include `data`, since the additive field is intended.

- [ ] **Step 6: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
fix(slice-l): keep error data on normalized REST errors

normalizeError discarded error.data, so every 422 that carries its
detail as data.errors[] arrived at the UI as a bare message. Both paths
the Run Import page depends on do exactly that: validation_failed from
importers/{id}/publish and invalid_importer from import/prepare, each
listing the reasons an importer cannot run.

Additive — existing consumers read code/message/status and are
unaffected.
```

Then:

```bash
git add assets/admin/js/shared/restClient.js assets/admin/js/__tests__/restClient.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `runDecision.js` — the pure decision module

**Files:**
- Create: `assets/admin/js/run-import/runDecision.js`
- Test: `assets/admin/js/__tests__/runDecision.test.js`

**Interfaces:**
- Produces:
  - `RUN_ACTIONS` — frozen-by-convention object with keys `CONTINUE`, `HALT`, `DONE`, `TRUNCATED`, `ABORT` and matching lowercase string values (`'continue'`, `'halt'`, `'done'`, `'truncated'`, `'abort'`).
  - `decideNext( response, context ) → decision`, where `context` is `{pauseRequested: boolean, lastChunkIndex: number|null, lastOffset: number|null, totalRecords: number}`.
  - Decision shapes: `{action:'continue', chunkIndex, resumeOffset, throttled: boolean, reason: string|null}`, `{action:'halt', chunkIndex, resumeOffset}`, `{action:'done'}`, `{action:'truncated', processed, total}`, `{action:'abort', reason: 'no_progress'|'unknown_status'}`.
- Consumed by Task 9.

**This module has zero imports and performs no I/O.** It is where every ambiguity in the server's responses is resolved, so it is exhaustively table-tested without mocking.

The rules:

| `response.status` | `pauseRequested` | condition | decision |
|---|---|---|---|
| `running` | `false` | — | `continue(next_chunk_index, 0, throttled: false)` |
| `running` | `true` | — | `halt(next_chunk_index, 0)` |
| `paused` | `true` | — | `halt(chunk_index, resume_offset)` |
| `paused` | `false` | offset advanced | `continue(chunk_index, resume_offset, throttled: true, reason)` |
| `paused` | `false` | `lastChunkIndex === chunk_index && lastOffset === resume_offset` | `abort('no_progress')` |
| `completed` | any | `processed >= totalRecords` or `totalRecords === 0` | `done` |
| `completed` | any | `processed < totalRecords` | `truncated(processed, total)` |
| anything else | any | — | `abort('unknown_status')` |

Why each non-obvious rule exists:

- **`no_progress`** — `ChunkedProcessor.php:71-76` guarantees at least one record is processed before the budget check, so a repeated `(chunk_index, resume_offset)` pair means something is broken. `RECREATE_PROMPT.md:870` lists "infinite pause loop at chunk offset 0" as a known bug from the previous version; this is the client-side guard.
- **`truncated`** — `ProcessImportEndpoint.php:111-120` returns an **identical** `{status:'completed'}` body when the queue chunk is merely missing (expired 24h transient, or another tab purged it) as on genuine completion. `processed < total_records` is the only way to tell them apart.
- **`halt` on `running`** — halting at `next_chunk_index` with offset `0` means Resume restarts on a clean chunk boundary.

- [ ] **Step 1: Write the failing test**

Create `assets/admin/js/__tests__/runDecision.test.js`:

```js
import { decideNext, RUN_ACTIONS } from '../run-import/runDecision.js';

const baseContext = {
	pauseRequested: false,
	lastChunkIndex: null,
	lastOffset: null,
	totalRecords: 100,
};

describe( 'decideNext', () => {
	it( 'continues to the next chunk on running', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: 3, resume_offset: 0 },
			baseContext
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex: 3,
			resumeOffset: 0,
			throttled: false,
			reason: null,
		} );
	} );

	it( 'halts on running when a pause was requested', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: 3 },
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.HALT,
			chunkIndex: 3,
			resumeOffset: 0,
		} );
	} );

	it( 'auto-continues a budget pause and reports it as throttled', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 20 }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex: 2,
			resumeOffset: 40,
			throttled: true,
			reason: 'time',
		} );
	} );

	it( 'treats a memory pause the same as a time pause', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'memory',
				chunk_index: 0,
				resume_offset: 10,
			},
			baseContext
		);
		expect( decision.action ).toBe( RUN_ACTIONS.CONTINUE );
		expect( decision.reason ).toBe( 'memory' );
	} );

	it( 'halts a paused response when the user asked to pause', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.HALT,
			chunkIndex: 2,
			resumeOffset: 40,
		} );
	} );

	it( 'aborts when a pause repeats the same chunk and offset', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 40 }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.ABORT,
			reason: 'no_progress',
		} );
	} );

	it( 'does not abort when the same offset appears on a different chunk', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 3,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 40 }
		);
		expect( decision.action ).toBe( RUN_ACTIONS.CONTINUE );
	} );

	it( 'reports done when everything was processed', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 100 } },
			baseContext
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'reports done when more was processed than expected', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 120 } },
			baseContext
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'reports truncated when a completed run fell short', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 40 } },
			baseContext
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.TRUNCATED,
			processed: 40,
			total: 100,
		} );
	} );

	it( 'reports done rather than truncated for an empty source', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 0 } },
			{ ...baseContext, totalRecords: 0 }
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'ignores a pause request once the run has completed', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 100 } },
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'aborts on an unrecognized status instead of looping', () => {
		const decision = decideNext( { status: 'weird' }, baseContext );
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.ABORT,
			reason: 'unknown_status',
		} );
	} );

	it( 'aborts on a missing response', () => {
		expect( decideNext( null, baseContext ).action ).toBe(
			RUN_ACTIONS.ABORT
		);
	} );

	it( 'coerces string counters from the server', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: '4' },
			baseContext
		);
		expect( decision.chunkIndex ).toBe( 4 );
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- runDecision`
Expected: FAIL — cannot resolve `../run-import/runDecision.js`.

- [ ] **Step 3: Write the module**

Create `assets/admin/js/run-import/runDecision.js`:

```js
/**
 * Pure decision logic for the import driver loop. No imports, no I/O.
 *
 * Two server behaviours are resolved here rather than at the call site. The server emits
 * `paused` both for a deliberate user pause and for its own 25s execution budget, and emits an
 * identical `completed` body whether the run genuinely finished or its queue chunk had merely
 * expired. Keeping those judgements in one pure function makes them exhaustively testable.
 */

export const RUN_ACTIONS = {
	CONTINUE: 'continue',
	HALT: 'halt',
	DONE: 'done',
	TRUNCATED: 'truncated',
	ABORT: 'abort',
};

/**
 * Decide what the driver loop should do after a process response.
 *
 * @param {Object}      response                The unwrapped POST import/process payload.
 * @param {Object}      context                 Loop context.
 * @param {boolean}     context.pauseRequested  Whether the user has asked to pause.
 * @param {number|null} context.lastChunkIndex  Chunk index of the previous decision.
 * @param {number|null} context.lastOffset      Resume offset of the previous decision.
 * @param {number}      context.totalRecords    Records the run expects to process.
 * @return {Object} The decision to act on.
 */
export function decideNext( response, context ) {
	const { pauseRequested, lastChunkIndex, lastOffset, totalRecords } =
		context;
	const status = response?.status;

	if ( 'completed' === status ) {
		const processed = Number( response?.stats?.processed ?? 0 );
		const total = Number( totalRecords ?? 0 );
		// The server returns this same body when a queue chunk is merely missing, so a short
		// count is the only signal that the run ended early rather than finishing.
		if ( total > 0 && processed < total ) {
			return { action: RUN_ACTIONS.TRUNCATED, processed, total };
		}
		return { action: RUN_ACTIONS.DONE };
	}

	if ( 'running' === status ) {
		const chunkIndex = Number( response?.next_chunk_index ?? 0 );
		if ( pauseRequested ) {
			// Halt on a chunk boundary so Resume restarts cleanly.
			return { action: RUN_ACTIONS.HALT, chunkIndex, resumeOffset: 0 };
		}
		return {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex,
			resumeOffset: 0,
			throttled: false,
			reason: null,
		};
	}

	if ( 'paused' === status ) {
		const chunkIndex = Number( response?.chunk_index ?? 0 );
		const resumeOffset = Number( response?.resume_offset ?? 0 );
		if ( pauseRequested ) {
			return { action: RUN_ACTIONS.HALT, chunkIndex, resumeOffset };
		}
		// At least one record is processed before the budget check, so an unchanged cursor
		// means the run has stalled rather than throttled.
		if (
			lastChunkIndex === chunkIndex &&
			lastOffset === resumeOffset
		) {
			return { action: RUN_ACTIONS.ABORT, reason: 'no_progress' };
		}
		return {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex,
			resumeOffset,
			throttled: true,
			reason: response?.reason ?? null,
		};
	}

	return { action: RUN_ACTIONS.ABORT, reason: 'unknown_status' };
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- runDecision`
Expected: PASS, 15 tests.

- [ ] **Step 5: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add the pure run-decision module

decideNext resolves the two ambiguities in the process endpoint's
responses. The server emits paused both for a deliberate user pause and
for its own 25s execution budget — conflating them would turn a
10k-record import into dozens of manual Resume clicks, so a budget pause
auto-continues and only an explicit request halts. It also emits an
identical completed body whether the run finished or its queue chunk had
simply expired, so a short processed count reports as truncated rather
than success.

Two guards round it out: a repeated chunk/offset pair aborts rather than
spinning — the infinite-pause-loop failure listed in RECREATE_PROMPT §21
— and an unrecognized status aborts instead of falling through.

No imports and no I/O, so all fifteen cases are table-tested without
mocking.
```

Then:

```bash
git add assets/admin/js/run-import/runDecision.js assets/admin/js/__tests__/runDecision.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `useImportRun` part 1 — load, recovery, publish

**Files:**
- Create: `assets/admin/js/run-import/hooks/useImportRun.js`
- Test: `assets/admin/js/__tests__/useImportRun.test.js`

**Interfaces:**
- Consumes: `restClient` (with `data` on errors, from Task 6); routes `GET importers/{id}`, `GET import/active/{id}` (Task 2), `POST importers/{id}/publish`.
- Produces:
  - `RUN_PHASES` — object with keys `LOADING`, `NO_IMPORTER`, `NOT_FOUND`, `DRAFT`, `IDLE`, `RECOVERED`, `PREPARING`, `RUNNING`, `PAUSED`, `COMPLETED`, `TRUNCATED`, `CANCELLED`, `ERROR` and kebab-case string values (`'loading'`, `'no-importer'`, `'not-found'`, `'draft'`, `'idle'`, `'recovered'`, `'preparing'`, `'running'`, `'paused'`, `'completed'`, `'truncated'`, `'cancelled'`, `'error'`).
  - `useImportRun( importerId )` returning `{phase, importer, stats, totalRecords, totalChunks, reconciliation, error, validationErrors, isPublishing, publish}`. **Task 9 extends this same return object** with `throttle`, `canResume`, `start`, `pause`, `resume`, `cancel`.
- Consumed by Tasks 9–15.

**Background.** This half owns everything before a run starts: resolving the importer, discovering an in-flight run, and publishing a draft. The publish gate is what makes the whole slice work — `ImportersEndpoint::create` hard-forces `status: 'draft'` (`:67`) and `PrepareImportEndpoint` requires `'published'` (`:56`), so without publish every importer the wizard can produce is unrunnable.

A recovered run **always waits for an explicit Resume**. A page load must never silently restart an import, and after a reload a `paused` log is indistinguishable from a budget pause anyway.

On a failed publish the phase deliberately stays `draft` so the gate remains on screen with its validation list, rather than swapping to a bare error panel.

- [ ] **Step 1: Write the failing test**

Create `assets/admin/js/__tests__/useImportRun.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
		post: jest.fn(),
	},
} ) );

import { act, renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import {
	RUN_PHASES,
	useImportRun,
} from '../run-import/hooks/useImportRun.js';

const DRAFT = { id: 'imp-1', name: 'Products', status: 'draft' };
const PUBLISHED = { id: 'imp-1', name: 'Products', status: 'published' };

/**
 * Route GET calls by path so tests do not depend on call ordering.
 *
 * @param {Object} map Path fragment to resolved value.
 */
function mockGets( map ) {
	restClient.get.mockImplementation( ( path ) => {
		if ( path.startsWith( 'importers/' ) ) {
			return Promise.resolve( map.importer );
		}
		if ( path.startsWith( 'import/active/' ) ) {
			return Promise.resolve( map.active ?? null );
		}
		return Promise.reject( { code: 'unexpected', message: path, status: 0, data: null } );
	} );
}

describe( 'useImportRun — load, recovery, publish', () => {
	beforeEach( () => {
		restClient.get.mockReset();
		restClient.post.mockReset();
	} );

	it( 'reports no-importer when no id is supplied', async () => {
		const { result } = renderHook( () => useImportRun( '' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.NO_IMPORTER )
		);
		expect( restClient.get ).not.toHaveBeenCalled();
	} );

	it( 'lands on draft for an unpublished importer with no active run', async () => {
		mockGets( { importer: DRAFT } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);
		expect( result.current.importer.name ).toBe( 'Products' );
	} );

	it( 'lands on idle for a published importer with no active run', async () => {
		mockGets( { importer: PUBLISHED } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.IDLE )
		);
	} );

	it( 'recovers an in-flight run with its cursor and counters', async () => {
		mockGets( {
			importer: PUBLISHED,
			active: {
				log_id: 12,
				status: 'paused',
				total_records: 75,
				total_chunks: 2,
				chunk_index: 1,
				resume_offset: 40,
				stats: {
					processed: 40,
					created: 30,
					updated: 10,
					reconciliation: { removed: 2, restored: 1 },
				},
				started_at: '2026-07-30 10:00:00',
			},
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.RECOVERED )
		);
		expect( result.current.totalRecords ).toBe( 75 );
		expect( result.current.totalChunks ).toBe( 2 );
		expect( result.current.stats.processed ).toBe( 40 );
		expect( result.current.reconciliation ).toEqual( {
			removed: 2,
			restored: 1,
		} );
	} );

	it( 'reports not-found on a 404', async () => {
		restClient.get.mockRejectedValue( {
			code: 'importer_not_found',
			message: 'Importer not found',
			status: 404,
			data: null,
		} );
		const { result } = renderHook( () => useImportRun( 'nope' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.NOT_FOUND )
		);
	} );

	it( 'reports error on a non-404 load failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'network_error',
			message: 'offline',
			status: 0,
			data: null,
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.ERROR )
		);
		expect( result.current.error.message ).toBe( 'offline' );
	} );

	it( 'moves draft to idle after a successful publish', async () => {
		mockGets( { importer: DRAFT } );
		restClient.post.mockResolvedValue( { id: 'imp-1' } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);

		await act( async () => {
			await result.current.publish();
		} );

		expect( restClient.post ).toHaveBeenCalledWith(
			'importers/imp-1/publish'
		);
		expect( result.current.phase ).toBe( RUN_PHASES.IDLE );
		expect( result.current.importer.status ).toBe( 'published' );
	} );

	it( 'surfaces validation reasons and stays on draft when publish is rejected', async () => {
		mockGets( { importer: DRAFT } );
		restClient.post.mockRejectedValue( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			status: 422,
			data: { status: 422, errors: [ 'mapping_required' ] },
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);

		await act( async () => {
			await result.current.publish();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.DRAFT );
		expect( result.current.validationErrors ).toEqual( [
			'mapping_required',
		] );
		expect( result.current.isPublishing ).toBe( false );
	} );

	it( 'does not update state after unmount', async () => {
		let resolveImporter;
		restClient.get.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					resolveImporter = resolve;
				} )
		);
		const errorSpy = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );

		const { unmount } = renderHook( () => useImportRun( 'imp-1' ) );
		unmount();
		await act( async () => {
			resolveImporter( PUBLISHED );
		} );

		expect( errorSpy ).not.toHaveBeenCalled();
		errorSpy.mockRestore();
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- useImportRun`
Expected: FAIL — cannot resolve `../run-import/hooks/useImportRun.js`.

- [ ] **Step 3: Write the hook**

Create `assets/admin/js/run-import/hooks/useImportRun.js`:

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

export const RUN_PHASES = {
	LOADING: 'loading',
	NO_IMPORTER: 'no-importer',
	NOT_FOUND: 'not-found',
	DRAFT: 'draft',
	IDLE: 'idle',
	RECOVERED: 'recovered',
	PREPARING: 'preparing',
	RUNNING: 'running',
	PAUSED: 'paused',
	COMPLETED: 'completed',
	TRUNCATED: 'truncated',
	CANCELLED: 'cancelled',
	ERROR: 'error',
};

/**
 * Drives a chunked import run for one importer.
 *
 * @param {string} importerId Importer UUID, or an empty string when none is selected.
 * @return {Object} Run state and actions.
 */
export function useImportRun( importerId ) {
	const [ phase, setPhase ] = useState( RUN_PHASES.LOADING );
	const [ importer, setImporter ] = useState( null );
	const [ stats, setStats ] = useState( null );
	const [ totalRecords, setTotalRecords ] = useState( 0 );
	const [ totalChunks, setTotalChunks ] = useState( 0 );
	const [ reconciliation, setReconciliation ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ isPublishing, setIsPublishing ] = useState( false );

	// Blocks every setState once the component is gone. Distinct from the abort flag added in
	// Task 9 — a user cancelling is still watching the page and must still see state change.
	const unmountedRef = useRef( false );
	const cursorRef = useRef( null );
	// The loop reads the record total from a ref; state would be stale inside its closure.
	const totalRecordsRef = useRef( 0 );

	useEffect( () => {
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const applyActiveRun = useCallback( ( active ) => {
		const total = Number( active.total_records ?? 0 );
		totalRecordsRef.current = total;
		cursorRef.current = {
			chunkIndex: Number( active.chunk_index ?? 0 ),
			resumeOffset: Number( active.resume_offset ?? 0 ),
		};
		setTotalRecords( total );
		setTotalChunks( Number( active.total_chunks ?? 0 ) );
		setStats( active.stats ?? null );
		setReconciliation( active.stats?.reconciliation ?? null );
		// Never auto-start: a recovered run always waits for an explicit Resume.
		setPhase( RUN_PHASES.RECOVERED );
	}, [] );

	const load = useCallback( async () => {
		try {
			const row = await restClient.get( `importers/${ importerId }` );
			if ( unmountedRef.current ) {
				return;
			}
			setImporter( row );
			const active = await restClient.get(
				`import/active/${ importerId }`
			);
			if ( unmountedRef.current ) {
				return;
			}
			if ( active ) {
				applyActiveRun( active );
				return;
			}
			setPhase(
				'published' === row?.status
					? RUN_PHASES.IDLE
					: RUN_PHASES.DRAFT
			);
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			if ( 404 === err?.status ) {
				setPhase( RUN_PHASES.NOT_FOUND );
				return;
			}
			setError( err );
			setPhase( RUN_PHASES.ERROR );
		}
	}, [ importerId, applyActiveRun ] );

	useEffect( () => {
		if ( ! importerId ) {
			setPhase( RUN_PHASES.NO_IMPORTER );
			return;
		}
		load();
	}, [ importerId, load ] );

	const publish = useCallback( async () => {
		setIsPublishing( true );
		setError( null );
		setValidationErrors( [] );
		try {
			await restClient.post( `importers/${ importerId }/publish` );
			if ( unmountedRef.current ) {
				return;
			}
			setImporter( ( prev ) =>
				prev ? { ...prev, status: 'published' } : prev
			);
			setPhase( RUN_PHASES.IDLE );
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			setError( err );
			const reasons = err?.data?.errors;
			setValidationErrors( Array.isArray( reasons ) ? reasons : [] );
			// Stay on DRAFT so the gate keeps its validation list on screen.
		} finally {
			if ( ! unmountedRef.current ) {
				setIsPublishing( false );
			}
		}
	}, [ importerId ] );

	return {
		phase,
		importer,
		stats,
		totalRecords,
		totalChunks,
		reconciliation,
		error,
		validationErrors,
		isPublishing,
		publish,
	};
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- useImportRun`
Expected: PASS, 9 tests.

- [ ] **Step 5: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): useImportRun load, recovery and publish

Resolves the importer, discovers any in-flight run via
GET import/active, and publishes a draft.

Publish is what makes the slice work rather than an extra: create hard-
forces status draft and prepare requires published, so without it every
importer the wizard can produce is unrunnable. A rejected publish keeps
the phase on draft so the gate stays on screen with the server's
validation reasons instead of collapsing into a bare error.

A recovered run always waits for an explicit Resume — a page load must
never silently restart an import, and after a reload a paused log is
indistinguishable from a budget pause.

The record total is mirrored into a ref because the driver loop added in
the next commit reads it from inside a closure, where state would be
stale.
```

Then:

```bash
git add assets/admin/js/run-import/hooks/useImportRun.js assets/admin/js/__tests__/useImportRun.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: `useImportRun` part 2 — the driver loop and controls

**Files:**
- Modify: `assets/admin/js/run-import/hooks/useImportRun.js`
- Test: `assets/admin/js/__tests__/useImportRun.test.js` (append a second `describe`)

**Interfaces:**
- Consumes: `decideNext` / `RUN_ACTIONS` from Task 7; `RUN_PHASES` and all refs from Task 8; routes `POST import/prepare/{id}`, `POST import/process`, `POST import/pause|resume|cancel/{id}`.
- Produces: the return object gains `throttle` (`{reason: string|null, atRecord: number}|null`), `canResume` (`boolean`), and actions `start()`, `pause()`, `resume()`, `cancel()`. Consumed by Tasks 12–15.

**The three refs must stay distinct.** Collapsing any two breaks a real case:

| Ref | Set by | Effect |
|---|---|---|
| `unmountedRef` | unmount cleanup (Task 8) | blocks **every** `setState`; loop exits silently |
| `pauseRequestedRef` | `pause()` | loop halts at the next decision point; `setState` still runs |
| `abortedRef` | `cancel()` | loop exits immediately; `setState` still runs |

`abortedRef` cannot be `unmountedRef`. A user cancelling is still looking at the page, so the run must be able to set `phase: 'cancelled'` and render its summary — whereas after unmount no `setState` may fire at all. Slices H–K only ever needed the unmount guard, so this is the one place that established pattern has to grow rather than be copied.

Other required behaviours:

- **No delay between `process` calls.** The server's own 25s budget check paces the run.
- **Never two calls in flight.** `loopRunningRef` guards re-entry; the loop is a single `async` function awaiting sequentially.
- **`resume_offset` is required on every call, including the first** — send `0` explicitly or the endpoint 400s with `missing_offset`.
- **409 `run_in_progress` on prepare routes into recovery.** This is exactly what a second tab or a stale page hits; re-reading `import/active` turns a dead end into a resume.
- **`for ( ;; )`, never `while ( true )`** — ESLint's `no-constant-condition` rejects the latter.

- [ ] **Step 1: Write the failing test**

Append a second `describe` block to `assets/admin/js/__tests__/useImportRun.test.js`. Reuse the existing `mockGets` helper and `PUBLISHED` constant already in the file.

```js
describe( 'useImportRun — driver loop and controls', () => {
	beforeEach( () => {
		restClient.get.mockReset();
		restClient.post.mockReset();
	} );

	/**
	 * Queue POST responses by path: prepare once, then process in order.
	 *
	 * @param {Object} options          Options.
	 * @param {Object} options.prepare  Prepare payload.
	 * @param {Array}  options.process  Sequential process payloads.
	 */
	function mockRun( { prepare, process } ) {
		const queue = [ ...process ];
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( prepare );
			}
			if ( 'import/process' === path ) {
				return Promise.resolve( queue.shift() );
			}
			return Promise.resolve( { status: 'ok' } );
		} );
	}

	async function readyToRun() {
		mockGets( { importer: PUBLISHED } );
		const rendered = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( rendered.result.current.phase ).toBe( RUN_PHASES.IDLE )
		);
		return rendered;
	}

	it( 'drives a two-chunk run to completion', async () => {
		mockRun( {
			prepare: {
				log_id: 5,
				total_records: 4,
				total_chunks: 2,
				reconciliation: { removed: 0, restored: 0 },
			},
			process: [
				{
					status: 'running',
					next_chunk_index: 1,
					resume_offset: 0,
					stats: { processed: 2, created: 2 },
				},
				{
					status: 'completed',
					stats: { processed: 4, created: 4 },
				},
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( result.current.stats.processed ).toBe( 4 );
		expect( result.current.totalRecords ).toBe( 4 );
		expect( restClient.post ).toHaveBeenCalledWith( 'import/process', {
			importer_id: 'imp-1',
			chunk_index: 0,
			resume_offset: 0,
		} );
	} );

	it( 'auto-continues a budget pause without a click and reports throttling', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 1 },
			process: [
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 2,
					stats: { processed: 2 },
				},
				{ status: 'completed', stats: { processed: 4 } },
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		// three POSTs: prepare, the throttled chunk, then the continuation
		expect( restClient.post ).toHaveBeenCalledTimes( 3 );
		expect( result.current.throttle ).toBeNull();
	} );

	it( 'reports truncated when a completed run fell short', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 10, total_chunks: 1 },
			process: [ { status: 'completed', stats: { processed: 3 } } ],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.TRUNCATED );
	} );

	it( 'aborts when the cursor stops advancing', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 99, total_chunks: 1 },
			process: [
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 7,
					stats: { processed: 7 },
				},
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 7,
					stats: { processed: 7 },
				},
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.error.code ).toBe( 'no_progress' );
	} );

	it( 'halts on pause and can resume from the stored cursor', async () => {
		const { result } = await readyToRun();
		let processCalls = 0;
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 5,
					total_records: 4,
					total_chunks: 2,
				} );
			}
			if ( 'import/process' === path ) {
				processCalls += 1;
				if ( 1 === processCalls ) {
					// The user clicks Pause while chunk 0 is still in flight. pause() mutates
					// its ref synchronously, so the loop observes it on this very response —
					// deterministic without any timing games. Pausing BEFORE start() would
					// not work: start() clears a stale request by design.
					result.current.pause();
					return Promise.resolve( {
						status: 'running',
						next_chunk_index: 1,
						resume_offset: 0,
						stats: { processed: 2 },
					} );
				}
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 4 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.PAUSED );
		expect( result.current.canResume ).toBe( true );
		expect( restClient.post ).toHaveBeenCalledWith(
			'import/pause/imp-1'
		);

		await act( async () => {
			await result.current.resume();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( restClient.post ).toHaveBeenCalledWith(
			'import/resume/imp-1'
		);
	} );

	it( 'does not carry a stale pause request into the next run', async () => {
		const { result } = await readyToRun();
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 6,
					total_records: 2,
					total_chunks: 1,
				} );
			}
			if ( 'import/process' === path ) {
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 2 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		// Pause, then cancel, then start fresh — the earlier request must not halt this run.
		await act( async () => {
			await result.current.pause();
		} );
		await act( async () => {
			await result.current.cancel();
		} );
		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
	} );

	it( 'reaches cancelled with its counters intact', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 1 },
			process: [ { status: 'completed', stats: { processed: 4 } } ],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.cancel();
		} );

		// abortedRef must not be the unmount guard, or this state change never lands.
		expect( result.current.phase ).toBe( RUN_PHASES.CANCELLED );
		expect( restClient.post ).toHaveBeenCalledWith(
			'import/cancel/imp-1'
		);
	} );

	it( 'routes a 409 on prepare into recovery', async () => {
		mockGets( {
			importer: PUBLISHED,
			active: {
				log_id: 9,
				status: 'paused',
				total_records: 50,
				total_chunks: 1,
				chunk_index: 0,
				resume_offset: 20,
				stats: { processed: 20 },
			},
		} );
		const rendered = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( rendered.result.current.phase ).toBe(
				RUN_PHASES.RECOVERED
			)
		);

		restClient.post.mockRejectedValue( {
			code: 'run_in_progress',
			message: 'A run is already pending, running, or paused',
			status: 409,
			data: null,
		} );

		await act( async () => {
			await rendered.result.current.start();
		} );

		expect( rendered.result.current.phase ).toBe( RUN_PHASES.RECOVERED );
		expect( rendered.result.current.totalRecords ).toBe( 50 );
	} );

	it( 'falls back to draft when prepare reports the importer is not publishable', async () => {
		const { result } = await readyToRun();
		restClient.post.mockRejectedValue( {
			code: 'not_publishable',
			message: 'Importer must be published before running',
			status: 400,
			data: null,
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.DRAFT );
	} );

	it( 'surfaces prepare validation reasons', async () => {
		const { result } = await readyToRun();
		restClient.post.mockRejectedValue( {
			code: 'invalid_importer',
			message: 'Importer is not valid',
			status: 422,
			data: { status: 422, errors: [ 'mapping_required' ] },
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.validationErrors ).toEqual( [
			'mapping_required',
		] );
	} );

	it( 'keeps counters and offers resume when a process call throws', async () => {
		let call = 0;
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 5,
					total_records: 10,
					total_chunks: 3,
				} );
			}
			if ( 'import/process' === path ) {
				call += 1;
				if ( 1 === call ) {
					return Promise.resolve( {
						status: 'running',
						next_chunk_index: 1,
						resume_offset: 0,
						stats: { processed: 4 },
					} );
				}
				return Promise.reject( {
					code: 'network_error',
					message: 'offline',
					status: 0,
					data: null,
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.stats.processed ).toBe( 4 );
		expect( result.current.canResume ).toBe( true );
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- useImportRun`
Expected: FAIL — `result.current.start is not a function`.

- [ ] **Step 3: Add the imports and the new refs**

In `assets/admin/js/run-import/hooks/useImportRun.js`, extend the imports:

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { restClient } from '../../shared/restClient.js';
import { decideNext, RUN_ACTIONS } from '../runDecision.js';
```

Add the abort-reason copy map directly below `RUN_PHASES`:

```js
const ABORT_MESSAGES = {
	no_progress: __(
		'The run stopped making progress and was halted to avoid looping.',
		'flux-importer'
	),
	unknown_status: __(
		'The server returned an unrecognized run status.',
		'flux-importer'
	),
};
```

Add two state values beside the existing ones:

```js
	const [ throttle, setThrottle ] = useState( null );
	const [ canResume, setCanResume ] = useState( false );
```

Add the two remaining refs beside `unmountedRef`:

```js
	// Halts the loop at the next decision point. Not the unmount guard: setState must still run.
	const pauseRequestedRef = useRef( false );
	// Stops the loop immediately on cancel. Also NOT the unmount guard — a cancelling user is
	// still watching the page and must see phase 'cancelled' and its summary.
	const abortedRef = useRef( false );
	const loopRunningRef = useRef( false );
```

- [ ] **Step 4: Add the driver loop**

Insert after `applyActiveRun` and before `load`:

```js
	const storeCursor = useCallback( ( chunkIndex, resumeOffset ) => {
		cursorRef.current = { chunkIndex, resumeOffset };
		setCanResume( true );
	}, [] );

	const runLoop = useCallback( async () => {
		if ( loopRunningRef.current ) {
			return;
		}
		loopRunningRef.current = true;
		let lastChunkIndex = null;
		let lastOffset = null;
		try {
			for ( ;; ) {
				if ( abortedRef.current || unmountedRef.current ) {
					return;
				}
				const cursor = cursorRef.current ?? {
					chunkIndex: 0,
					resumeOffset: 0,
				};
				let response;
				try {
					response = await restClient.post( 'import/process', {
						importer_id: importerId,
						chunk_index: cursor.chunkIndex,
						// Required even on the first call; the endpoint 400s without it.
						resume_offset: cursor.resumeOffset,
					} );
				} catch ( err ) {
					if ( abortedRef.current || unmountedRef.current ) {
						return;
					}
					// Keep the cursor so the run can be resumed from where it broke.
					setError( err );
					setThrottle( null );
					setPhase( RUN_PHASES.ERROR );
					return;
				}
				if ( abortedRef.current || unmountedRef.current ) {
					return;
				}
				if ( response?.stats ) {
					setStats( response.stats );
				}

				const decision = decideNext( response, {
					pauseRequested: pauseRequestedRef.current,
					lastChunkIndex,
					lastOffset,
					totalRecords: totalRecordsRef.current,
				} );

				if ( RUN_ACTIONS.CONTINUE === decision.action ) {
					lastChunkIndex = decision.chunkIndex;
					lastOffset = decision.resumeOffset;
					storeCursor( decision.chunkIndex, decision.resumeOffset );
					setThrottle(
						decision.throttled
							? {
									reason: decision.reason,
									atRecord: decision.resumeOffset,
							  }
							: null
					);
					continue;
				}

				setThrottle( null );

				if ( RUN_ACTIONS.HALT === decision.action ) {
					storeCursor( decision.chunkIndex, decision.resumeOffset );
					setPhase( RUN_PHASES.PAUSED );
					return;
				}
				if ( RUN_ACTIONS.DONE === decision.action ) {
					cursorRef.current = null;
					setCanResume( false );
					setPhase( RUN_PHASES.COMPLETED );
					return;
				}
				if ( RUN_ACTIONS.TRUNCATED === decision.action ) {
					cursorRef.current = null;
					setCanResume( false );
					setPhase( RUN_PHASES.TRUNCATED );
					return;
				}
				setError( {
					code: decision.reason,
					message:
						ABORT_MESSAGES[ decision.reason ] ??
						__( 'The run could not continue.', 'flux-importer' ),
					status: 0,
					data: null,
				} );
				setPhase( RUN_PHASES.ERROR );
				return;
			}
		} finally {
			loopRunningRef.current = false;
		}
	}, [ importerId, storeCursor ] );
```

- [ ] **Step 5: Add `start`, `pause`, `resume` and `cancel`**

Insert after `publish`:

```js
	const start = useCallback( async () => {
		setError( null );
		setValidationErrors( [] );
		setThrottle( null );
		abortedRef.current = false;
		// A stale pause request from an earlier run must not halt this one after chunk 0.
		pauseRequestedRef.current = false;
		setPhase( RUN_PHASES.PREPARING );
		let prepared;
		try {
			prepared = await restClient.post(
				`import/prepare/${ importerId }`
			);
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			if ( 'not_publishable' === err?.code ) {
				setPhase( RUN_PHASES.DRAFT );
				return;
			}
			if ( 'run_in_progress' === err?.code ) {
				// A second tab or a stale page. Re-read the run rather than dead-ending.
				try {
					const active = await restClient.get(
						`import/active/${ importerId }`
					);
					if ( unmountedRef.current ) {
						return;
					}
					if ( active ) {
						applyActiveRun( active );
						return;
					}
				} catch {
					// Fall through to the generic error below.
				}
				if ( unmountedRef.current ) {
					return;
				}
			}
			setError( err );
			const reasons = err?.data?.errors;
			setValidationErrors( Array.isArray( reasons ) ? reasons : [] );
			setPhase( RUN_PHASES.ERROR );
			return;
		}

		if ( unmountedRef.current ) {
			return;
		}
		const total = Number( prepared?.total_records ?? 0 );
		totalRecordsRef.current = total;
		setTotalRecords( total );
		setTotalChunks( Number( prepared?.total_chunks ?? 0 ) );
		setReconciliation( prepared?.reconciliation ?? null );
		setStats( null );
		storeCursor( 0, 0 );
		setPhase( RUN_PHASES.RUNNING );
		await runLoop();
	}, [ importerId, applyActiveRun, runLoop, storeCursor ] );

	const pause = useCallback( async () => {
		// Set first: the in-flight loop reads the ref, so a click lands immediately.
		pauseRequestedRef.current = true;
		try {
			await restClient.post( `import/pause/${ importerId }` );
		} catch {
			// Pause is advisory server-side; the loop halts regardless of this call.
		}
	}, [ importerId ] );

	const resume = useCallback( async () => {
		pauseRequestedRef.current = false;
		abortedRef.current = false;
		setError( null );
		try {
			await restClient.post( `import/resume/${ importerId }` );
		} catch {
			// Non-fatal: process flips the log back to running anyway.
		}
		if ( unmountedRef.current ) {
			return;
		}
		setPhase( RUN_PHASES.RUNNING );
		await runLoop();
	}, [ importerId, runLoop ] );

	const cancel = useCallback( async () => {
		abortedRef.current = true;
		try {
			await restClient.post( `import/cancel/${ importerId }` );
		} catch ( err ) {
			if ( ! unmountedRef.current ) {
				setError( err );
			}
		}
		if ( unmountedRef.current ) {
			return;
		}
		cursorRef.current = null;
		setCanResume( false );
		setThrottle( null );
		setPhase( RUN_PHASES.CANCELLED );
	}, [ importerId ] );
```

- [ ] **Step 6: Extend the return object**

```js
	return {
		phase,
		importer,
		stats,
		totalRecords,
		totalChunks,
		reconciliation,
		throttle,
		error,
		validationErrors,
		canResume,
		isPublishing,
		publish,
		start,
		pause,
		resume,
		cancel,
	};
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- useImportRun`
Expected: PASS, 20 tests across both describes.

- [ ] **Step 8: Run the whole JS suite**

Run: `nvm use 20 && npm test`
Expected: PASS.

- [ ] **Step 9: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): useImportRun driver loop and run controls

Adds start/pause/resume/cancel and the sequential loop that drives
import/process to completion. Progress needs no polling: every process
response already carries accumulated stats, so the loop is itself the
feed.

Three refs, deliberately distinct. unmountedRef blocks every setState.
pauseRequestedRef halts the loop at the next decision point.
abortedRef stops it immediately on cancel. abortedRef must not be the
unmount guard — a cancelling user is still watching the page, so the run
has to reach phase 'cancelled' and render its summary, whereas after
unmount no state may change at all. Slices H–K only ever needed the
unmount guard, so this is where that pattern grows.

Pause is advisory server-side: ProcessImportEndpoint unconditionally
writes status running, so the pause and resume calls are best-effort
bookkeeping and the loop's own flag is what actually stops it.

A 409 run_in_progress on prepare re-reads import/active and drops into
recovery, which is exactly what a second tab or a stale page hits.
```

Then:

```bash
git add assets/admin/js/run-import/hooks/useImportRun.js assets/admin/js/__tests__/useImportRun.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: `RunHeader` and `ImporterPicker`

**Files:**
- Create: `assets/admin/js/run-import/components/RunHeader.jsx`
- Create: `assets/admin/js/run-import/components/ImporterPicker.jsx`
- Test: `assets/admin/js/__tests__/RunHeader.test.jsx`, `assets/admin/js/__tests__/ImporterPicker.test.jsx`

**Interfaces:**
- Consumes: `formatEntityType`, `formatSourceType`, `getStatusChipClasses` from `assets/admin/js/shared/formatters.js`; `useImporters` from `assets/admin/js/shared/useImporters.js` returning `{importers, isLoading, error, refetch, deleteImporter}`.
- Produces: `RunHeader({ importer })` and `ImporterPicker()`, both named exports. Consumed by Task 15.

**`RunHeader` renders an `<h2>`, not an `<h1>`.** `RunImportPage` owns the single page-level `<h1>` ("Run Import"), so a second `<h1>` here would give the page two top-level headings.

`ImporterPicker` navigates via the same deep link `ImporterRow.jsx:9-11` already uses, so the picked and deep-linked paths converge on one code path. It lists **all** importers including drafts — selecting a draft lands on the publish gate, which is the intended route.

- [ ] **Step 1: Write the failing tests**

Create `assets/admin/js/__tests__/RunHeader.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { RunHeader } from '../run-import/components/RunHeader.jsx';

const importer = {
	id: 'imp-1',
	name: 'Products from API',
	source_type: 'api',
	entity_type: 'post',
	status: 'published',
};

describe( 'RunHeader', () => {
	it( 'renders the importer name as a level-2 heading', () => {
		render( <RunHeader importer={ importer } /> );
		expect(
			screen.getByRole( 'heading', {
				level: 2,
				name: /products from api/i,
			} )
		).toBeInTheDocument();
	} );

	it( 'renders source, entity and status chips', () => {
		render( <RunHeader importer={ importer } /> );
		expect( screen.getByText( /^published$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /api/i ) ).toBeInTheDocument();
	} );

	it( 'falls back to a placeholder when the importer has no name', () => {
		render( <RunHeader importer={ { ...importer, name: '' } } /> );
		expect(
			screen.getByRole( 'heading', { level: 2, name: /untitled/i } )
		).toBeInTheDocument();
	} );

	it( 'renders nothing without an importer', () => {
		const { container } = render( <RunHeader importer={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
```

Create `assets/admin/js/__tests__/ImporterPicker.test.jsx`:

```jsx
jest.mock( '../shared/useImporters.js', () => ( {
	__esModule: true,
	useImporters: jest.fn(),
} ) );

import { render, screen } from '@testing-library/react';
import { ImporterPicker } from '../run-import/components/ImporterPicker.jsx';
import { useImporters } from '../shared/useImporters.js';

describe( 'ImporterPicker', () => {
	beforeEach( () => {
		useImporters.mockReset();
	} );

	it( 'shows a loading message while fetching', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: true,
			error: null,
		} );
		render( <ImporterPicker /> );
		expect( screen.getByText( /loading importers/i ) ).toBeInTheDocument();
	} );

	it( 'shows an alert when loading fails', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: { code: 'network_error', message: 'offline', status: 0 },
		} );
		render( <ImporterPicker /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /offline/i );
	} );

	it( 'points at the wizard when there are no importers', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: null,
		} );
		render( <ImporterPicker /> );
		expect(
			screen.getByRole( 'link', { name: /create/i } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer-create' );
	} );

	it( 'links each importer to its own run page and shows its status', () => {
		useImporters.mockReturnValue( {
			importers: [
				{ id: 'imp-1', name: 'Products', status: 'published' },
				{ id: 'imp-2', name: 'Staff', status: 'draft' },
			],
			isLoading: false,
			error: null,
		} );
		render( <ImporterPicker /> );

		expect(
			screen.getByRole( 'link', { name: /products/i } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-run&importer_id=imp-1'
		);
		expect(
			screen.getByRole( 'link', { name: /staff/i } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-run&importer_id=imp-2'
		);
		expect( screen.getByText( /^draft$/i ) ).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `nvm use 20 && npm test -- RunHeader ImporterPicker`
Expected: FAIL — modules cannot be resolved.

- [ ] **Step 3: Write `RunHeader`**

Create `assets/admin/js/run-import/components/RunHeader.jsx`:

```jsx
import { __ } from '@wordpress/i18n';
import {
	formatEntityType,
	formatSourceType,
	getStatusChipClasses,
} from '../../shared/formatters.js';

/**
 * Identity strip for the importer being run.
 *
 * @param {Object} props          Props.
 * @param {Object} props.importer Importer row, or null while loading.
 */
export function RunHeader( { importer } ) {
	if ( ! importer ) {
		return null;
	}

	return (
		<header className="mb-6 border-b border-gray-200 pb-4">
			<h2 className="text-xl font-semibold">
				{ importer.name || __( 'Untitled importer', 'flux-importer' ) }
			</h2>
			<div className="mt-2 flex items-center gap-2">
				<Chip>{ formatSourceType( importer.source_type ) }</Chip>
				<Chip>{ formatEntityType( importer.entity_type ) }</Chip>
				<span
					className={ `inline-flex rounded px-2 py-1 text-xs font-medium ${ getStatusChipClasses(
						importer.status
					) }` }
				>
					{ importer.status }
				</span>
			</div>
		</header>
	);
}

function Chip( { children } ) {
	return (
		<span className="inline-flex rounded bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700">
			{ children }
		</span>
	);
}
```

- [ ] **Step 4: Write `ImporterPicker`**

Create `assets/admin/js/run-import/components/ImporterPicker.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';
import { getStatusChipClasses } from '../../shared/formatters.js';
import { useImporters } from '../../shared/useImporters.js';

/**
 * Shown when the page loads without an importer_id — straight from the admin menu.
 *
 * Selecting navigates to the same deep link the importer list already uses, so the picked and
 * deep-linked paths converge. Drafts are listed too; choosing one lands on the publish gate.
 */
export function ImporterPicker() {
	const { importers, isLoading, error } = useImporters();

	if ( isLoading ) {
		return <p>{ __( 'Loading importers…', 'flux-importer' ) }</p>;
	}

	if ( error ) {
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-4 text-red-700"
			>
				<p>
					{ sprintf(
						/* translators: %s: error message from the server. */
						__(
							'Could not load importers: %s',
							'flux-importer'
						),
						error.message
					) }
				</p>
			</div>
		);
	}

	if ( 0 === importers.length ) {
		return (
			<div className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
				<p className="text-gray-600">
					{ __(
						'There are no importers to run yet.',
						'flux-importer'
					) }
				</p>
				<a
					href="admin.php?page=flux-importer-create"
					className="mt-4 inline-block rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Create an importer', 'flux-importer' ) }
				</a>
			</div>
		);
	}

	return (
		<div className="rounded-lg border border-gray-200 bg-gray-50 p-5">
			<h2 className="text-lg font-semibold">
				{ __( 'Choose an importer to run', 'flux-importer' ) }
			</h2>
			<ul className="mt-4 flex flex-col gap-2">
				{ importers.map( ( importer ) => (
					<li
						key={ importer.id }
						className="flex items-center justify-between rounded border border-gray-200 bg-white px-4 py-3"
					>
						<a
							href={ `admin.php?page=flux-importer-run&importer_id=${ encodeURIComponent(
								importer.id
							) }` }
							className="font-medium text-blue-600 hover:underline"
						>
							{ importer.name ||
								__( 'Untitled importer', 'flux-importer' ) }
						</a>
						<span
							className={ `inline-flex rounded px-2 py-1 text-xs font-medium ${ getStatusChipClasses(
								importer.status
							) }` }
						>
							{ importer.status }
						</span>
					</li>
				) ) }
			</ul>
		</div>
	);
}
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `nvm use 20 && npm test -- RunHeader ImporterPicker`
Expected: PASS, 9 tests.

- [ ] **Step 6: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add RunHeader and ImporterPicker

RunHeader is the importer identity strip, reusing the shared formatters
and status-chip classes. It renders an h2 because RunImportPage owns the
page-level h1.

ImporterPicker covers arriving from the admin menu with no importer_id.
It navigates using the same deep link the importer list already emits, so
the picked and deep-linked paths converge on one code path, and it lists
drafts as well — choosing one lands on the publish gate, which is the
intended route.
```

Then:

```bash
git add assets/admin/js/run-import/components/RunHeader.jsx assets/admin/js/run-import/components/ImporterPicker.jsx assets/admin/js/__tests__/RunHeader.test.jsx assets/admin/js/__tests__/ImporterPicker.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: `PublishGate`

**Files:**
- Create: `assets/admin/js/run-import/components/PublishGate.jsx`
- Test: `assets/admin/js/__tests__/PublishGate.test.jsx`

**Interfaces:**
- Produces: `PublishGate({ onPublish, isPublishing, validationErrors, error })` — named export. `onPublish` takes no arguments. `validationErrors` is `string[]`. `error` is the normalized `{code, message, status, data}` or `null`. Consumed by Task 15.

**Background.** This is the component that unblocks the entire product. Without it, `ImportersEndpoint::create` forces `status: 'draft'` and `PrepareImportEndpoint` requires `'published'`, so nothing the wizard produces can ever run.

`validationErrors` comes from a 422 `validation_failed`, whose `data.errors[]` reaches the client only because of Task 6. The reasons are machine-ish strings (e.g. `mapping_required`) — render them verbatim in a list rather than trying to prettify server vocabulary.

- [ ] **Step 1: Write the failing test**

Create `assets/admin/js/__tests__/PublishGate.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { PublishGate } from '../run-import/components/PublishGate.jsx';

describe( 'PublishGate', () => {
	it( 'explains that the importer must be published', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [] }
				error={ null }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /draft/i );
	} );

	it( 'calls onPublish when the button is clicked', () => {
		const onPublish = jest.fn();
		render(
			<PublishGate
				onPublish={ onPublish }
				isPublishing={ false }
				validationErrors={ [] }
				error={ null }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /^publish$/i } ) );
		expect( onPublish ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'disables the button and shows progress while publishing', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ true }
				validationErrors={ [] }
				error={ null }
			/>
		);
		const button = screen.getByRole( 'button', { name: /publishing/i } );
		expect( button ).toBeDisabled();
	} );

	it( 'lists every validation reason from the server', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [
					'mapping_required',
					'unique_field_required',
				] }
				error={ {
					code: 'validation_failed',
					message: 'Importer is not valid',
					status: 422,
					data: null,
				} }
			/>
		);
		expect( screen.getByText( 'mapping_required' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'unique_field_required' )
		).toBeInTheDocument();
	} );

	it( 'shows a bare error message when there are no itemized reasons', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [] }
				error={ {
					code: 'network_error',
					message: 'offline',
					status: 0,
					data: null,
				} }
			/>
		);
		expect( screen.getByText( /offline/i ) ).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- PublishGate`
Expected: FAIL — module cannot be resolved.

- [ ] **Step 3: Write the component**

Create `assets/admin/js/run-import/components/PublishGate.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';

/**
 * Gate shown for a draft importer. Publishing is a precondition for running: the create endpoint
 * forces status draft and prepare requires published.
 *
 * @param {Object}   props                  Props.
 * @param {Function} props.onPublish        Invoked when the user publishes.
 * @param {boolean}  props.isPublishing     Whether a publish request is in flight.
 * @param {string[]} props.validationErrors Reasons the importer cannot be published.
 * @param {Object}   props.error            Normalized error, or null.
 */
export function PublishGate( {
	onPublish,
	isPublishing,
	validationErrors,
	error,
} ) {
	const hasReasons =
		Array.isArray( validationErrors ) && validationErrors.length > 0;

	return (
		<div className="rounded-lg border border-gray-200 bg-white p-6">
			<div
				role="alert"
				className="rounded border border-yellow-200 bg-yellow-50 p-4 text-yellow-700"
			>
				<p className="font-medium">
					{ __( 'This importer is a draft.', 'flux-importer' ) }
				</p>
				<p className="mt-1 text-sm">
					{ __(
						'Publish it before running an import.',
						'flux-importer'
					) }
				</p>
			</div>

			{ error && ! hasReasons && (
				<p className="mt-4 text-sm text-red-700">
					{ sprintf(
						/* translators: %s: error message from the server. */
						__( 'Could not publish: %s', 'flux-importer' ),
						error.message
					) }
				</p>
			) }

			{ hasReasons && (
				<div className="mt-4">
					<p className="text-sm font-medium text-red-700">
						{ __(
							'Fix these before publishing:',
							'flux-importer'
						) }
					</p>
					<ul className="mt-2 list-inside list-disc text-sm text-red-700">
						{ validationErrors.map( ( reason ) => (
							<li key={ reason }>{ reason }</li>
						) ) }
					</ul>
				</div>
			) }

			<button
				type="button"
				onClick={ onPublish }
				disabled={ isPublishing }
				className="mt-4 rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
			>
				{ isPublishing
					? __( 'Publishing…', 'flux-importer' )
					: __( 'Publish', 'flux-importer' ) }
			</button>
		</div>
	);
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- PublishGate`
Expected: PASS, 5 tests.

- [ ] **Step 5: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add PublishGate

The component that unblocks the product. Nothing in the UI could publish
an importer, while prepare requires published, so every importer the
wizard produced was unrunnable.

A rejected publish lists the server's reasons verbatim — they are
machine-ish strings like mapping_required, and inventing friendlier copy
would only drift from server vocabulary. Those reasons reach the client
at all only because normalizeError now carries error.data.
```

Then:

```bash
git add assets/admin/js/run-import/components/PublishGate.jsx assets/admin/js/__tests__/PublishGate.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 12: `ProgressPanel`

**Files:**
- Create: `assets/admin/js/run-import/components/ProgressPanel.jsx`
- Test: `assets/admin/js/__tests__/ProgressPanel.test.jsx`

**Interfaces:**
- Produces: `ProgressPanel({ stats, totalRecords, totalChunks, throttle })` — named export. `throttle` is `{reason: string|null, atRecord: number}|null`. Consumed by Task 15.

**Background.** `skipped` is deliberately **not** rendered. `ImportResult::skipped()` (`src/Importer/ImportResult.php:48-51`) has zero callers — `ImportEngine` and all three destinations only ever return `created`/`updated`/`failed` — so the counter is structurally always `0` and displaying it implies a distinction the pipeline never makes.

The throttle note exists so a run repeatedly hitting the server's 25s ceiling does not look frozen. Accessibility: the bar is a `role="progressbar"` with an accessible name; the counters sit in a polite `role="status"` region so screen readers get progress without being interrupted.

- [ ] **Step 1: Write the failing test**

Create `assets/admin/js/__tests__/ProgressPanel.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { ProgressPanel } from '../run-import/components/ProgressPanel.jsx';

const stats = { processed: 40, created: 30, updated: 10, failed: 0 };

describe( 'ProgressPanel', () => {
	it( 'exposes progress as an accessible progressbar', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		const bar = screen.getByRole( 'progressbar' );
		expect( bar ).toHaveAttribute( 'aria-valuenow', '40' );
		expect( bar ).toHaveAttribute( 'aria-valuemin', '0' );
		expect( bar ).toHaveAttribute( 'aria-valuemax', '100' );
	} );

	it( 'renders the counters the pipeline actually produces', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		const region = screen.getByRole( 'status' );
		expect( region ).toHaveTextContent( /created/i );
		expect( region ).toHaveTextContent( /updated/i );
		expect( region ).toHaveTextContent( /failed/i );
	} );

	it( 'omits the structurally-dead skipped counter', () => {
		render(
			<ProgressPanel
				stats={ { ...stats, skipped: 0 } }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		expect( screen.queryByText( /skipped/i ) ).not.toBeInTheDocument();
	} );

	it( 'shows the throttle note while auto-continuing', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ { reason: 'time', atRecord: 40 } }
			/>
		);
		expect( screen.getByText( /throttled/i ) ).toBeInTheDocument();
	} );

	it( 'hides the throttle note when not throttled', () => {
		render(
			<ProgressPanel
				stats={ stats }
				totalRecords={ 100 }
				totalChunks={ 2 }
				throttle={ null }
			/>
		);
		expect( screen.queryByText( /throttled/i ) ).not.toBeInTheDocument();
	} );

	it( 'reports zero progress before any stats arrive', () => {
		render(
			<ProgressPanel
				stats={ null }
				totalRecords={ 0 }
				totalChunks={ 0 }
				throttle={ null }
			/>
		);
		expect( screen.getByRole( 'progressbar' ) ).toHaveAttribute(
			'aria-valuenow',
			'0'
		);
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- ProgressPanel`
Expected: FAIL — module cannot be resolved.

- [ ] **Step 3: Write the component**

Create `assets/admin/js/run-import/components/ProgressPanel.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';

/**
 * Live progress for an in-flight run.
 *
 * @param {Object} props              Props.
 * @param {Object} props.stats        Latest stats payload, or null.
 * @param {number} props.totalRecords Records the run expects to process.
 * @param {number} props.totalChunks  Chunks the run was split into.
 * @param {Object} props.throttle     {reason, atRecord} while auto-continuing, else null.
 */
export function ProgressPanel( {
	stats,
	totalRecords,
	totalChunks,
	throttle,
} ) {
	const processed = Number( stats?.processed ?? 0 );
	const total = Number( totalRecords ?? 0 );
	const percent =
		total > 0
			? Math.min( 100, Math.round( ( processed / total ) * 100 ) )
			: 0;

	return (
		<div className="rounded-lg border border-gray-200 bg-white p-6">
			<div
				role="progressbar"
				aria-label={ __( 'Import progress', 'flux-importer' ) }
				aria-valuenow={ processed }
				aria-valuemin={ 0 }
				aria-valuemax={ total }
				className="h-3 w-full overflow-hidden rounded bg-gray-100"
			>
				<div
					className="h-3 bg-blue-600"
					style={ { width: `${ percent }%` } }
				/>
			</div>

			<div role="status" className="mt-4 flex flex-wrap gap-6 text-sm">
				<Counter
					label={ __( 'Processed', 'flux-importer' ) }
					value={ sprintf(
						/* translators: 1: records processed, 2: total records. */
						__( '%1$d of %2$d', 'flux-importer' ),
						processed,
						total
					) }
				/>
				<Counter
					label={ __( 'Created', 'flux-importer' ) }
					value={ Number( stats?.created ?? 0 ) }
				/>
				<Counter
					label={ __( 'Updated', 'flux-importer' ) }
					value={ Number( stats?.updated ?? 0 ) }
				/>
				<Counter
					label={ __( 'Failed', 'flux-importer' ) }
					value={ Number( stats?.failed ?? 0 ) }
				/>
				{ totalChunks > 0 && (
					<Counter
						label={ __( 'Chunks', 'flux-importer' ) }
						value={ totalChunks }
					/>
				) }
			</div>

			{ throttle && (
				<p className="mt-4 text-sm text-gray-500">
					{ sprintf(
						/* translators: %d: record number the server paused at. */
						__(
							'Server throttled at record %d — continuing.',
							'flux-importer'
						),
						Number( throttle.atRecord ?? 0 )
					) }
				</p>
			) }
		</div>
	);
}

function Counter( { label, value } ) {
	return (
		<div>
			<div className="text-xs uppercase tracking-wide text-gray-500">
				{ label }
			</div>
			<div className="font-medium text-gray-900">{ value }</div>
		</div>
	);
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- ProgressPanel`
Expected: PASS, 6 tests.

- [ ] **Step 5: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add ProgressPanel

Progress bar plus the counters the pipeline actually produces. The bar is
a role=progressbar with a name and value bounds; the counters sit in a
polite role=status region so screen readers get progress without being
interrupted.

skipped is deliberately omitted. ImportResult::skipped() has no callers —
ImportEngine and all three destinations only ever return created,
updated or failed — so the counter is structurally always zero and
showing it would imply a distinction the pipeline never makes.

The throttle note keeps a run that repeatedly hits the server's 25s
ceiling from looking frozen.
```

Then:

```bash
git add assets/admin/js/run-import/components/ProgressPanel.jsx assets/admin/js/__tests__/ProgressPanel.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 13: `RunControls` and `ConfirmDialog`

**Files:**
- Create: `assets/admin/js/run-import/components/RunControls.jsx`
- Create: `assets/admin/js/run-import/components/ConfirmDialog.jsx`
- Test: `assets/admin/js/__tests__/RunControls.test.jsx`, `assets/admin/js/__tests__/ConfirmDialog.test.jsx`

**Interfaces:**
- Consumes: `RUN_PHASES` from `assets/admin/js/run-import/hooks/useImportRun.js` (Task 8).
- Produces:
  - `RunControls({ phase, canResume, onStart, onPause, onResume, onCancelRequest })` — named export.
  - `ConfirmDialog({ title, body, confirmLabel, onConfirm, onCancel })` — named export.
- Consumed by Task 15.

Enablement by phase — implement with explicit booleans, not nested ternaries (ESLint rejects those):

| phase | Run | Resume | Pause | Cancel |
|---|---|---|---|---|
| `idle` | ✓ | | | |
| `preparing` | | | | |
| `running` | | | ✓ | ✓ |
| `paused` | | ✓ | | ✓ |
| `recovered` | | ✓ | | ✓ |
| `error` | | ✓ if `canResume` | | ✓ |
| `completed` / `truncated` / `cancelled` | ✓ (run again) | | | |

Cancel is confirmed because it purges the queue (`ImportControlEndpoint.php:56`), so recovering means re-preparing and re-processing from record zero — a real cost on a long run. It is not data-destructive, since destinations upsert by unique field; just expensive. `onCancelRequest` therefore opens the dialog rather than cancelling directly.

- [ ] **Step 1: Write the failing tests**

Create `assets/admin/js/__tests__/RunControls.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { RunControls } from '../run-import/components/RunControls.jsx';
import { RUN_PHASES } from '../run-import/hooks/useImportRun.js';

function setup( overrides = {} ) {
	const props = {
		phase: RUN_PHASES.IDLE,
		canResume: false,
		onStart: jest.fn(),
		onPause: jest.fn(),
		onResume: jest.fn(),
		onCancelRequest: jest.fn(),
		...overrides,
	};
	render( <RunControls { ...props } /> );
	return props;
}

describe( 'RunControls', () => {
	it( 'offers only Run when idle', () => {
		setup( { phase: RUN_PHASES.IDLE } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'button', { name: /^pause$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Pause and Cancel while running', () => {
		setup( { phase: RUN_PHASES.RUNNING } );
		expect(
			screen.getByRole( 'button', { name: /^pause$/i } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: /^cancel$/i } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'button', { name: /^run import$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Resume and Cancel when paused', () => {
		setup( { phase: RUN_PHASES.PAUSED } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: /^cancel$/i } )
		).toBeEnabled();
	} );

	it( 'offers Resume and Cancel for a recovered run', () => {
		setup( { phase: RUN_PHASES.RECOVERED } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
	} );

	it( 'offers Resume after an error only when a cursor survives', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: true } );
		expect(
			screen.getByRole( 'button', { name: /^resume$/i } )
		).toBeEnabled();
	} );

	it( 'omits Resume after an error with no cursor', () => {
		setup( { phase: RUN_PHASES.ERROR, canResume: false } );
		expect(
			screen.queryByRole( 'button', { name: /^resume$/i } )
		).not.toBeInTheDocument();
	} );

	it( 'offers a re-run once the run has finished', () => {
		setup( { phase: RUN_PHASES.COMPLETED } );
		expect(
			screen.getByRole( 'button', { name: /^run import$/i } )
		).toBeEnabled();
	} );

	it( 'shows no actions while preparing', () => {
		setup( { phase: RUN_PHASES.PREPARING } );
		expect( screen.queryAllByRole( 'button' ) ).toHaveLength( 0 );
	} );

	it( 'wires each control to its handler', () => {
		const running = setup( { phase: RUN_PHASES.RUNNING } );
		fireEvent.click( screen.getByRole( 'button', { name: /^pause$/i } ) );
		expect( running.onPause ).toHaveBeenCalledTimes( 1 );
		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		expect( running.onCancelRequest ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

Create `assets/admin/js/__tests__/ConfirmDialog.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { ConfirmDialog } from '../run-import/components/ConfirmDialog.jsx';

describe( 'ConfirmDialog', () => {
	it( 'renders as a modal dialog with its copy', () => {
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ jest.fn() }
				onCancel={ jest.fn() }
			/>
		);
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
		expect( dialog ).toHaveTextContent( /progress so far is kept/i );
	} );

	it( 'calls onConfirm for the confirm action', () => {
		const onConfirm = jest.fn();
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ onConfirm }
				onCancel={ jest.fn() }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^cancel run$/i } )
		);
		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'calls onCancel for the dismiss action', () => {
		const onCancel = jest.fn();
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ jest.fn() }
				onCancel={ onCancel }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^keep running$/i } )
		);
		expect( onCancel ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `nvm use 20 && npm test -- RunControls ConfirmDialog`
Expected: FAIL — modules cannot be resolved.

- [ ] **Step 3: Write `ConfirmDialog`**

Create `assets/admin/js/run-import/components/ConfirmDialog.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

/**
 * Modal confirmation, following the DeleteConfirmDialog pattern from the importer list.
 *
 * @param {Object}   props              Props.
 * @param {string}   props.title        Dialog heading.
 * @param {string}   props.body         Explanatory copy.
 * @param {string}   props.confirmLabel Label for the destructive action.
 * @param {Function} props.onConfirm    Invoked when confirmed.
 * @param {Function} props.onCancel     Invoked when dismissed.
 */
export function ConfirmDialog( {
	title,
	body,
	confirmLabel,
	onConfirm,
	onCancel,
} ) {
	return (
		<div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
			<div
				role="dialog"
				aria-modal="true"
				aria-label={ title }
				className="w-full max-w-md rounded-lg bg-white p-6 shadow-sm"
			>
				<h2 className="text-lg font-semibold">{ title }</h2>
				<p className="mt-2 text-sm text-gray-600">{ body }</p>
				<div className="mt-6 flex justify-end gap-2">
					<button
						type="button"
						onClick={ onCancel }
						className="rounded border border-gray-300 px-4 py-2"
					>
						{ __( 'Keep running', 'flux-importer' ) }
					</button>
					<button
						type="button"
						onClick={ onConfirm }
						className="rounded bg-red-600 px-4 py-2 text-white"
					>
						{ confirmLabel }
					</button>
				</div>
			</div>
		</div>
	);
}
```

- [ ] **Step 4: Write `RunControls`**

Create `assets/admin/js/run-import/components/RunControls.jsx`:

```jsx
import { __ } from '@wordpress/i18n';
import { RUN_PHASES } from '../hooks/useImportRun.js';

const TERMINAL_PHASES = [
	RUN_PHASES.COMPLETED,
	RUN_PHASES.TRUNCATED,
	RUN_PHASES.CANCELLED,
];

/**
 * Run / Resume / Pause / Cancel, enabled per phase.
 *
 * @param {Object}   props                 Props.
 * @param {string}   props.phase           Current run phase.
 * @param {boolean}  props.canResume       Whether a cursor survives to resume from.
 * @param {Function} props.onStart         Start a fresh run.
 * @param {Function} props.onPause         Request a pause.
 * @param {Function} props.onResume        Resume from the stored cursor.
 * @param {Function} props.onCancelRequest Open the cancel confirmation.
 */
export function RunControls( {
	phase,
	canResume,
	onStart,
	onPause,
	onResume,
	onCancelRequest,
} ) {
	const isTerminal = TERMINAL_PHASES.includes( phase );
	const showRun = RUN_PHASES.IDLE === phase || isTerminal;
	const showPause = RUN_PHASES.RUNNING === phase;
	const showCancel =
		RUN_PHASES.RUNNING === phase ||
		RUN_PHASES.PAUSED === phase ||
		RUN_PHASES.RECOVERED === phase ||
		RUN_PHASES.ERROR === phase;

	let showResume = false;
	if ( RUN_PHASES.PAUSED === phase || RUN_PHASES.RECOVERED === phase ) {
		showResume = true;
	} else if ( RUN_PHASES.ERROR === phase && canResume ) {
		showResume = true;
	}

	return (
		<div className="mt-6 flex items-center gap-2">
			{ showRun && (
				<button
					type="button"
					onClick={ onStart }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Run import', 'flux-importer' ) }
				</button>
			) }
			{ showResume && (
				<button
					type="button"
					onClick={ onResume }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Resume', 'flux-importer' ) }
				</button>
			) }
			{ showPause && (
				<button
					type="button"
					onClick={ onPause }
					className="rounded border border-gray-300 px-4 py-2"
				>
					{ __( 'Pause', 'flux-importer' ) }
				</button>
			) }
			{ showCancel && (
				<button
					type="button"
					onClick={ onCancelRequest }
					className="rounded bg-red-600 px-4 py-2 text-white"
				>
					{ __( 'Cancel', 'flux-importer' ) }
				</button>
			) }
		</div>
	);
}
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `nvm use 20 && npm test -- RunControls ConfirmDialog`
Expected: PASS, 12 tests.

- [ ] **Step 6: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add RunControls and ConfirmDialog

Controls are gated per phase with explicit booleans rather than nested
ternaries. Resume appears after an error only when a cursor survived, so
a stalled-cursor abort or a failed prepare does not offer a resume that
cannot work.

Cancel is confirmed because it purges the queue, so recovering means
re-preparing and re-processing from record zero — a real cost on a long
run. It is not data-destructive, since destinations upsert by unique
field, just expensive.
```

Then:

```bash
git add assets/admin/js/run-import/components/RunControls.jsx assets/admin/js/run-import/components/ConfirmDialog.jsx assets/admin/js/__tests__/RunControls.test.jsx assets/admin/js/__tests__/ConfirmDialog.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 14: `IssueList` and `CompletionSummary`

**Files:**
- Create: `assets/admin/js/run-import/components/IssueList.jsx`
- Create: `assets/admin/js/run-import/components/CompletionSummary.jsx`
- Test: `assets/admin/js/__tests__/IssueList.test.jsx`, `assets/admin/js/__tests__/CompletionSummary.test.jsx`

**Interfaces:**
- Consumes: `RUN_PHASES` from Task 8.
- Produces:
  - `IssueList({ title, items, tone })` — named export. `items` is `string[]`; `tone` is `'error'` or `'warning'`. Renders `null` for an empty or absent list.
  - `CompletionSummary({ phase, stats, totalRecords, reconciliation })` — named export.
- Consumed by Task 15.

`CompletionSummary` covers **all three** terminal phases. A cancelled run still imported real records, and hiding that would misrepresent what happened to the site.

Reconciliation copy must avoid the word "deleted": `ReconciliationService` flips `post_status` to the custom `removed` status registered at `Plugin.php:46-56` — nothing is deleted, and `restored` flips it back.

- [ ] **Step 1: Write the failing tests**

Create `assets/admin/js/__tests__/IssueList.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { IssueList } from '../run-import/components/IssueList.jsx';

describe( 'IssueList', () => {
	it( 'renders nothing for an empty list', () => {
		const { container } = render(
			<IssueList title="Errors" items={ [] } tone="error" />
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'renders nothing when items is absent', () => {
		const { container } = render(
			<IssueList title="Errors" items={ undefined } tone="error" />
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'lists every item with a count in the heading', () => {
		render(
			<IssueList
				title="Errors"
				items={ [ 'title_required', 'identity_unresolved' ] }
				tone="error"
			/>
		);
		expect( screen.getByText( 'title_required' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'identity_unresolved' )
		).toBeInTheDocument();
		expect( screen.getByRole( 'heading' ) ).toHaveTextContent( '2' );
	} );

	it( 'keeps duplicate reasons distinct', () => {
		render(
			<IssueList
				title="Errors"
				items={ [ 'title_required', 'title_required' ] }
				tone="error"
			/>
		);
		expect( screen.getAllByText( 'title_required' ) ).toHaveLength( 2 );
	} );
} );
```

Create `assets/admin/js/__tests__/CompletionSummary.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { CompletionSummary } from '../run-import/components/CompletionSummary.jsx';
import { RUN_PHASES } from '../run-import/hooks/useImportRun.js';

const stats = { processed: 100, created: 60, updated: 40, failed: 0 };

describe( 'CompletionSummary', () => {
	it( 'reports a finished run', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			/complete/i
		);
	} );

	it( 'warns when a run ended early', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.TRUNCATED }
				stats={ { ...stats, processed: 30 } }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		const alert = screen.getByRole( 'alert' );
		expect( alert ).toHaveTextContent( /ended early/i );
		expect( alert ).toHaveTextContent( '30' );
		expect( alert ).toHaveTextContent( '100' );
	} );

	it( 'reports a cancelled run and keeps its counters', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.CANCELLED }
				stats={ { ...stats, processed: 25, created: 25 } }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.getByText( /cancelled/i ) ).toBeInTheDocument();
		expect( screen.getAllByText( '25' ).length ).toBeGreaterThan( 0 );
	} );

	it( 'reports reconciliation without saying deleted', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ { removed: 3, restored: 1 } }
			/>
		);
		expect( screen.getByText( /removed/i ) ).toBeInTheDocument();
		expect( screen.getByText( /restored/i ) ).toBeInTheDocument();
		expect( screen.queryByText( /deleted/i ) ).not.toBeInTheDocument();
	} );

	it( 'omits reconciliation when the run reported none', () => {
		render(
			<CompletionSummary
				phase={ RUN_PHASES.COMPLETED }
				stats={ stats }
				totalRecords={ 100 }
				reconciliation={ null }
			/>
		);
		expect( screen.queryByText( /removed/i ) ).not.toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `nvm use 20 && npm test -- IssueList CompletionSummary`
Expected: FAIL — modules cannot be resolved.

- [ ] **Step 3: Write `IssueList`**

Create `assets/admin/js/run-import/components/IssueList.jsx`:

```jsx
/**
 * Renders the run's error or warning strings.
 *
 * These are machine-ish reasons from the pipeline (title_required, identity_unresolved, …) with
 * no record index attached, so they are shown verbatim.
 *
 * @param {Object}   props       Props.
 * @param {string}   props.title Section heading, already translated by the caller.
 * @param {string[]} props.items Issue strings.
 * @param {string}   props.tone  'error' or 'warning'.
 */
export function IssueList( { title, items, tone } ) {
	if ( ! Array.isArray( items ) || 0 === items.length ) {
		return null;
	}

	const isError = 'error' === tone;
	const wrapper = isError
		? 'mt-6 rounded-lg border border-red-200 bg-red-50 p-4 text-red-700'
		: 'mt-6 rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-yellow-700';

	return (
		<div className={ wrapper }>
			{ /* Composed in JSX rather than sprintf: the title arrives translated and a bare
			     format string would be an untranslated user-facing string. */ }
			<h3 className="text-sm font-medium">
				{ title } ({ items.length })
			</h3>
			<ul className="mt-2 list-inside list-disc text-sm">
				{ items.map( ( item, index ) => (
					// Reasons repeat freely, so the index has to take part in the key.
					<li key={ `${ index }-${ item }` }>{ item }</li>
				) ) }
			</ul>
		</div>
	);
}
```

- [ ] **Step 4: Write `CompletionSummary`**

Create `assets/admin/js/run-import/components/CompletionSummary.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';
import { RUN_PHASES } from '../hooks/useImportRun.js';

/**
 * Terminal-state summary. Covers completed, truncated and cancelled runs — a cancelled run still
 * imported real records, so hiding its counters would misrepresent the result.
 *
 * @param {Object} props                Props.
 * @param {string} props.phase          Terminal run phase.
 * @param {Object} props.stats          Final stats payload.
 * @param {number} props.totalRecords   Records the run expected to process.
 * @param {Object} props.reconciliation {removed, restored}, or null.
 */
export function CompletionSummary( {
	phase,
	stats,
	totalRecords,
	reconciliation,
} ) {
	const processed = Number( stats?.processed ?? 0 );
	const total = Number( totalRecords ?? 0 );

	return (
		<div className="mt-6 rounded-lg border border-gray-200 bg-white p-6">
			{ RUN_PHASES.TRUNCATED === phase && (
				<div
					role="alert"
					className="rounded border border-yellow-200 bg-yellow-50 p-4 text-yellow-700"
				>
					<p className="font-medium">
						{ sprintf(
							/* translators: 1: records processed, 2: total expected. */
							__(
								'The run ended early — %1$d of %2$d records were processed.',
								'flux-importer'
							),
							processed,
							total
						) }
					</p>
					<p className="mt-1 text-sm">
						{ __(
							'Its queued records may have expired, or another session cancelled it. Running again re-imports from the start.',
							'flux-importer'
						) }
					</p>
				</div>
			) }

			{ RUN_PHASES.COMPLETED === phase && (
				<p role="status" className="font-medium text-green-600">
					{ sprintf(
						/* translators: %d: number of records processed. */
						__(
							'Import complete — %d records processed.',
							'flux-importer'
						),
						processed
					) }
				</p>
			) }

			{ RUN_PHASES.CANCELLED === phase && (
				<p className="font-medium text-gray-700">
					{ __(
						'Import cancelled. Records already imported were kept.',
						'flux-importer'
					) }
				</p>
			) }

			<dl className="mt-4 flex flex-wrap gap-6 text-sm">
				<Stat
					label={ __( 'Created', 'flux-importer' ) }
					value={ Number( stats?.created ?? 0 ) }
				/>
				<Stat
					label={ __( 'Updated', 'flux-importer' ) }
					value={ Number( stats?.updated ?? 0 ) }
				/>
				<Stat
					label={ __( 'Failed', 'flux-importer' ) }
					value={ Number( stats?.failed ?? 0 ) }
				/>
				<Stat
					label={ __( 'Processed', 'flux-importer' ) }
					value={ processed }
				/>
				{ reconciliation && (
					<Stat
						label={ __( 'Removed', 'flux-importer' ) }
						value={ Number( reconciliation.removed ?? 0 ) }
					/>
				) }
				{ reconciliation && (
					<Stat
						label={ __( 'Restored', 'flux-importer' ) }
						value={ Number( reconciliation.restored ?? 0 ) }
					/>
				) }
			</dl>
		</div>
	);
}

function Stat( { label, value } ) {
	return (
		<div>
			<dt className="text-xs uppercase tracking-wide text-gray-500">
				{ label }
			</dt>
			<dd className="font-medium text-gray-900">{ value }</dd>
		</div>
	);
}
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `nvm use 20 && npm test -- IssueList CompletionSummary`
Expected: PASS, 9 tests.

- [ ] **Step 6: Lint and commit**

Run: `nvm use 20 && npm run lint:js`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): add IssueList and CompletionSummary

IssueList renders the pipeline's error and warning strings verbatim. They
are machine-ish reasons with no record index attached, and they repeat
freely, so the list key combines index and value.

CompletionSummary covers all three terminal phases. A cancelled run still
imported real records, so hiding its counters would misrepresent what
happened to the site. A truncated run gets an alert explaining that
queued records may have expired rather than being presented as success.

Reconciliation copy says removed and restored, never deleted:
ReconciliationService flips post_status to the custom removed status and
back, so nothing is actually deleted.
```

Then:

```bash
git add assets/admin/js/run-import/components/IssueList.jsx assets/admin/js/run-import/components/CompletionSummary.jsx assets/admin/js/__tests__/IssueList.test.jsx assets/admin/js/__tests__/CompletionSummary.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 15: `RunImportPage` orchestrator

**Files:**
- Modify: `assets/admin/js/run-import/RunImportPage.jsx` (replaces the Task 5 stub body)
- Test: `assets/admin/js/__tests__/RunImportPage.test.jsx` (replaces the Task 5 stub test)

**Interfaces:**
- Consumes: `useImportRun` + `RUN_PHASES` (Tasks 8–9) and all seven components (Tasks 10–14).
- Produces: the finished page. No new exports beyond the existing named `RunImportPage`.

**Background.** The page reads `importer_id` from the query string — the same param `ImporterRow.jsx:9-11` emits — and maps `phase` to a panel. It keeps exactly one piece of local state, the cancel-confirmation flag; everything else lives in the hook.

`IssueList` renders whenever `stats` carries entries, **not** only in terminal phases, so failures are visible as they accumulate mid-run.

Errors surface as inline `role="alert"` regions, never as snackbars: `MainPage.jsx:21-38` dispatches notices that nothing in `assets/` ever renders — there is no `SnackbarList` anywhere — so a dispatched notice would be invisible.

- [ ] **Step 1: Rewrite the test**

Replace the whole contents of `assets/admin/js/__tests__/RunImportPage.test.jsx`:

```jsx
jest.mock( '../run-import/hooks/useImportRun.js', () => {
	const actual = jest.requireActual(
		'../run-import/hooks/useImportRun.js'
	);
	return {
		__esModule: true,
		RUN_PHASES: actual.RUN_PHASES,
		useImportRun: jest.fn(),
	};
} );

jest.mock( '../run-import/components/ImporterPicker.jsx', () => ( {
	__esModule: true,
	ImporterPicker: () => <div>importer picker</div>,
} ) );

import { fireEvent, render, screen } from '@testing-library/react';
import { RunImportPage } from '../run-import/RunImportPage.jsx';
import {
	RUN_PHASES,
	useImportRun,
} from '../run-import/hooks/useImportRun.js';

const IMPORTER = {
	id: 'imp-1',
	name: 'Products',
	source_type: 'api',
	entity_type: 'post',
	status: 'published',
};

function mockRun( overrides = {} ) {
	useImportRun.mockReturnValue( {
		phase: RUN_PHASES.IDLE,
		importer: IMPORTER,
		stats: null,
		totalRecords: 0,
		totalChunks: 0,
		reconciliation: null,
		throttle: null,
		error: null,
		validationErrors: [],
		canResume: false,
		isPublishing: false,
		publish: jest.fn(),
		start: jest.fn(),
		pause: jest.fn(),
		resume: jest.fn(),
		cancel: jest.fn(),
		...overrides,
	} );
}

describe( 'RunImportPage', () => {
	beforeEach( () => {
		useImportRun.mockReset();
		window.history.replaceState(
			{},
			'',
			'?page=flux-importer-run&importer_id=imp-1'
		);
	} );

	it( 'renders a level-1 heading', () => {
		mockRun();
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: /run import/i } )
		).toBeInTheDocument();
	} );

	it( 'passes the importer_id from the query string to the hook', () => {
		mockRun();
		render( <RunImportPage /> );
		expect( useImportRun ).toHaveBeenCalledWith( 'imp-1' );
	} );

	it( 'shows the picker when no importer is selected', () => {
		window.history.replaceState( {}, '', '?page=flux-importer-run' );
		mockRun( { phase: RUN_PHASES.NO_IMPORTER, importer: null } );
		render( <RunImportPage /> );
		expect( screen.getByText( /importer picker/i ) ).toBeInTheDocument();
	} );

	it( 'shows a loading message while resolving', () => {
		mockRun( { phase: RUN_PHASES.LOADING, importer: null } );
		render( <RunImportPage /> );
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'links back to the list when the importer is missing', () => {
		mockRun( { phase: RUN_PHASES.NOT_FOUND, importer: null } );
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'link', { name: /importers/i } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer' );
	} );

	it( 'shows the publish gate for a draft', () => {
		mockRun( {
			phase: RUN_PHASES.DRAFT,
			importer: { ...IMPORTER, status: 'draft' },
		} );
		render( <RunImportPage /> );
		expect(
			screen.getByRole( 'button', { name: /^publish$/i } )
		).toBeInTheDocument();
	} );

	it( 'shows progress and controls while running', () => {
		mockRun( {
			phase: RUN_PHASES.RUNNING,
			stats: { processed: 10, created: 10 },
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'progressbar' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^pause$/i } )
		).toBeInTheDocument();
	} );

	it( 'shows accumulated errors mid-run, not only at the end', () => {
		mockRun( {
			phase: RUN_PHASES.RUNNING,
			stats: {
				processed: 10,
				failed: 1,
				errors: [ 'title_required' ],
			},
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByText( 'title_required' ) ).toBeInTheDocument();
	} );

	it( 'shows the completion summary when finished', () => {
		mockRun( {
			phase: RUN_PHASES.COMPLETED,
			stats: { processed: 100, created: 100 },
			totalRecords: 100,
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			/complete/i
		);
	} );

	it( 'surfaces a run error inline', () => {
		mockRun( {
			phase: RUN_PHASES.ERROR,
			error: {
				code: 'network_error',
				message: 'offline',
				status: 0,
				data: null,
			},
		} );
		render( <RunImportPage /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /offline/i );
	} );

	it( 'confirms before cancelling', () => {
		const cancel = jest.fn();
		mockRun( { phase: RUN_PHASES.RUNNING, cancel, totalRecords: 100 } );
		render( <RunImportPage /> );

		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( cancel ).not.toHaveBeenCalled();

		fireEvent.click(
			screen.getByRole( 'button', { name: /^cancel run$/i } )
		);
		expect( cancel ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'dismisses the cancel dialog without cancelling', () => {
		const cancel = jest.fn();
		mockRun( { phase: RUN_PHASES.RUNNING, cancel, totalRecords: 100 } );
		render( <RunImportPage /> );

		fireEvent.click( screen.getByRole( 'button', { name: /^cancel$/i } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: /^keep running$/i } )
		);
		expect( cancel ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `nvm use 20 && npm test -- RunImportPage`
Expected: FAIL — the stub renders only a heading, so the picker, gate, progress, summary and dialog assertions all fail.

- [ ] **Step 3: Write the orchestrator**

Replace the whole contents of `assets/admin/js/run-import/RunImportPage.jsx`:

```jsx
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { CompletionSummary } from './components/CompletionSummary.jsx';
import { ConfirmDialog } from './components/ConfirmDialog.jsx';
import { ImporterPicker } from './components/ImporterPicker.jsx';
import { IssueList } from './components/IssueList.jsx';
import { ProgressPanel } from './components/ProgressPanel.jsx';
import { PublishGate } from './components/PublishGate.jsx';
import { RunControls } from './components/RunControls.jsx';
import { RunHeader } from './components/RunHeader.jsx';
import { RUN_PHASES, useImportRun } from './hooks/useImportRun.js';

const TERMINAL_PHASES = [
	RUN_PHASES.COMPLETED,
	RUN_PHASES.TRUNCATED,
	RUN_PHASES.CANCELLED,
];

const PROGRESS_PHASES = [
	RUN_PHASES.PREPARING,
	RUN_PHASES.RUNNING,
	RUN_PHASES.PAUSED,
	RUN_PHASES.RECOVERED,
	RUN_PHASES.ERROR,
];

/**
 * Read the importer id from the admin URL — the same param the importer list links with.
 *
 * @return {string} Importer id, or an empty string.
 */
function readImporterId() {
	return (
		new URLSearchParams( window.location.search ).get( 'importer_id' ) || ''
	);
}

export function RunImportPage() {
	const [ importerId ] = useState( readImporterId );
	const run = useImportRun( importerId );
	const [ isConfirmingCancel, setIsConfirmingCancel ] = useState( false );

	const showProgress =
		PROGRESS_PHASES.includes( run.phase ) &&
		! TERMINAL_PHASES.includes( run.phase );
	const showControls =
		RUN_PHASES.LOADING !== run.phase &&
		RUN_PHASES.NO_IMPORTER !== run.phase &&
		RUN_PHASES.NOT_FOUND !== run.phase &&
		RUN_PHASES.DRAFT !== run.phase;

	function handleConfirmCancel() {
		setIsConfirmingCancel( false );
		run.cancel();
	}

	return (
		<div className="p-6">
			<h1 className="text-2xl font-semibold">
				{ __( 'Run Import', 'flux-importer' ) }
			</h1>

			<div className="mt-6">
				{ RUN_PHASES.LOADING === run.phase && (
					<p>{ __( 'Loading importer…', 'flux-importer' ) }</p>
				) }

				{ RUN_PHASES.NO_IMPORTER === run.phase && <ImporterPicker /> }

				{ RUN_PHASES.NOT_FOUND === run.phase && (
					<div className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
						<p className="text-gray-600">
							{ __(
								'That importer no longer exists.',
								'flux-importer'
							) }
						</p>
						<a
							href="admin.php?page=flux-importer"
							className="mt-4 inline-block text-blue-600 hover:underline"
						>
							{ __(
								'Back to all importers',
								'flux-importer'
							) }
						</a>
					</div>
				) }

				{ run.importer && <RunHeader importer={ run.importer } /> }

				{ RUN_PHASES.DRAFT === run.phase && (
					<PublishGate
						onPublish={ run.publish }
						isPublishing={ run.isPublishing }
						validationErrors={ run.validationErrors }
						error={ run.error }
					/>
				) }

				{ RUN_PHASES.IDLE === run.phase && (
					<p className="text-gray-600">
						{ sprintf(
							/* translators: %s: importer name. */
							__( 'Ready to run “%s”.', 'flux-importer' ),
							run.importer?.name || ''
						) }
					</p>
				) }

				{ RUN_PHASES.RECOVERED === run.phase && (
					<div
						role="alert"
						className="rounded border border-blue-200 bg-blue-50 p-4 text-blue-700"
					>
						<p>
							{ __(
								'A run for this importer is already in progress. Resume it to continue where it stopped, or cancel it to start over.',
								'flux-importer'
							) }
						</p>
					</div>
				) }

				{ RUN_PHASES.ERROR === run.phase && run.error && (
					<div
						role="alert"
						className="rounded border border-red-200 bg-red-50 p-4 text-red-700"
					>
						<p>
							{ sprintf(
								/* translators: %s: error message from the server. */
								__(
									'The run could not continue: %s',
									'flux-importer'
								),
								run.error.message
							) }
						</p>
					</div>
				) }

				{ RUN_PHASES.ERROR === run.phase && (
					<IssueList
						title={ __(
							'Fix these before running',
							'flux-importer'
						) }
						items={ run.validationErrors }
						tone="error"
					/>
				) }

				{ showProgress && (
					<ProgressPanel
						stats={ run.stats }
						totalRecords={ run.totalRecords }
						totalChunks={ run.totalChunks }
						throttle={ run.throttle }
					/>
				) }

				{ TERMINAL_PHASES.includes( run.phase ) && (
					<CompletionSummary
						phase={ run.phase }
						stats={ run.stats }
						totalRecords={ run.totalRecords }
						reconciliation={ run.reconciliation }
					/>
				) }

				{ /* Failures are shown as they accumulate, not only once the run ends. */ }
				<IssueList
					title={ __( 'Errors', 'flux-importer' ) }
					items={ run.stats?.errors }
					tone="error"
				/>
				<IssueList
					title={ __( 'Warnings', 'flux-importer' ) }
					items={ run.stats?.warnings }
					tone="warning"
				/>

				{ showControls && (
					<RunControls
						phase={ run.phase }
						canResume={ run.canResume }
						onStart={ run.start }
						onPause={ run.pause }
						onResume={ run.resume }
						onCancelRequest={ () => setIsConfirmingCancel( true ) }
					/>
				) }
			</div>

			{ isConfirmingCancel && (
				<ConfirmDialog
					title={ __( 'Cancel this run?', 'flux-importer' ) }
					body={ __(
						'Records already imported are kept, but the remaining queue is discarded — running again starts from the first record.',
						'flux-importer'
					) }
					confirmLabel={ __( 'Cancel run', 'flux-importer' ) }
					onConfirm={ handleConfirmCancel }
					onCancel={ () => setIsConfirmingCancel( false ) }
				/>
			) }
		</div>
	);
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `nvm use 20 && npm test -- RunImportPage`
Expected: PASS, 12 tests.

- [ ] **Step 5: Run the whole JS suite**

Run: `nvm use 20 && npm test`
Expected: PASS.

- [ ] **Step 6: Lint and commit**

Run: `nvm use 20 && npm run lint:js && npm run lint:css`

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-l): wire the RunImportPage orchestrator

Replaces the stub with the phase router. The page reads importer_id from
the query string — the same param the importer list links with — and
holds exactly one piece of local state, the cancel-confirmation flag;
everything else lives in the hook.

Errors and warnings render whenever stats carries them rather than only
in terminal phases, so failures are visible as they accumulate during a
long run.

All feedback is inline role=alert. Dispatched snackbars would be
invisible: MainPage dispatches notices but nothing in the bundle renders
a SnackbarList.
```

Then:

```bash
git add assets/admin/js/run-import/RunImportPage.jsx assets/admin/js/__tests__/RunImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 16: Full gate sweep

**Files:** none created; verification only.

- [ ] **Step 1: PHP suite**

Run: `composer test`
Expected: PASS. Baseline was 431; expect ~448.

- [ ] **Step 2: Static analysis**

Run: `composer phpstan`
Expected: `[OK] No errors` at level 8.

- [ ] **Step 3: PHP style**

Run: `composer style:check`
Expected: no violations. If any surface, `composer style:fix` then re-run `composer test`.

- [ ] **Step 4: JS suite**

Run: `nvm use 20 && npm test`
Expected: PASS. Baseline was 257; expect ~320.

- [ ] **Step 5: JS and CSS lint**

Run: `nvm use 20 && npm run lint:js && npm run lint:css`
Expected: both silent. If Prettier rewrites anything via `npm run lint:js -- --fix`, re-run `npm test` — formatting must never change behaviour.

- [ ] **Step 6: Production build**

Run: `nvm use 20 && npm run build`
Expected: compiles with no errors and emits all four entries.

Run: `ls build/ && cat build/run-import.asset.php`
Expected: `run-import.js`, `run-import.css`, `run-import-rtl.css`, `run-import.asset.php` present, with a `dependencies` array including `react`, `wp-api-fetch`, `wp-element`, `wp-i18n`.

- [ ] **Step 7: Confirm Tailwind stayed scoped**

Run: `grep -c 'flux-importer-app' build/run-import.css`
Expected: a large non-zero count — `important: '.flux-importer-app'` must prefix every utility, or the page loses to `wp-admin.css`.

- [ ] **Step 8: Verify no AI-attribution trailers**

Run: `git log main..HEAD --format='%B' | grep -ic 'co-authored-by\|generated with claude' || echo "clean"`
Expected: `clean`.

- [ ] **Step 9: Review the full branch diff**

Run: `git diff main...HEAD --stat`
Expected: only the files this plan names. Investigate anything unexpected before opening the PR.

---

## Task 17: Open the pull request

**Files:** none.

- [ ] **Step 1: Push the branch**

Run: `git push -u origin slice-l-run-import-page`

If SSH fails with a permission error, use the HTTPS + `gh` credential path that worked for Slice K:

```bash
git -c credential.helper='!gh auth git-credential' -c core.sshCommand='' push -u https://github.com/FluxImporter/fluximporter.git slice-l-run-import-page
```

- [ ] **Step 2: Write the PR body**

Write `/tmp/flux-pr-body.md` with the Write tool. It must contain a Summary, a Test plan listing the commands actually run with their results, and a Known follow-ups section. **No `Generated with Claude Code` footer and no AI attribution of any kind — the body ends after the follow-ups.**

Cover in the summary: the broken chain this fixes (the wizard produces only drafts, nothing published them, prepare refuses unpublished); the publish gate; the driver-not-poller architecture; budget-pause auto-continue; the ambiguous-`completed` truncation check; the new `GET import/active/{importerId}` and reload recovery; and the two pre-existing defects fixed (issue-list clobber, `restClient` dropping `error.data`).

- [ ] **Step 3: Create the PR**

```bash
gh pr create --base main --head slice-l-run-import-page --title "feat(slice-l): Run Import page — publish gate, driver loop, reload recovery" --body-file /tmp/flux-pr-body.md
```

- [ ] **Step 4: Verify the PR body is clean**

Run: `gh pr view --json body --jq .body | grep -ic 'co-authored-by\|generated with claude' || echo "clean"`
Expected: `clean`.

---

## Self-Review

**Spec coverage.** Every spec section maps to a task: publish gate → 8/11/15; `GET import/active` → 2; issue-list clobber → 1; `restClient` error data → 6; decision rules → 7; phase machine → 8/9; three-ref split → 9; all twelve new JS files → 5/7/8/9/10–15; all PHP files → 1–4; `skipped` omission → 12; reconciliation wording → 14; accessibility → 12/13/14; testing → every task plus 16.

**Deliberate spec deviations.** None. The one addition beyond the original spec text — `restClient` carrying `error.data` — was folded back into the spec before this plan was written, so the two agree.

**Type consistency.** `RUN_PHASES` and `RUN_ACTIONS` values are fixed in Tasks 8 and 7 and referenced unchanged thereafter. `decideNext`'s context keys (`pauseRequested`, `lastChunkIndex`, `lastOffset`, `totalRecords`) match its Task 9 call site. The hook's return keys declared in Task 8 and extended in Task 9 match every consumer in Tasks 10–15. `throttle` is `{reason, atRecord}` in Task 9 and read as `throttle.atRecord` in Task 12. `IssueList` takes `{title, items, tone}` in Task 14 and is called with exactly those in Task 15. `CompletionSummary` takes `{phase, stats, totalRecords, reconciliation}` in Task 14 and is called with exactly those in Task 15.

**Known cross-task hazards, each flagged inside its own task.** Task 4 breaks the two existing `MenuRegistrarTest` constructions. Task 6 may break a pre-existing `restClient` rejection assertion that uses `toEqual` on the exact three-field object. Task 15 replaces both the component body and the test file created in Task 5.
