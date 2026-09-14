# Slice Q — Detect setup: design

Status: proposed
Spec authority: `RECREATE_PROMPT.md` §6 (AI endpoints), §9 (AI Copilot), §14 (wizard AI affordances)
Predecessor: Slice P (AI foundation and Suggest mappings), merged as `133998a`

---

## 1. Where this sits

Slice P built the AI foundation — provider registry, two clients behind one interface, structured answers with a single re-ask, a server-owned destination vocabulary, and one feature on Step 5 that proves the pattern. This slice adds the second feature on that foundation and nothing else: a **Detect setup** button on Step 2 that reads a sample of the source and proposes the destination, the record path and the unique fields.

It is deliberately the smaller half of what was originally sketched as one AI slice. The Copilot chat panel is a separate slice because it introduces a materially harder problem — a model-proposed patch that can write anywhere in wizard state — and because the API source config holds auth headers that must never reach a prompt. Splitting keeps that risk out of this slice.

Agreed order for the remaining work to 1.0:

| # | Slice | Why here |
|---|---|---|
| **Q (this)** | Detect setup | Small, reuses a foundation that is fresh, finishes the wizard's AI affordances |
| R | Extension surface | The largest untouched 1.0 deliverable: the per-record and lifecycle hooks, `window.fluxImporter`, `docs/EXTENDING.md`, the example plugin |
| S | Copilot chat | The expensive half of the AI arc |
| T | Live progress (SSE) | `import/stream/{id}`, transient writes, replay, reconnect |
| U | Onboarding | Depends on both detect-setup and chat |

## 2. Scope

- `POST ai/detect-setup` — one route, taking a source descriptor and returning a proposed setup.
- `SetupDetector` — the service, mirroring `FieldMappingSuggester` in shape and discipline.
- Server-owned vocabulary of post types and taxonomies, extracted so one authority serves both this and the existing destinations endpoint.
- A **Detect setup** button on Step 2, with a proposal card the user applies or dismisses.
- Browser-walk coverage of the disabled state and the rejection path, with no live provider call.

### 2.1 Out of scope

- The Copilot chat panel and `ai/chat` (Slice S).
- Per-importer `settings.ai.instructions` / `openByDefault`. The wizard's `buildPayload` replaces `settings` wholesale and `seedFromRow` reads only `settings.taxonomy`, so per-importer AI settings need those two functions extended. That work belongs with the chat slice that needs it.
- Onboarding (Slice U), which calls this endpoint but adds a whole flow around it.
- Streaming. Both clients are single-shot `wp_remote_request`.

## 3. Decisions

### 3.1 The endpoint takes a source descriptor, not records

`RECREATE_PROMPT.md` §6 gives the body as `{sampleData, availablePostTypes}`. Two deviations, both deliberate.

**The client never supplies the vocabulary.** Slice P established that the server builds the list of legal destinations itself and refuses anything outside it. `availablePostTypes` from the client would hand that authority back. The server enumerates public post types and taxonomies itself.

**The body is `{type, config}`, not a record array.** Step 2 already has two sibling routes with exactly this shape — `preview-records` and `detect-record-path` — and the wizard is standing on that step with a configured source in hand. Sending the descriptor means one round trip instead of two, no sample shuttled to the browser and back, and no new client-side fetch path. `manage_options` already gates every one of these routes, so pointing the fetch at a config is no new capability.

Request:

```json
{ "type": "file", "config": { "file_id": 42, "file_type": "json", "data_path": "products" } }
```

Response:

```json
{
  "entity_type": "post",
  "post_type": "product",
  "taxonomy": "",
  "record_path": "products",
  "unique_fields": [ "sku" ],
  "confidence": 0.82,
  "reasoning": "Each record has a sku and a price, which suits a product post type.",
  "dropped": [ { "value": "attachment", "field": "post_type", "reason": "unknown_post_type" } ]
}
```

Snake case throughout, matching the rest of the REST surface. `confidence` and `dropped` are not in the product spec but are carried over from `ai/suggest-mappings`, so both AI features report refusals the same way.

The endpoint resolves the config and fetches at most `SetupDetector::MAX_RECORDS` records through `SourceFactory`, the same path `preview-records` uses. A source that yields no records is a 400 `invalid_request`, not an AI call — there is nothing to detect from, and failing before the provider is both faster and free.

**This route accepts a `file_id` and refuses a `path`.** It must resolve through `FileResolver::resolveFromRequest()`, never `resolve()`. The plain method returns the config untouched when a `path` key is present, which is how `preview-records` has always worked — and that is tolerable there, because it returns the bytes to the same administrator who asked for them. This route sends them to a third-party provider, so a caller-supplied path would turn an arbitrary read into exfiltration: `{"type":"file","config":{"path":"…/wp-config.php","file_type":"csv"}}` would ship database credentials off-site.

`manage_options` is not a sufficient answer. On multisite a site administrator holds it without being a super admin, and on hosts that set `DISALLOW_FILE_EDIT` an administrator has no other arbitrary-read primitive. The constraint is the single most load-bearing rule in this slice: **do not "simplify" this call site back to `resolve()`.**

### 3.1.1 `record_path` matters most for API sources

File sources already get a record path without AI: `useDetectRecordPath` runs automatically after upload and writes `element_path` for XML or `data_path` for anything else. API sources have no such detection today, so `record_path` is the field that earns its place in this answer.

The proposal therefore treats an existing path as the default. When the source config already carries a path and the model proposes the same one, the proposal card omits the row entirely rather than offering a change that changes nothing. When they differ, the row is shown so the user can choose. Applying writes to `element_path` for an XML file source and `data_path` otherwise, reusing the key rule the file component already follows.

**Amended: a configured path is not a question the model can be asked.** The framing above — that `record_path` is the field earning its place in this answer — held only for a source that has no path yet. Both source branches apply the configured path *before* returning records (`FileSource::fetchJson()`, `ApiSource::fetchOnce()`), so once one is set the sample the model receives is the already-unwrapped list and the wrapper it would have to reason about is not in the message at all. Any non-empty `record_path` it answers with is therefore wrong by construction, and applying a wrong one makes `JsonProcessor::extract()` return `[]` — silently zeroing the source for the preview, Step 5 and the run alike. So when the resolved config already carries a record path the endpoint tells the detector so: the record-path instruction is omitted from the system prompt, and any proposed path is dropped in the post-filter with reason `path_already_set`. The endpoint knows the config and passes that fact in, rather than leaving the detector to infer it from a sample that cannot show it.

### 3.2 The detector cannot invent a destination

`SetupDetector` mirrors `FieldMappingSuggester` exactly: build a bounded prompt from a server-owned vocabulary, ask through `StructuredCompletion`, then post-filter the answer against that same vocabulary and report every refusal with a reason.

The vocabulary in the prompt:

- the three entity types, `post`, `user`, `term`;
- every public post type as slug and label;
- every public taxonomy as slug and label, with the post types it applies to;
- the source field paths found in the sample, offered as the fields the import can read;
- of those, the **scalar-valued** subset, which are the only legal unique fields.

**Amended: the unique-field vocabulary is narrower than the field list.** §3.2.1 below has `SourceFieldPaths` stop "at scalars and lists", so a list node such as `tags` legitimately gets a path — the general field list wants it, because `tags` is a real thing to map from. Reusing that same list as the unique-field vocabulary was the defect: `MappingPreviewer::valueAt` resolves such a path to the array itself and `ImportEngine::composeIdentity()` refuses a non-scalar and returns `null`, so a list path accepted as a unique field fails **every** record with `identity_unresolved` and the import cannot run at all. That is the same reasoning §3.2.1 already applied to a dotted key — a unique field the engine cannot read is worse than no proposal — carried through to the case it missed. `SourceFieldPaths::scalarPaths()` supplies the narrowed view, disqualifying a path that holds an array anywhere in the sample; the prompt still advertises the full path list for context, and only the identity candidates narrow.

### 3.2.1 The server derives the source paths itself

Step 2 has no field list. Step 5's `useSourceFields` builds one in the browser, but the wizard is not on Step 5 yet, so the server has to derive the paths from the sample it just fetched.

It cannot reuse the client's grammar. `useSourceFields` emits `items[].name` for an array of objects, while `MappingPreviewer::valueAt` splits on dots only and cannot resolve a `[]` segment. A unique field the engine cannot read is worse than no proposal at all.

So a small `SourceFieldPaths` collector walks the sample and emits only dot paths `valueAt` can resolve: it descends associative arrays and stops at scalars and lists. It lives beside `MappingPreviewer` because it is the inverse of `valueAt` and must stay in step with it. The pre-existing divergence between the two grammars is left alone; this slice only avoids proposing something unusable.

**A field name containing a literal dot is skipped.** `valueAt` splits on dots, so a flat key such as `seo.title` yields a path that resolves to nothing, and a source could also hold both `seo.title` and a nested `seo` → `title` whose paths collide. Rather than propose an identity field the engine reads as null — which would make `ImportEngine::composeIdentity()` return null for the whole record and every run duplicate content silently — the collector skips such keys entirely and does not descend through them. A source whose fields are all dotted therefore gets no unique-field proposal, which is the safe answer. Teaching `valueAt` to try a literal key before splitting would fix it properly, but that changes the import engine for every existing importer and belongs in its own slice.

The post-filter, applied to the model's answer:

| Field | Kept only when | Drop reason |
|---|---|---|
| `entity_type` | one of `post`, `user`, `term` | `unknown_entity_type` |
| `post_type` | a registered public post type, and `entity_type` is `post` | `unknown_post_type` |
| `taxonomy` | a registered public taxonomy, and `entity_type` is `term` | `unknown_taxonomy` |
| `unique_fields[]` | each is a path present in the sample | `unknown_source` |
| `unique_fields[]` | each is scalar-valued in the sample (§3.2) | `non_scalar_source` |
| `unique_fields[]` | each appears once | `duplicate_source` |
| `record_path` | a string | `invalid_record_path` |
| `record_path` | the source config does not already carry one (§3.1.1) | `path_already_set` |

A dropped `entity_type` voids the whole answer, since the other fields are meaningless without it: the endpoint then returns a 502 `ai_bad_response`. Anything else drops individually and the rest of the proposal survives.

Bounds mirror the suggester, except the sample cap, which `RECREATE_PROMPT.md` §9 sets at 3000 characters for detection: `MAX_RECORDS = 10`, `MAX_VALUE_LENGTH = 200`, `MAX_SAMPLE_CHARS = 3000`. The single-record hard cut uses `mb_strcut` so a multi-byte character is never split, matching the fix Slice P landed.

### 3.3 One authority for post types and taxonomies

`DestinationEndpoint` calls `get_post_types(['public' => true], 'objects')` and `get_taxonomies(['public' => true], 'objects')` inline. `DestinationFields` already owns the destination vocabulary but exposes only `coreFields()`, `taxonomiesFor()` and `isAllowed()`.

Two new methods on `DestinationFields` — `postTypes(): array` and `taxonomies(): array`, each returning slug-keyed labels — become the single authority. `DestinationEndpoint` is refactored onto them so the wizard's pickers and the detector's prompt can never disagree.

### 3.4 The button lives on Step 2 and proposes rather than applies

`ConfigureSourceStep` is the one place both the API and file branches pass through, so the button sits there, above the type-specific component. It is disabled when AI is off, with the same hint and Settings link Step 5 uses, and disabled until the source is configured enough to fetch — a `file_id` for a file source, a `url` for an API source.

The answer writes to three steps the user cannot see from Step 2: the record path on Step 2, the destination on Step 4, and the unique fields on Step 5. Applying that silently would be the worst kind of surprise, so **nothing is applied until the user says so**. The result renders as a proposal card naming each change in words:

> Destination: **Post → Product**
> Record path: **products**
> Unique field: **sku**
> Confidence **High** · *Each record has a sku and a price, which suits a product post type.*
> [ Apply ] [ Dismiss ]

Apply writes through the wizard's existing updaters: `setDestinationType`, `setPostType`, `setTaxonomy`, `updateSourceConfig` for the path key, and `updateMapping` for the unique fields. `updateMapping` replaces the whole object, so the current mapping is spread first — the same trap Slice P documented.

When Apply would overwrite something that already holds a value, it asks first through the shared `ConfirmDialog`, the same gate Step 5 uses and for the same reason. The trigger and the dialog's wording are built from one list of terms, so they cannot disagree: a term appears only when that value is both already set and actually named by this proposal. A proposal carrying no unique fields therefore neither writes them nor claims to. The dialog also fires when the proposal would **change an existing record path**, because a file source is given one automatically on upload and no component displays it — without that term the dialog would name the record path among what it overwrites while never appearing for it. It does not fire merely because a path exists, since that would nag on almost every file import and teach the user to click through.

**Apply must leave something visible.** The card is cleared on Apply, because it carries a live Apply button that would re-arm the dialog on a second click. But the values land on three steps the user cannot see from here, so clearing the card alone would return the screen to exactly its prior state with no acknowledgement. A `role="status"` line takes its place, naming where the values went: the destination on Step 4 and the unique fields on Step 5.

Two AI buttons now exist in the wizard, on Steps 2 and 5. They stay independent: neither triggers the other, and each has its own summary and error state, cleared when the user edits by hand.

### 3.5 Security and privacy

Unchanged from Slice P, and this slice adds no new exposure.

- The API key never leaves the server, never appears in a response, an exception message or a log. `AbstractHttpClient::redact()` already covers raw, URL-encoded and re-cased forms.
- Sample records leave the site. The AI tab already discloses this and the disclosure covers both features.
- The source config, which for an API source holds auth headers, is read on the server to fetch records. **Only the records reach the prompt.** The config itself is never serialised into prompt text. This is the single most important rule in this slice, and it gets its own test.
- `manage_options` on the route, inherited from `BaseEndpoint`.
- Model-supplied text is rendered by React as text, never as HTML.

## 4. Files

**New**

- `src/Ai/SetupDetector.php`
- `src/Importer/SourceFieldPaths.php`
- `tests/Unit/Ai/SetupDetectorTest.php`
- `tests/Unit/Importer/SourceFieldPathsTest.php`
- `assets/admin/js/shared/useDetectSetup.js`
- `assets/admin/js/create-import/components/DetectSetupButton.jsx`
- `assets/admin/js/create-import/components/SetupProposal.jsx`
- Jest files for the three above

**Modified**

- `src/Destination/DestinationFields.php` — `postTypes()`, `taxonomies()`
- `src/Api/Endpoints/DestinationEndpoint.php` — refactored onto those
- `src/Api/Endpoints/AiEndpoint.php` — the `ai/detect-setup` route
- `src/Plugin.php` — container wiring for `SetupDetector`
- `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` — the button and proposal
- `tests/e2e/run.mjs` — a disabled-state assertion and a rejection assertion
- `.claude/skills/importer-e2e/SKILL.md` — step count

## 5. Testing

PHP, behaviour over mocks, using the existing `FakeAiClient`:

- the prompt names every public post type and taxonomy, and no others;
- the prompt contains the sample records but **not** the source config, asserted against a config carrying an `Authorization` header;
- each post-filter branch drops its field and reports its reason;
- a dropped `entity_type` produces `ai_bad_response`;
- a `post_type` proposed alongside `entity_type: term` is dropped;
- the 3000-character cap holds, including for one oversized record, and leaves valid UTF-8;
- confidence is clamped to 0…1.

`SourceFieldPaths` gets its own tests: nested objects flatten to dot paths, a list is a leaf rather than a `[]` path, paths are unique and sorted across records, and every path it emits resolves through `MappingPreviewer::valueAt` on the record it came from.

Endpoint: 409 when AI is unconfigured, 502 for a provider failure and for a bad answer, 400 for a missing or unknown source type and for a source that yields no records, and `manage_options` asserted on the route.

JS: the button disabled when AI is off and when the source is unconfigured; the proposal rendering each field in words; Apply writing through every updater with the current mapping preserved; the confirm gate firing when a destination is already set; the summary clearing on a hand edit.

Browser walk: with AI off, the button is disabled and names Settings. With the invalid key the walk already saves, clicking it surfaces the provider's rejection inline with the key redacted, and Step 2 stays usable. No live provider call, as always — the walk's must-use stub answers both provider hosts locally.

## 6. Risks

**The proposal writes to steps the user cannot see.** Mitigated by never applying without an explicit click, naming every change in words first, and confirming before overwriting existing values.

**Two AI features can disagree.** Detect setup proposes unique fields; Suggest mappings also proposes them. Both are proposals the user applies, and neither runs automatically, so the later one simply wins. Worth stating in the UI copy rather than engineering around.

**A site with no public custom post types** gets a vocabulary of `post` and `page` only, and the model will propose one of them. That is correct behaviour, not a defect.

**Detection quality is unmeasurable here.** No live call happens in any automated test, so the walk proves the plumbing and the refusal path, never the answer's quality. That is the same trade Slice P made and it is the right one.
