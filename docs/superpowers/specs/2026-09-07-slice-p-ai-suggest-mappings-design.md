# Slice P — AI foundation and Suggest mappings: design

**Status:** approved
**Date:** 2026-09-07
**Branch:** `slice-p-ai-suggest-mappings`
**Depends on:** Slices A–O (all merged; `main` at `ba53c6d`)

## 1. Where this sits

`RECREATE_PROMPT.md` §9 describes an AI Copilot: a provider client, three services
(setup detection, mapping suggestions, chat) and four endpoints, plus wizard
affordances (§14) and an onboarding flow (§19a.1). Nothing of it exists in `src/`
or `assets/` today. It is three subsystems, so it is built in three slices:

| Slice | Delivers |
|---|---|
| **P (this one)** | The provider clients, the `ai` settings section and tab with "Test connection", and **Suggest mappings** on Step 5 |
| Q | "Detect setup" on Step 2 and the Copilot chat panel with patches accepted into wizard state |
| R | The first-run onboarding flow and "Re-run onboarding" in Settings |

P first because Suggest mappings is the most constrained and the most valuable of
the three features: Step 5 already has sample records, the source field paths, the
transform names and the destination type in hand, and the set of legal destination
keys is finite, so "the model must not invent keys" can be enforced on the server
rather than hoped for. Building it exercises the whole chain — settings, client,
structured answers, post-filtering, wizard state — that Q and R reuse.

## 2. Scope

- Settings: an `ai` section (`provider`, `api_key`, `model`, `instructions`) and an
  **AI** tab with a "Test connection" button.
- A filterable provider registry and two clients (OpenAI, Anthropic) over
  `wp_remote_request`, no SDKs.
- `GET ai/providers`, `POST settings/ai/test`, `POST ai/suggest-mappings`.
- A "Suggest mappings" button on Step 5 that fills the step and explains itself.
- The browser walk proves the plumbing with a deliberately bad key. No live
  provider call is made in automated tests.

### 2.1 Out of scope

Detect setup, chat, onboarding, suggesting filters (all later slices). Exposing the
destination vocabulary over REST for the picker to consume — the JS picker keeps its
own copy of the list; the server-side class added here is the authority for the
suggester only, and the duplication is recorded. Provider ids beyond the two
built-ins (see §4.2).

## 3. Decisions

### 3.1 Settings keys match the predecessor plugin

The option is shared with the predecessor (`FluxImporter/flux-importer`), which
stores `ai.provider`, `ai.api_key` and `ai.model`. This slice declares exactly those
names plus `ai.instructions`, so a site migrating from it keeps its stored key and
model without a migration. Declaring the section means Slice O's rules now apply to
it: reads return it, `api_key` is a secret that never leaves the server, and reset
and uninstall remove it.

| Key | Type | Default | Notes |
|---|---|---|---|
| `ai.provider` | enum `''`, `openai`, `anthropic` | `''` | empty means AI is off |
| `ai.api_key` | string, secret, max 512 | `''` | lockable by `FLUXIMPORTER_AI_API_KEY` |
| `ai.model` | string, max 128 | `''` | empty means the provider's default model |
| `ai.instructions` | text (multi-line), max 4000 | `''` | prepended to every prompt |

Two schema types are new. **`enum`** carries a `values` list; anything else is
`invalid`. **`text`** is a multi-line string sanitised with
`sanitize_textarea_field`, because `sanitize_text_field` collapses newlines and
would mangle instructions. `SettingsStore` gains `ai()` returning the four stored
values as-is — `AiClientFactory` resolves the provider default model, and only
reuses a stored model for the same provider — and `aiConfigured(): bool` — provider
non-empty and key non-empty.

### 3.2 Providers: a registry, two clients, one interface

`ProviderRegistry` holds, per provider id: label, base URL, default model and a
list of suggested models, filtered through `flux_importer_ai_providers` (the name
§19.4 reserves). Built-ins:

| Id | Base URL | Default model | Suggestions |
|---|---|---|---|
| `openai` | `https://api.openai.com/v1` | `gpt-4o-mini` | `gpt-4o-mini`, `gpt-4o` |
| `anthropic` | `https://api.anthropic.com/v1` | `claude-haiku-4-5-20251001` | `claude-haiku-4-5-20251001`, `claude-sonnet-5`, `claude-opus-5` |

The model is free text in the UI with those as suggestions, because any hard-coded
list goes stale; the filter can change labels, base URLs, defaults and suggestions.
Adding a whole new provider also needs a client implementation, so provider ids are
fixed to the two built-ins in this slice; the enum in §3.1 says so.

`AiClientInterface` has two methods: `complete(string $system, string $user): string`
returns the assistant's text; `listModels(): list<string>` returns model ids.
`OpenAiClient` posts to `/chat/completions` with a system and a user message and
reads `choices[0].message.content`; `AnthropicClient` posts to `/messages` with
`system`, one user message, `max_tokens` 2048 and the `anthropic-version` header,
and reads `content[0].text`. Both use `listModels()` against `/models`. Both extend
an `AbstractHttpClient` that owns the one `wp_remote_request` call: 60-second
timeout, JSON body, and every failure — `WP_Error`, a non-2xx status, a body that
is not JSON, a response without the expected text — becomes an
`AiRequestException` whose message never contains the key (the key is replaced
with `***` in any provider text before it is rethrown) and carries the provider's
own message where there is one, because "401 Unauthorized: invalid x-api-key" is
what the user needs to see.

`AiClientFactory` reads the store and builds the client for the configured
provider; `create(array $override = [])` accepts a draft provider/key/model so
"Test connection" can try values that are not saved yet. When provider or key is
empty it throws `AiNotConfiguredException`, which endpoints turn into a 409
`ai_not_configured` with a message that says where to fix it.

### 3.3 Structured answers

Services ask for JSON and parse it themselves. `JsonAnswer::parse(string): array`
trims the text, strips a ```` ```json ```` fence if present, and decodes; anything
that is not a JSON object is a failure. `StructuredCompletion::ask($system, $user)`
tries once, and on a parse failure asks once more with the model's previous answer
quoted and the instruction to return only the JSON object; a second failure is an
`AiBadResponseException` (502 `ai_bad_response`). That is the "re-ask once, then
fail cleanly" rule from §9.

### 3.4 The suggester cannot invent keys

`FieldMappingSuggester::suggest(records, sourceFields, entityType, postType,
taxonomy, instructions)` builds the prompt from:

- up to 10 sample records, each value truncated to 200 characters, the whole
  sample capped at 12 000 characters;
- the flattened source field paths Step 5 already computed;
- the **allowed destination vocabulary**, produced server-side by a new
  `DestinationFields` class that becomes the PHP authority for what the JS
  `DestinationFieldPicker` hard-codes today: the core fields per entity
  (`post_title`, `post_content`, `post_excerpt`, `post_status`, `post_date`,
  `post_author`, `post_name`; `user_login`, `user_email`, `user_pass`, `user_url`,
  `user_registered`, `display_name`; `term_name`, `term_slug`,
  `term_description`), the `meta_<key>` prefix, and `tax_<taxonomy>` for the
  public taxonomies registered on the chosen post type;
- the registered transform names from `MappingTransforms`, which are `trim`,
  `lowercase`, `uppercase`, `strip_tags`, `absint`, `intval`, `to_bool` — not the
  list §9 guesses at;
- the user's instructions from settings, verbatim, after the rules.

The answer shape is fixed: `title_source`, `content_template`, `mappings` (each
`source`, `destination`, `transform`), `unique_fields`, `confidence` (0–1),
`reasoning` (one sentence). The suggester then **post-filters**: a mapping whose
`source` is not one of the source paths, whose `destination` is not in the
vocabulary (a `meta_` key must match `[a-z0-9_]+`; a `tax_` slug must be one of
the allowed taxonomies), or whose `transform` is not registered is removed and
listed under `dropped` with a reason; `unique_fields` and `title_source` are
filtered to known source paths; confidence is clamped. The client sees exactly
what will be applied and what was refused.

### 3.5 Endpoints

`AiEndpoint`, on the plugin namespace behind the usual `manage_options` check:

- **`GET ai/providers`** → `{ providers: [{ id, label, default_model, models }],
  configured: bool, provider: string }`.
- **`POST settings/ai/test`** — body `{ provider, api_key?, model? }`; omitted
  values fall back to what is stored, so the button works before and after a
  save. Calls `listModels()`: a valid key answers 200
  `{ ok: true, models_count, model_listed }` where `model_listed` says whether
  the chosen model appears in the list (a warning in the UI, not a failure); a
  rejected key answers 502 `ai_request_failed` with the provider's message.
- **`POST ai/suggest-mappings`** — body `{ sample_records, source_fields,
  entity_type, post_type, taxonomy }`. 400 `invalid_request` when there are no
  records or no fields; 409 `ai_not_configured`; 502 `ai_request_failed` or
  `ai_bad_response`; otherwise 200 with the suggester's result. The endpoint
  raises the PHP time limit to 120 seconds first, because a provider call can
  outlast a shared host's default 30.

The client sends the records it already has rather than the server re-fetching
the source: no second fetch, no duplicated flattening, and the endpoint stays a
pure function of its input. The vocabulary and transform list are never accepted
from the client.

### 3.6 Step 5

The wizard learns whether AI is on from one boolean the enqueuer localises,
`aiConfigured`, read from `SettingsStore::aiConfigured()` — no extra request on
every wizard load. `AssetEnqueuer` therefore takes the store as a third
constructor argument.

`useSourceFields` starts returning the sample records it already fetches, so
`MappingStep` can send them. A **Suggest mappings** button sits beside "Add
mapping". When AI is off it is disabled with the text "Connect a provider under
Settings → AI to get suggestions." When it runs it shows a busy state; on success:

- if the step has no rules yet, the suggestion is applied at once through the
  existing `rulesToMapping()` with `title_source`, `content_template` and
  `unique_fields` in the reserved set, so the rest of the step — preview,
  pickers, save — sees an ordinary mapping;
- if rules exist, a confirm dialog asks before replacing them;
- a summary under the rules shows a confidence chip (high ≥ 0.75, medium ≥ 0.4,
  low below), the reasoning line, and "N suggestions were dropped because they
  named unknown fields" when applicable.

A failure renders inline with `role="alert"` and the server's message; a 409
points at Settings. The confirm dialog is the run page's `ConfirmDialog` moved to
`shared/` and re-exported from its old path, so two pages do not carry the same
component.

### 3.7 The AI tab

Between General and Advanced. Provider `SelectControl` (None, OpenAI, Anthropic,
from `GET ai/providers` with a static fallback), the existing `SecretField` for the
key (locked when the constant is defined), a model `TextControl` whose `<datalist>`
carries the provider's suggestions and whose help text names the default when
empty, an instructions `TextareaControl`, a disclosure sentence — "When you use
AI features, sample records from your source are sent to the provider you choose."
— and **Test connection**, disabled until a provider is chosen. It posts the
draft's provider, model and, only if the user typed one, the key; the result is an
inline `Notice`: success with the model count and a warning if the model is not
listed, or the provider's error. The reset dialog's copy now says saved
credentials, Redis and AI, are removed.

### 3.8 Security and privacy

The key is a secret under Slice O's rules: never returned, replaced/cleared/kept on
write, redacted from every exception message and never logged. All routes require
`manage_options`. The suggester sends sample data to a third party only when the
user clicks the button, and the tab says so. Nothing in this slice runs without a
click.

## 4. Files

**PHP — new**
- `src/Ai/ProviderRegistry.php`, `src/Ai/AiClientInterface.php`,
  `src/Ai/AbstractHttpClient.php`, `src/Ai/OpenAiClient.php`,
  `src/Ai/AnthropicClient.php`, `src/Ai/AiClientFactory.php`,
  `src/Ai/JsonAnswer.php`, `src/Ai/StructuredCompletion.php`,
  `src/Ai/FieldMappingSuggester.php`, `src/Ai/Exceptions/AiRequestException.php`,
  `src/Ai/Exceptions/AiNotConfiguredException.php`,
  `src/Ai/Exceptions/AiBadResponseException.php`,
  `src/Destination/DestinationFields.php`, `src/Api/Endpoints/AiEndpoint.php`.

**PHP — modified**
- `src/Settings/SettingsSchema.php` (the `ai` fields), `SettingsValidator.php`
  (`enum`, `text`), `SettingsStore.php` (`ai()`, `aiConfigured()`).
- `src/Admin/AssetEnqueuer.php` (`aiConfigured`), `src/Plugin.php` (wiring).
- `tests/wp-functions.php` (`sanitize_textarea_field`, `get_object_taxonomies`
  if absent).

**JS — new**
- `assets/admin/js/shared/ConfirmDialog.jsx` (moved), `shared/useAiProviders.js`,
  `shared/useSuggestMappings.js`, `shared/useTestAiConnection.js`.
- `assets/admin/js/settings/components/AiTab.jsx`.
- `assets/admin/js/create-import/components/SuggestMappingsButton.jsx`,
  `components/SuggestionSummary.jsx`.

**JS — modified**
- `shared/useSourceFields.js` (returns `records`), `create-import/steps/MappingStep.jsx`,
  `run-import/components/ConfirmDialog.jsx` (re-export), `settings/SettingsPage.jsx`
  (the tab), `settings/components/ResetDialog.jsx` (copy).

**Docs / e2e**
- `tests/e2e/run.mjs`: AI-off before the post walk, AI tab with a bad key before
  the term walk, Step 5 in both states.

## 5. Testing

**PHP.** Registry defaults and filter; each client's request (URL, method,
headers, body, timeout) and response parsing against the HTTP fakes, including
redaction of the key from an error message; factory not-configured and override;
`JsonAnswer` fence stripping and rejection of non-objects; `StructuredCompletion`
re-asks exactly once; the suggester's prompt contains the vocabulary and transform
list and its post-filter drops an invented destination, an unknown source path and
an unknown transform and clamps confidence; `DestinationFields` per entity and
taxonomy; schema/validator/store for the four fields, the two new types and
`aiConfigured()`; the endpoint's 400/409/502/200 paths and the test route's
fallback to stored values; the enqueuer localises `aiConfigured`; container wiring.

**JS.** The hooks; `useSourceFields` exposes records; the button's three states;
apply into an empty mapping; confirm-then-replace; the summary's chip thresholds and
dropped count; the AI tab's controls, the key through `SecretField`, Test
connection success/warning/error; the moved dialog still renders on the run page.

**Browser.** Steps added to `tests/e2e/run.mjs`: set the provider to None and
save; the post walk's Step 5 shows the button disabled with the Settings hint;
choose Anthropic, type a deliberately invalid key, save (the tab reports a key is
saved), Test connection shows the provider's rejection; the term walk's Step 5
clicks Suggest mappings and shows the same rejection inline without breaking the
step; reset at the end. Teardown restores the site's option as Slice O documented.

## 6. Risks

| Risk | Mitigation |
|---|---|
| Provider APIs change shape | One parsing method per client, pinned by fake-response tests; the filter can swap base URLs |
| A shared host kills the request at 30 s | `set_time_limit(120)` at the endpoint; 60 s HTTP timeout; the UI stays responsive because the call is one request |
| The model returns near-miss keys (`post_titles`) | Dropped and reported, never applied; the user sees why |
| Predecessor's stored `ai.model` names a model that no longer exists | Test connection warns `model_listed: false`; the first real call surfaces the provider's error verbatim |
| Test site outbound HTTPS blocked during the walk | The walk accepts any `role="alert"` provider error text, not a specific code |
