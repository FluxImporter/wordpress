# Slice L — Run Import Page: design

**Status:** approved
**Date:** 2026-07-30
**Depends on:** Slices A–K (all merged to `main`)

## Goal

Make running an import actually possible from the admin UI. Today the chain is broken end to
end: the wizard can only produce drafts, nothing in the UI can publish them, and
`import/prepare` refuses anything that is not published. This slice closes that gap and adds
the page that drives a run to completion.

## Why this is blocked today

```
Wizard "Save as draft"       → importer created with status 'draft'
                               (ImportersEndpoint::create hard-forces it, :67)
POST importers/{id}/publish  → exists server-side, called by NOTHING
POST import/prepare/{id}     → requires status === 'published' (PrepareImportEndpoint.php:56)
                             → otherwise 400 not_publishable
```

`ImporterRow.jsx:44` already links to `admin.php?page=flux-importer-run&importer_id=…`, and the
wizard's "Save & run" button is hardcoded `disabled` (`PageHeader.jsx:39`). So every importer the
UI can currently create is permanently unrunnable. A Run page built on its own would 400 on
every one of them — the publish affordance is not a nice-to-have, it is what makes the slice
work.

## Scope

In:

- A visible **Run Import** submenu page with an importer picker, publish gate, live progress,
  pause / resume / cancel, and a completion summary.
- A **publish gate** hosted on the Run page: a draft importer shows a Publish action, and a 422
  from `importers/{id}/publish` renders the server's validation errors inline.
- `GET import/active/{importerId}` — one new endpoint exposing the existing
  `LogRepository::findActiveByImporter()`, so a reloaded or reopened page can discover and
  resume an in-flight run.
- A fix for `stats.errors` / `stats.warnings` being positionally clobbered across chunks.

Out (and why):

- **SSE live progress.** `RECREATE_PROMPT.md:857` sequences it after this page. The driver loop
  already yields per-chunk progress, so polling/streaming buys nothing yet.
- **Run history / log detail page.** `RECREATE_PROMPT.md:478` mentions "link to log detail", but
  no log-detail page and no log-listing route exist, and `findByImporter()` has no
  `LIMIT`/`ORDER BY`. The completion summary is self-contained instead.
- **Wiring the wizard's "Save & run".** Belongs with the edit-importer flow; it would also leave
  already-saved drafts unrunnable, which the Run page's publish gate fixes for all of them.
- **Rendering dispatched snackbars.** `MainPage.jsx:21-38` dispatches notices that nothing
  displays — there is no `SnackbarList` anywhere in `assets/`. That is a pre-existing Slice F
  defect and adding `@wordpress/components` to fix it is its own change. This page uses the
  visible inline `role="alert"` pattern from `ImporterList.jsx:15-37`.
- **`GET import/status/{logId}`.** Stays untouched and unused. `import/active` supersedes it for
  this page's needs, which also avoids inheriting its raw-MySQL-strings response shape.

## Backend contract this page drives

All routes are under `wp/v2/fluximporter/`, gated by `manage_options`, and enveloped as
`{success: true, data: …}` — `restClient` unwraps `.data` automatically and **throws**
`{code, message, status}` on failure.

| Call | Request | Response |
|---|---|---|
| `POST import/prepare/{importerId}` | — | `{log_id, total_records, total_chunks, reconciliation:{removed,restored}}` |
| `POST import/process` | `{importer_id, chunk_index, resume_offset}` | three shapes, below |
| `POST import/pause/{importerId}` | — | `{status:'paused', log_id}` |
| `POST import/resume/{importerId}` | — | `{status:'running', log_id}` |
| `POST import/cancel/{importerId}` | — | `{status:'cancelled', log_id}` |
| `GET import/active/{importerId}` | — | **new**, below |
| `GET importers/{id}` | — | importer row |
| `POST importers/{id}/publish` | — | `{…}` or 422 `validation_failed` with `data.errors[]` |

`import/process` returns one of:

```js
{ status: 'running',   next_chunk_index, resume_offset: 0, stats }
{ status: 'paused',    reason, chunk_index, resume_offset, stats }   // reason: 'time'|'memory'|null
{ status: 'completed', stats }
```

Note the key asymmetry: `running` carries `next_chunk_index`, `paused` carries `chunk_index`,
`completed` carries neither.

`stats` is:

```js
{
  processed, created, updated, skipped, failed,   // integers
  errors: string[], warnings: string[],           // capped at 100 each
  cursor: { chunk_index, resume_offset },
  reconciliation: { removed, restored },
}
```

`prepare` errors worth handling by name: `not_publishable` (400), `run_in_progress` (409),
`invalid_importer` (422, with `data.errors[]`), `source_fetch_failed` (502),
`file_resolution_failed` (422).

## Architecture

Two behaviours drive every decision on this page, and both are non-obvious from the endpoint
names.

**This is a driver, not a poller.** Every `import/process` response already carries accumulated
`stats`, so the sequential loop *is* the progress feed. There is no polling and no interval
timer. `import/active` is read exactly once, on mount, for recovery.

**`paused` means two unrelated things.** `reason: 'time'|'memory'` is the server hitting
`ImportBudget::MAX_EXECUTION_TIME = 25` mid-chunk and asking to be called again — involuntary,
and routine on large runs. A user clicking Pause is deliberate. Both write log status `'paused'`,
so the client distinguishes them by its own intent, not by the response. Treating a budget pause
as a user pause would turn a 10k-record import into dozens of manual Resume clicks.

Because `ProcessImportEndpoint.php:58` unconditionally writes `status: 'running'` with no check
for a paused or cancelled log, **pause is advisory server-side — the client's loop must stop
itself.** `POST import/pause` is still called so the log reflects reality, but it is the
`pauseRequestedRef` flag that actually halts the loop.

### Decision logic is a pure module

The error-prone rules live in `runDecision.js` — no imports, no side effects, exhaustively
table-testable without mocking. `useImportRun` does I/O and `setState`; it never decides.

```js
decideNext( response, { pauseRequested, lastChunkIndex, lastOffset, totalRecords } ) → decision
```

| `response.status` | `pauseRequested` | condition | decision |
|---|---|---|---|
| `running` | `false` | — | `{action:'continue', chunkIndex: next_chunk_index, resumeOffset: 0, throttled: false}` |
| `running` | `true` | — | `{action:'halt', chunkIndex: next_chunk_index, resumeOffset: 0}` |
| `paused` | `true` | — | `{action:'halt', chunkIndex, resumeOffset}` |
| `paused` | `false` | offset advanced | `{action:'continue', chunkIndex, resumeOffset, throttled: true, reason}` |
| `paused` | `false` | `lastChunkIndex === chunk_index && lastOffset === resume_offset` | `{action:'abort', reason:'no_progress'}` |
| `completed` | any | `processed >= totalRecords` or `totalRecords === 0` | `{action:'done'}` |
| `completed` | any | `processed < totalRecords` | `{action:'truncated', processed, total: totalRecords}` |

Three rules earn their place here:

- **`no_progress` abort.** `ChunkedProcessor.php:71-76` guarantees at least one record per chunk
  before the budget check, so a repeated `(chunk_index, resume_offset)` pair means something is
  broken. `RECREATE_PROMPT.md:870` lists "infinite pause loop at chunk offset 0" as a known bug
  from the previous version; this is the client-side guard against it.
- **`truncated`.** `ProcessImportEndpoint.php:111-120` returns an identical
  `{status:'completed'}` body when the queue chunk is merely *missing* — an expired 24h transient,
  or another tab having purged it — as it does on genuine completion. `processed < total_records`
  is the only way to tell a real finish from a silently truncated one, so a short run reports as
  a warning rather than a success.
- **`halt` on `running` + pause requested.** Halting at `next_chunk_index` with offset `0` means
  Resume restarts on a clean chunk boundary.

### Phase machine

`useImportRun` exposes a single `phase` string. Every visual state derives from it.

```
                    mount
                      │
                      ▼
                  ┌────────┐   no importer_id    ┌─────────────┐
                  │loading │ ──────────────────▶ │ no-importer │──▶ picker
                  └────────┘                     └─────────────┘
                      │
      ┌───────────────┼────────────────┬──────────────────┐
      ▼               ▼                ▼                  ▼
 ┌──────────┐   ┌──────────┐    ┌───────────┐      ┌───────────┐
 │not-found │   │  draft   │    │   idle    │      │ recovered │
 └──────────┘   └──────────┘    └───────────┘      └───────────┘
                      │ publish ok    │ Run              │ Resume
                      └──────────────▶│                  │
                                      ▼                  │
                                ┌───────────┐            │
                                │ preparing │            │
                                └───────────┘            │
                                      │                  │
                                      ▼                  │
                                 ┌─────────┐ ◀───────────┘
                            ┌───▶│ running │◀──┐
                            │    └─────────┘   │ Resume
                     continue     │  │  │  │   │
                            └─────┘  │  │  │  ┌────────┐
                                     │  │  └─▶│ paused │
                                     │  │     └────────┘
              ┌──────────┐           │  │
              │cancelled │◀── Cancel ┘  │
              └──────────┘              ▼
                          ┌───────────┬───────────┬───────┐
                          │ completed │ truncated │ error │
                          └───────────┴───────────┴───────┘
```

- `recovered` is entered when `import/active` returns a run with status `pending`/`running`/
  `paused`. It **always waits for an explicit Resume** — a page load must never silently restart
  an import, and after a reload a `paused` log is indistinguishable from a budget pause anyway.
- `error` ends the loop but not the run. The cursor is retained, so when a cursor exists the
  error panel offers **Resume** alongside the message; the counters reached so far stay on screen.
  Only `abort`/`no_progress` and a failed `prepare` leave no cursor to resume from.
- `Cancel` is reachable from `running`, `paused`, `recovered`, and `error`.
- `cancelled`, `completed`, and `truncated` all render `CompletionSummary` — a cancelled run still
  imported real records, and hiding that would misrepresent what happened to the site.

## New endpoint: `GET import/active/{importerId}`

`src/Api/Endpoints/ActiveRunEndpoint.php`, route
`import/active/(?P<id>[a-z0-9-]+)` — importer UUID, matching `prepare`/`pause`/`resume`/`cancel`
(and unlike `import/status`, which takes a numeric log id).

Wraps `LogRepository::findActiveByImporter()`, which already exists and already filters to
`['pending','running','paused']` (`LogRepository.php:126-135`).

```php
// no active run — a legitimate, expected result, not an error
return $this->success(null);

// active run
return $this->success([
    'log_id'        => (int) $log['id'],
    'status'        => (string) $log['status'],
    'total_records' => (int) $log['total_records'],
    'total_chunks'  => (int) $log['total_chunks'],
    'chunk_index'   => (int) ($stats['cursor']['chunk_index'] ?? 0),
    'resume_offset' => (int) ($stats['cursor']['resume_offset'] ?? 0),
    'stats'         => $stats,
    'started_at'    => $log['started_at'] ?? null,
]);
```

Errors: `importer_not_found` (404) when the importer id does not resolve.

Two deliberate choices:

- **Integers are cast server-side.** `$wpdb->get_row(…, ARRAY_A)` returns every column as a
  string in real MySQL, which is why `ImportStatusEndpoint` hands back `total_records: "75"`.
  This endpoint is new, so it returns correct types rather than inheriting that flaw. The client
  still coerces defensively.
- **`success(null)` for no active run.** `restClient` unwraps when `success === true &&
  'data' in response`, so `{"success":true,"data":null}` correctly yields `null` — an absent run
  is a normal state, not a 404.

Resume is genuinely possible because the cursor is durable: `ProcessImportEndpoint.php:106`
calls `updateCursor()` after every chunk, and queue chunks live 24h
(`TransientChunkQueue::TTL_SECONDS = 86400`).

## Bug fix: `stats.errors` clobbered across chunks

`LogRepository::deepMerge()` (`:141-152`) recurses into arrays and assigns by index.
`ProcessImportEndpoint.php:97` manually sums only the five integer counters, so `errors` and
`warnings` fall through to `deepMerge`:

```
chunk 1 errors: ['title_required', 'identity_unresolved']
chunk 2 errors: ['taxonomy_required']
         stored: ['taxonomy_required', 'identity_unresolved']
                        ↑ chunk 2          ↑ stale chunk-1 leftover
```

Wrong count, fabricated content, silently. The error list is this page's primary diagnostic
surface, so it is fixed here rather than built on.

Fix, alongside the existing counter accumulation in `ProcessImportEndpoint::handle()`:

```php
// deepMerge assigns list entries by index, which positionally clobbers earlier chunks'
// issues; concatenate so a multi-chunk run reports every issue it hit.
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

This is correct *given* `deepMerge`'s index assignment, and the reasoning is worth keeping: the
accumulated list is `prior + fresh`, so it is always a length-superset of what is already stored.
`deepMerge` overwrites indices `0..n-1` with identical values and appends the remainder, netting
exactly `$accumulated`. Do not "simplify" this to a bare patch of only the new entries — that
reintroduces the clobber.

The `100` cap is currently an inline magic number at `ChunkedProcessor.php:115` and `:124`.
Extract it as `public const MAX_ISSUE_ENTRIES = 100;` and use it in all three places so the cap
cannot drift between producer and accumulator.

## Files

### PHP — new

| File | Responsibility |
|---|---|
| `src/Admin/RunImportPageController.php` | `render()` echoes `.wrap > .flux-importer-app > #flux-importer-run` + `<noscript>`, mirroring `MainPageController` exactly |
| `src/Api/Endpoints/ActiveRunEndpoint.php` | `GET import/active/{importerId}` |

### PHP — modified

| File | Change |
|---|---|
| `src/Admin/MenuRegistrar.php` | third promoted ctor param + `add_submenu_page(…, 'flux-importer-run', …)` |
| `src/Admin/AssetEnqueuer.php` | `'flux-importer_page_flux-importer-run' => 'run-import'` in `SCREENS` |
| `src/Plugin.php` | container entries for both new classes; `ActiveRunEndpoint` appended to `$endpoints`; third arg to the `MenuRegistrar` factory |
| `src/Api/Endpoints/ProcessImportEndpoint.php` | issue-list accumulation fix |
| `src/Importer/ChunkedProcessor.php` | extract `MAX_ISSUE_ENTRIES = 100` |

`tests/Unit/Admin/MenuRegistrarTest.php` constructs `new MenuRegistrar($main, $create)` at `:23`
and `:43`; a required third param breaks both and they must be updated in the same commit.

### JS — modified

| File | Change |
|---|---|
| `assets/admin/js/shared/restClient.js` | `normalizeError()` must carry `error.data` through |

`normalizeError` currently returns only `{code, message, status}`, discarding `error.data`. Both
422 paths this page depends on — `invalid_importer` from `prepare` and `validation_failed` from
`publish` — deliver their detail as `data.errors[]`, so without this the validation lists can
never be rendered. The fix is additive (`data: error.data ?? null`), so every existing consumer
that reads `code`/`message`/`status` is unaffected.

### Build

- `webpack.config.js` — `'run-import': path.resolve(__dirname, 'assets/admin/js/run-import/index.js')`
- `assets/admin/css/run-import.css` — the three `@tailwind` lines. **Required, not optional:**
  `AssetEnqueuer.php:68-73` unconditionally enqueues `build/<entry>.css`, so an entry that emits
  no stylesheet produces a 404.

### JS — all new, under `assets/admin/js/run-import/`

| File | Responsibility |
|---|---|
| `index.js` | `createRoot` on `#flux-importer-run` with a null guard; imports the CSS |
| `RunImportPage.jsx` | reads `importer_id` from the query string, calls `useImportRun`, maps `phase` → which panel renders |
| `runDecision.js` | **pure** `decideNext()`; no imports |
| `hooks/useImportRun.js` | the driver: REST calls, phase/stat state, the three refs, and the five actions |
| `components/ImporterPicker.jsx` | `phase === 'no-importer'`; lists importers via `shared/useImporters()` with status chips |
| `components/PublishGate.jsx` | `phase === 'draft'`; Publish action + inline 422 validation list |
| `components/RunHeader.jsx` | importer name + source/entity/status chips via `shared/formatters.js` |
| `components/ProgressPanel.jsx` | progress bar, counter row, throttle note |
| `components/RunControls.jsx` | Run / Resume / Pause / Cancel, enabled per phase |
| `components/IssueList.jsx` | renders a `string[]` of errors or warnings with a heading and count |
| `components/CompletionSummary.jsx` | terminal phases: counters, reconciliation, truncation warning |
| `components/ConfirmDialog.jsx` | cancel confirmation; `role="dialog"` + `aria-modal`, following `DeleteConfirmDialog` |

Cancel gets a confirmation because it purges the queue (`ImportControlEndpoint.php:56`), so
recovering means re-preparing and re-processing from record zero — a real cost on a long run.
It is not data-destructive (destinations upsert by unique field), just expensive.

`ImporterPicker` selects by navigating to `?page=flux-importer-run&importer_id=…`, matching how
`ImporterRow` already links, so the deep-linked and picked paths converge on one code path.

## `useImportRun`

```js
useImportRun( importerId ) → {
  phase,            // see phase machine
  importer,         // row from GET importers/{id}, or null
  stats,            // latest stats object, or null
  totalRecords,     // from prepare, or the recovered log row
  totalChunks,
  reconciliation,   // {removed, restored} from prepare or recovered stats
  throttle,         // {reason, atRecord} while auto-continuing, else null
  error,            // {code, message, status} | null
  validationErrors, // string[] from a 422 publish
  canResume,        // true when a cursor exists to resume from
  isPublishing,
  publish, start, pause, resume, cancel,
}
```

`throttle` is derived, not returned by `decideNext`: when a decision comes back
`{action:'continue', throttled: true, reason, resumeOffset}` the hook sets
`{reason, atRecord: resumeOffset}`, and clears it to `null` on the next non-throttled decision so
the note disappears once the run picks back up.

`RunControls` enablement by phase:

| phase | Run | Resume | Pause | Cancel |
|---|---|---|---|---|
| `idle` | ✓ | | | |
| `preparing` | | | | |
| `running` | | | ✓ | ✓ |
| `paused` | | ✓ | | ✓ |
| `recovered` | | ✓ | | ✓ |
| `error` | | ✓ if `canResume` | | ✓ |
| `completed` / `truncated` / `cancelled` | ✓ (run again) | | | |

Three refs, and they must stay distinct — collapsing any two of them breaks a real case:

| Ref | Set by | Effect |
|---|---|---|
| `unmountedRef` | the unmount-only cleanup effect | blocks **every** `setState`; the loop exits silently |
| `pauseRequestedRef` | `pause()` | loop halts at the next decision point; `setState` still runs |
| `abortedRef` | `cancel()` | loop exits immediately; `setState` still runs |

`abortedRef` and `unmountedRef` cannot be the same ref. A user cancelling is still looking at the
page, so the run must be able to set `phase: 'cancelled'` and render the summary — whereas after
unmount no `setState` may fire at all. Slices H–K only ever needed the unmount guard, so this is
the one place the established pattern has to grow rather than be copied.

Other conventions carried from Slices H–K:

- Every `setState` after an `await` is guarded on `unmountedRef`, including in `finally`.
- No two `process` calls in flight: the loop is a single `async` function awaiting sequentially,
  held in a ref so re-renders never start a second one.
- `pauseRequestedRef` / `abortedRef` are refs, not state, so an in-flight loop observes the click
  immediately instead of reading a stale closure.
- No delay between `process` calls — the server's own budget check paces the run.
- `error` is the normalized `{code, message, status}` object thrown by `restClient`.

`pause()` calls `POST import/pause` and sets `pauseRequestedRef`; the loop halts at the next
decision point and stores the cursor. `resume()` calls `POST import/resume`, clears the flag, and
restarts the loop from that cursor. `cancel()` sets `abortedRef`, calls `POST import/cancel`, and
sets `phase: 'cancelled'`.

## Data flow

```
mount, importer_id present
  ├─ GET importers/{id}          → importer, or phase 'not-found'
  └─ GET import/active/{id}      → null      → phase 'draft' | 'idle'
                                 → active    → phase 'recovered'

Run (phase 'idle')
  POST import/prepare/{id}       → {log_id, total_records, total_chunks, reconciliation}
    │ 409 run_in_progress        → re-read import/active → phase 'recovered'
    │ 400 not_publishable        → phase 'draft'
    │ 422 invalid_importer       → phase 'error' + data.errors[]
    ▼
  loop, starting {chunk_index: 0, resume_offset: 0}
    POST import/process {importer_id, chunk_index, resume_offset}
      → setStats(response.stats)                    ← progress updates here, every chunk
      → decideNext(response, ctx)
           continue  → next iteration (throttled ⇒ show throttle note)
           halt      → phase 'paused', store cursor
           done      → phase 'completed'
           truncated → phase 'truncated'
           abort     → phase 'error' (no_progress)
```

The 409-on-prepare path matters: it is exactly what a second tab or a stale page hits, and
routing it back through `import/active` into `recovered` turns a dead end into a resume.

## Error handling

| Situation | Surface |
|---|---|
| `GET importers/{id}` 404 | `phase 'not-found'`, link back to the importer list |
| `prepare` 400 `not_publishable` | fall into `phase 'draft'` — the publish gate is the fix |
| `prepare` 409 `run_in_progress` | re-read `import/active`, enter `recovered` |
| `prepare` 422 `invalid_importer` | inline `role="alert"` listing `data.errors[]` |
| `prepare` 502 `source_fetch_failed` | inline alert with the server message + Retry |
| `publish` 422 `validation_failed` | `validationErrors` list inside `PublishGate` |
| `process` throws mid-loop | loop exits, `phase 'error'`, counters so far stay visible, Resume offered from the last cursor |
| `abort` `no_progress` | `phase 'error'` explaining the run stalled without advancing |
| `truncated` | warning summary: "processed N of M — the run ended early" |
| Any failure | never `console.*` (`.eslintrc.js:5` sets `no-console: 'error'`) |

Every alert is a visible inline region, because dispatched snackbars render nowhere.

## Counters shown

`processed`, `created`, `updated`, `failed`, plus `reconciliation.removed` / `.restored`.

**`skipped` is deliberately omitted.** `ImportResult::skipped()` (`src/Importer/ImportResult.php:48-51`)
has zero callers — `ImportEngine` and all three destinations only ever return
`created`/`updated`/`failed`. The counter is structurally always `0`, and rendering a permanently
zero metric implies a distinction the pipeline does not make. `RECREATE_PROMPT.md:476` lists it,
but the spec is out of date on this and on `errors` (which is a `string[]`, not a count).

Reconciliation labels avoid "deleted": `ReconciliationService` flips `post_status` to the custom
`removed` status registered at `Plugin.php:46-56` — nothing is deleted.

## Accessibility

- Progress bar: `role="progressbar"` with `aria-valuenow` / `aria-valuemin` / `aria-valuemax`
  and an accessible name.
- The live counter region is `role="status"` (polite) so screen readers get progress without
  interrupting; failures use `role="alert"` (assertive).
- `ConfirmDialog`: `role="dialog"`, `aria-modal="true"`, labelled heading, following
  `DeleteConfirmDialog`.
- Picker radios/buttons carry accessible names; every control is keyboard reachable.
- All strings via `__()` / `sprintf()` with `/* translators: */` comments on positional formats.

## Testing

**PHP** — mirroring `src/` under `tests/Unit/`:

- `ActiveRunEndpointTest` — route registration; `null` when no active run; the coerced payload
  for each of `pending`/`running`/`paused`; `importer_not_found`; cursor defaults to `0`/`0` when
  `stats.cursor` is absent.
- `ProcessImportEndpointTest` — a **regression test for the clobber**: prior stats carrying two
  errors plus a chunk producing one must store all three in order, not two. Plus cap behaviour at
  `MAX_ISSUE_ENTRIES`.
- `RunImportPageControllerTest` — asserts `id="flux-importer-run"`, the `flux-importer-app`
  wrapper, and the `<noscript>`, via `ob_start()`/`ob_get_clean()`.
- `MenuRegistrarTest` — updated for the third param; asserts the new submenu's slug, title,
  capability, and parent.
- `AssetEnqueuerTest` — the new screen maps to entry `run-import` and handle
  `flux-importer-run-import`.

**JS** — flat in `assets/admin/js/__tests__/`, `jest.mock` factories declared inline above the
imports with `__esModule: true`, role-based Testing Library queries:

- `runDecision.test.js` — **table-driven over every row of the decision table**, no mocking. This
  is where the subtle rules are pinned: budget-pause continues, user-pause halts, repeated offset
  aborts, short completion is `truncated`, `totalRecords === 0` is `done` not `truncated`, and an
  unrecognized `status` aborts rather than looping.
- `restClient.test.js` — extended: a rejection carrying `data.errors` surfaces them on the
  normalized error, and an error with no `data` still yields the existing three fields.
- `useImportRun.test.js` — `renderHook` with a mocked `restClient`: recovery into `recovered`;
  a two-chunk happy path reaching `completed`; pause halting the loop; a budget pause
  auto-continuing without a click; 409-on-prepare routing into `recovered`; no `setState`
  after unmount. Two cases specifically pin the three-ref split: **cancel mid-loop must still
  reach `phase: 'cancelled'` with its counters intact** (proving `abortedRef` is not the unmount
  guard), and unmount mid-loop must produce no state update at all.
- One test file per component, matching the existing one-test-per-file convention.

**Gates** (all must pass): `composer test`, `composer phpstan` (level 8), `composer style:check`,
`npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.

## Definition of done

A user can open **Run Import**, pick an importer saved by the wizard, publish it, watch it import
with live per-chunk counters, pause and resume it, reload the page mid-run and resume from where
it stopped, cancel it, and read a completion summary that reports every error the run hit.
