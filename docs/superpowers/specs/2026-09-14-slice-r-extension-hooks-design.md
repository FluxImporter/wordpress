# Slice R — the per-record and per-run hook surface: design

Status: proposed
Spec authority: `RECREATE_PROMPT.md` §19.4 (per-record hook surface), §19.6 (field routing), §19.7 (stability guarantees)
Predecessor: Slice Q (Detect setup), merged as `9b4d462`; the path-hardening fix, merged as `6f15c74`

---

## 1. Where this sits

`RECREATE_PROMPT.md` §19.4 is titled "Per-Record Hook Surface (must exist, names are stable)" and §19.7 makes those names public API: "Breaking changes require a major version bump and a shim." **None of the fifteen names it lists exist.** Nine filters exist in the codebase, and every one is a one-shot registry or factory filter resolved at construction time. Nothing fires inside `import()` or `processChunk()`.

That is the largest untouched deliverable left before 1.0, and it is the one with the longest shadow: the moment anyone ships a plugin against these names, they are frozen.

### 1.1 The extension surface is a programme, not a slice

Mapping the code turned up more missing than the hook list implies:

- `DestinationRegistry` has no `register()` method, which §19.3's documented Path B calls directly.
- `DestinationInterface` has no `supports(string $field)` and no `getFieldDefinitions(string $postType)`, both of which §19.3 and §19.6 require.
- There is no `GET destinations/fields` route.
- §19.6's five-step field routing does not exist. `MappingPreviewer::walkRules()` has a fixed three-bucket model: a destination key matches a core field, a `meta_` prefix or a `tax_` prefix, and anything else becomes an `unknown_destination` warning.
- Nothing on the JavaScript side looks up the `component` name that `SourceRegistry` already returns per source type.

So the work splits into three slices, each provable on its own:

| Slice | Delivers |
|---|---|
| **R (this)** | The §19.4 per-record and per-run hooks, and the per-name transform filter |
| S | Destination extensibility — `register()`, `supports()`, `getFieldDefinitions()`, the fields route, and §19.6's routing order |
| T | The `window.fluxImporter` global, the worked example plugin, the integration test, and `docs/EXTENDING.md` |

R comes first because the names are the contract everything else leans on, and because S's routing order is defined in terms of R's filters.

## 2. Scope

- The five per-record filters and two per-record actions from §19.4.
- The seven per-run lifecycle actions from §19.4.
- The per-transform-name filter `flux_importer/mapping/transform/{name}`.
- **A failure path, which does not exist today** — see §3.5.
- A test-double extension exercising the whole surface together, so the hooks are proved to compose rather than only to fire.

### 2.1 Out of scope

- Destination extensibility and §19.6's routing order (Slice S). This slice adds the filters that routing order will *use*; it does not reorder the routing.
- The JavaScript global, the example plugin and `docs/EXTENDING.md` (Slice T). The hook reference table lands with the docs.
- Renaming any existing hook. §19.7 freezes names, and three of the nine existing ones already disagree about separators (`flux_importer/…`, `flux_importer_…`, `flux-importer/…`). That inconsistency is inherited and stays.

## 3. Decisions

### 3.1 The names come from the spec verbatim, inconsistency included

§19.4's table is the authority. Where its names disagree with each other stylistically, they are still what a third party will write. No normalising.

### 3.2 Field-level filters live in `MappingPreviewer`, and therefore fire during preview

`ImportEngine::walkRules()` is a thin proxy to `MappingPreviewer::walkRules()`, which is also what the wizard's live preview calls. So `flux_importer/map_field_value` and `flux_importer/is_custom_handler_field` fire on preview requests as well as on imports.

**That is deliberate.** A preview whose values differ from what the import will write is a preview that lies, and the mapping step exists precisely to let a user check the outcome before committing. Third-party code must therefore be safe to run on a read-only preview: the docs say so, and `handle_custom_field` — the one hook that *persists* — is the exception and fires only in the engine.

### 3.3 `mapped_data` fires where everything is in scope at once

`ImportEngine::import()` has one point where the bucketed fields, the title, the content, the composed identity and the importer id are all live: between `walkRules()` and the construction of `DestinationPayload`. The payload is `final` with readonly properties, so the filter shapes the arrays *before* construction rather than mutating an object afterwards.

### 3.4 `find_existing_post` hooks inside each destination, not the engine

The create-versus-update decision is not the engine's. Each destination's `upsert()` calls its own private lookup keyed on the `_flux_importer_id` and `_flux_unique_value` meta pair, then branches. The filter therefore sits in all three destinations, at the point the lookup returns, so a third party can supply an id the core query would not have found — the WooCommerce-SKU case §19.4 names.

Its documented signature says `?int $postId`, which reads post-shaped. It applies to users and terms too; the parameter is the found entity id for whichever destination is running. The name is frozen by §19.7 and stays as written.

### 3.5 The failure path has to be built before it can be hooked

`flux_importer/import/failed` is specified as `(string $importerId, \Throwable $e)`. **Nothing currently catches a throwable anywhere in the run.** `ChunkedProcessor::processChunk()` does not throw, `ProcessImportEndpoint` has no try/catch around it, and a destination write that raised would propagate to the REST dispatcher — leaving the log row stuck in `running` for ever, with no terminal state and no way for the UI to stop polling.

That is a defect in its own right, independent of extensibility: a run that dies leaves a row that never resolves. This slice fixes it. `ProcessImportEndpoint` wraps the chunk call, marks the log `failed` with the error recorded in its stats, fires the action, and returns a clean 500-class response rather than an unhandled fatal.

The action fires **after** the log reaches its terminal state, so a listener that inspects the row sees `failed` rather than a value about to change.

### 3.6 The lifecycle actions attach to real transitions, not to convenient lines

| Action | Fires |
|---|---|
| `import/started` | In `PrepareImportEndpoint`, once, after the log row is created — the only place a run's identity first exists |
| `import/chunk_completed` | In `ProcessImportEndpoint`, after the chunk's stats are merged and persisted. The third argument is the **run's accumulated figures**, not a per-chunk delta — see below |
| `import/completed` | At both completion paths — a `chunk_not_found` result and a last chunk that ends on its boundary — and **not** when the run was cancelled concurrently |
| `import/failed` | §3.5 |
| `import/record_created`, `record_updated`, `record_skipped` | In `ChunkedProcessor`'s record loop, which is the only scope holding the record and the mapping the signature requires. Not in `recordResult()`, which receives the result alone — threading two more parameters into a tallying method to satisfy a hook would be the tail wagging the dog |

A paused run fires nothing. Pausing is the budget asking to be called again, not an outcome.

**Why `chunk_completed` carries the accumulated figures.** This was decided twice. The first reading was the accumulated total; it was changed to a per-chunk delta on the argument that an index paired with numbers that are not that chunk's is incongruous, and that the total is recoverable from the log row while a delta is not. Review then showed the delta is not deliverable: `ChunkedProcessor` resets its counter on every call and resumes mid-chunk from an offset, so a chunk spread over several requests has each request counting only its own slice, and only the completing request announces. A four-record chunk under a tight budget announces one. The delta was therefore wrong on exactly the path chunking exists to serve, and a listener accumulating it would silently undercount with no way to notice.

Getting a true per-chunk figure needs a snapshot persisted across requests — real machinery in a hot path, for a hook whose job is progress reporting. The accumulated total is correct on every path, needs nothing, and is what a progress listener wants. The congruence argument was aesthetic and loses to correctness.

### 3.7 The per-name transform filter wraps application, not registration

`flux_importer/mapping_transforms` already exists and replaces the whole registry once per construction. The per-name filter is different: it fires per value, inside `MappingTransforms::apply()`, so an extension can adjust a single named transform's result without owning the registry. An unregistered name still passes the value through unchanged, and the filter fires for it too — that is how a third party adds a transform name the registry does not know.

### 3.8 Every hook is proved to compose, not merely to fire

A test asserting `did_action()` incremented proves almost nothing. Each hook gets a test that asserts the *arguments it received* and the *effect of returning something different*. On top of that, a single test-double extension registers against the whole surface at once and runs a small import end to end, asserting the record that lands carries every one of its modifications. If the hooks only work in isolation, that test fails.

## 4. Files

**Modified**

- `src/Importer/MappingPreviewer.php` — `map_field_value`, `is_custom_handler_field`
- `src/Importer/ImportEngine.php` — `mapped_data`, `handle_custom_field`, `before_import`, `after_import`
- `src/Destination/PostDestination.php`, `UserDestination.php`, `TermDestination.php` — `find_existing_post`
- `src/Importer/MappingTransforms.php` — the per-name filter
- `src/Importer/ChunkedProcessor.php` — the three per-record actions
- `src/Api/Endpoints/PrepareImportEndpoint.php` — `import/started`
- `src/Api/Endpoints/ProcessImportEndpoint.php` — `chunk_completed`, `completed`, `failed`, and the failure path itself

**New**

- `tests/Support/FakeExtension.php` — the test-double extension
- Test files per touched class, plus one integration test for the composed case

## 5. Testing

For each hook: the arguments it receives, in order and by type; that a listener's return value changes the outcome; and that the surrounding behaviour is unchanged when nothing is listening. The last matters most — this slice touches the hot path of every import, and a site with no extensions must behave exactly as it does today.

Specifically worth pinning:

- `map_field_value` fires during a preview request, with the same arguments as during an import.
- `handle_custom_field` returning `true` stops the default meta write, and returning `false` does not.
- `find_existing_post` returning an id makes the run update that entity rather than create one, in all three destinations.
- A throwing destination leaves the log row `failed`, not `running`, and fires `import/failed` with the throwable.
- A cancelled run does not fire `import/completed`.
- The transform filter fires for a name the registry does not know.

Regression: the full suite must pass unchanged with no listeners attached, and the browser walk must be unaffected.

## 6. Risks

**These names are frozen on release.** §19.7 makes them public API, so a wrong argument order costs a major version and a shim. Every signature in this slice is copied from §19.4's table rather than designed.

**`record_skipped` carries `0` as its entity id.** A skipped result never has one, and `0` is WordPress's no-such-post sentinel. Every destination already converts a `0` insert result into a failure, so `record_created` and `record_updated` can never legitimately carry it — the sentinel is unambiguous inside this codebase. But §19.4's table says only `int $postId` for all three, so an extension author reading the frozen signature has no way to learn it. **Slice T's hook reference must state it**, or a listener will reasonably treat that argument as always a real id.

**A throwing listener can strand a run, and this slice creates that risk.** An action that fires before its terminal write leaves the row mid-state if a listener raises — `import/started` throwing leaves it `pending`, which counts as active and wedges the importer behind a run that never began. Every lifecycle action that fires *before* its terminal write is therefore guarded and routes a raising listener onto the failure path. The completion announcements are deliberately unguarded: they follow their terminal write, so a throw there costs the response but leaves a run that has already resolved.

**Third-party code now runs in the hot path of every record.** A slow or throwing listener degrades or breaks an import. The failure path in §3.5 means a throwing listener now produces a failed run with a recorded error rather than a stuck one, which is the honest outcome.

**Preview executes extension code.** §3.2 accepts this deliberately, but a third party that assumes "my filter only runs during an import" will be surprised. The docs in Slice T must say so plainly.
