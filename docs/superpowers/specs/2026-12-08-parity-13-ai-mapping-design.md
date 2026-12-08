# Parity slice 13 — AI mapping suggestions: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 18, its Global Constraints and Decision P10; the shared fixture `docs/shared/fixtures/ai-suggest-cases.json`
(emdash `d101c33`, PR #133); EmDash `plugin/ai/payload.ts`, `reply.ts`, `provider.ts`, `anthropic.ts`,
`openai-compatible.ts`, `settings.ts`, `rate-limit.ts`, `merge.ts`, `plugin/suggest.ts`, `engine/suggest.ts`
(emdash `d101c33`); the M6d spec `docs/superpowers/specs/2026-11-19-flux-import-m6d-ai-mapping-design.md`; the site
guide `emdash/guides/ai-mapping.md`; controller Ruling 58 (Task 16).
Predecessor: parity slice 12 (WordPress `107146f`); slice 11 (Ruling 58, lookups never suggested)

---

## 1. What this slice delivers

- **`POST flux-importer/v1/ai/suggest-mappings`** now answers as EmDash's suggestion route does after its provider
  step: the fields of the target the Map step's draft leaves empty go to the provider in EmDash's payload, with
  EmDash's system prompt and JSON reply schema; the reply is validated by EmDash's rules; each kept pairing comes back
  as a **template field mapping** (`type`, `from` and the options its values read with), keyed by the WordPress field
  target, with the key and slug as `{ from }`.
- **Nothing invented survives.** The model can only answer for the targets it was sent. A target it invents
  (`meta:anything`, `tax_category`, a lookup), a key not in the sample, a repeated field or key, and an option the
  values don't read with are dropped and counted, as EmDash counts them.
- **Lookups are never suggested** (Ruling 58, EmDash's `reference_not_suggested`): `post_author`, `post_parent` and
  `role` are never sent, and the Map step drops an answer for one.
- **Provider failures are warnings, never errors** (EmDash Ruling 35): the Map step keeps the suggestions by name and
  says why in EmDash's words.
- **The Map step merges the answer as EmDash merges it**: an AI item is final for its field (an empty one included), a
  row name matching filled from a key the AI took is emptied, and name matching fills what is left.
- **A shared fixture** pins the payload, the reply rules, both providers' requests and envelopes, the timeouts and the
  status codes: `ai-suggest-cases.json`, generated from EmDash's own functions (emdash PR #133).

The **Detect with AI** button (`ai/detect-setup`) and the AI settings' instructions stay WordPress-only, outside parity
(Task 18: "the rewrite's AI chat stays WordPress-only").

No database change (version 19 stays). No admin style change.

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| D1 | **The prompt and schema are EmDash's, word for word.** `SuggestReply::SYSTEM_PROMPT` and `SuggestReply::schema()` equal the fixture's `system` and `schema`, key order included. The user message is the escaped payload between `<import_data>` and `</import_data>`. The site owner's AI instructions (`ai.instructions`) are no longer added to the mapping prompt: EmDash's prompt is static and the instructions are untrusted text in the system role. They still go to Detect with AI. | `reply.ts:35-88`; `payload.ts:75-77`; spec "Prompt-injection defences". |
| D2 | **The payload** is EmDash's `{ collection, fields, source, records }`: at most 100 fields and 200 keys (keys over 200 characters left out), up to 5 records whose values are cut to 200 code points (`JSON.stringify` for non-strings, written as JavaScript writes them by `JsonValue::encode`), `<`, `>`, `&`, U+2028 and U+2029 as JSON escapes, held under 48 KiB by EmDash's seven reductions in order. Over the cap after reduction 7: no call and no count (`ai_payload_too_large`). | `payload.ts:11-217`; the fixture's `payloads` (7 cases). |
| D3 | **WordPress's targets as EmDash fields.** `collection` is the post type (its label), `{ user, Users }`, or the taxonomy (its label). Each target is sent with an EmDash type, which picks its mapping type by EmDash's table: post `post_title` string, `post_content` portableText, `post_excerpt` text, `post_status` string, `post_date` datetime, `menu_order` integer, `post_thumbnail` image; user `user_login`, `user_email` (required), `user_pass`, `display_name`, `first_name`, `last_name` string, `description` text, `user_url` url; term `name` (required), `parent` string, `description` text. Custom field rows the Map step lists (`meta:`, `acf:`, a registered prefix, each checked by `TemplateValidator::fieldTargetProblem`) are sent as `string`, labelled by their name: WordPress meta has no type. Taxonomies are never sent, as EmDash never suggests them. | `engine/suggest.ts:55-70`, `:525-558`; the guide's "What is never suggested". |
| D4 | **Lookups.** `post_author`, `post_parent` and `role` are not in the list sent, and the answer carries EmDash's `reference_not_suggested` warning naming them. The Map step's `fromAi` also skips an answer for a field `suggestable()` refuses. The term `parent` stays suggestable, as slice 11 left it. | Ruling 58; `engine/suggest.ts:534-555`. |
| D5 | **Value checks** (`SuggestMapper`): numbers try EmDash's five separator sets in order; dates its ISO, `unix`, `unixMs` and seven formats, with no format when day-first and month-first both read every value; Portable Text is `html` when a value holds a tag, else `text`. The model's `dateFormat`, `decimalComma` and `portableTextFormat` replace them only for the right type and only when every sampled value reads with them (`ai_option_dropped` otherwise). Through WordPress's own converters (`ValueConverters::number`, `::date`). `select` and `multiSelect` have no mapping: WordPress has no option fields. | `engine/suggest.ts:291-496`; `reply.ts:178-211`. |
| D6 | **The reply** is decoded with objects as `stdClass`, so an object and a list stay apart, and must match the schema exactly (no other property, every one present, at most 200 items), else `ai_invalid_output`. A field is answered by its first item; a key used twice leaves the second field without one (`ai_duplicate_key`); the slug may not be the key column or a key a field took. The key and slug are kept from the draft when it has them (EmDash's base template). | `reply.ts:90-265`; the fixture's `replies` (10 cases). |
| D7 | **Settled fields and kept keys.** The Map step sends the draft as it stood before this round's name matching (rows set by hand or from a template), plus the fields name matching settled: a key equal to the field's own name or label, EmDash's exact-name rule. Those fields aren't sent, nor are the keys they, the slug or the taxonomies use; the key column always is. | `plugin/suggest.ts:433-457` (Ruling 51); `merge.ts:118-219`. |
| D8 | **The merge** happens in the browser (`fromAi`), since name matching runs there: AI items replace name matching's rows for their fields, `from: null` included; the AI's key and slug replace name matching's; rows name matching filled from a key the AI took are emptied, then name matching fills the rows left with the keys left (EmDash's "next free candidate"). Rows set by hand are never touched. | `merge.ts:153-187`. |
| D9 | **The answer** is `{ method, ai: { available, provider?, model? }, key, slug, fields: [{ field, from, confidence, rationale, origin: "ai", mapping? }], template: { key?, slug?, fields }, warnings, sent }`: EmDash's reply fields for the AI's part, and the mappings as a partial template. `method` is `ai` when a mapping, key or slug came from the model. `model` is the answering model when it matches `MODEL_RE`, else the configured one. `sent` is the counts once a request reached the provider, else null. Name matching's own picks aren't in it: the browser holds them. | `plugin/suggest.ts:100-112`, `:327-354`. |
| D10 | **The requests.** Anthropic gets the body EmDash's pinned SDK (1.5.0) sends: `POST <base>/messages`, `max_tokens` 16,000, `output_config.format` the JSON schema; on the default model only, `effort: "low"`, `fallbacks: "default"` and the header `anthropic-beta: server-side-fallback-2026-07-01`. OpenAI gets Chat Completions with `response_format.json_schema` `{ name: "fluximporter_mapping", strict: true }` and `max_completion_tokens` (`max_tokens` on another host). One call, no retry, no redirect, timeout `min(90 s, 20 s + 0.6 s per field)`, a response over 256 KiB is `ai_invalid_output`. **One deliberate wire-level divergence (fix round 1, Ruling 63):** every Anthropic call (Test connection, Detect with AI and suggestions) authenticates with `x-api-key: <key>` and `anthropic-version: 2026-10-21` from one place (`AnthropicAuth`), the documented raw-HTTP form; EmDash's SDK sends the key as `Authorization: Bearer`. api.anthropic.com accepts both, but a gateway that reads only `X-Api-Key` works only with `x-api-key`, and one scheme means Test connection proves what suggestions will send. Everything else about the request matches EmDash. | `anthropic.ts:26-57` and a capture of the SDK's request; `openai-compatible.ts:20-104`; `provider.ts:9-14`. |
| D11 | **Failures are codes.** HTTP status by `codeForStatus`; a transport timeout `ai_timeout`, any other transport failure `ai_provider_error`; Anthropic's `refusal` / `max_tokens` / `model_context_window_exceeded` / other stop reasons and OpenAI's refusal, `content_filter`, `length` and malformed envelopes as EmDash reads them. Nothing the provider or the transport said is kept, so an error body that echoes the key reaches no answer. The key goes only in the auth header. | `provider.ts:16-52`; `anthropic.ts:87-127`; `openai-compatible.ts:24-72`; the fixture's `anthropic`, `openai` and `statuses`. |
| D12 | **Settings** stay WordPress's (`ai.provider` `openai` or `anthropic`, `ai.api_key`, `ai.model`), read in EmDash's order: no provider is off (no warning, no call); no key, no model or a model failing `MODEL_RE` is `ai_not_configured`; a base URL that isn't `https` (plain `http` only on a `local` or `development` site, as EmDash allows it only under `allowPrivateNetwork`) is `ai_url_blocked`. Anthropic's default model becomes EmDash's `claude-opus-5-5` (first in the registry's list; the others stay). OpenAI keeps its WordPress default, `gpt-4o-mini`: EmDash's OpenAI-compatible provider has none to mirror. The key is stored as it was (no encryption), so `ai_key_unavailable` never occurs. | `settings.ts:10-141`; controller: "mirror EmDash's settings.ts defaults; keep WordPress's provider settings". |
| D13 | **The hourly limit**: 30 provider calls per site per UTC hour, counted before the call in the options row `flux_importer_ai_usage` (`<YYYY-MM-DDTHH>:<count>`, not autoloaded), each write applying only while the row still holds what was read (`INSERT IGNORE` or a guarded `UPDATE`), five attempts, then refused: the limit fails closed. A stored hour other than now reads as a fresh hour. Uninstall removes the row. | `rate-limit.ts:1-50` (EmDash uses KV compare-and-set). |
| D14 | **The Map step's words.** The status line says "Suggestions by AI and name matching." when the AI's answer was used, "Suggestions by name matching · AI unavailable." when settings stop the call, and "Suggestions by name matching." otherwise. Below it, each AI warning in EmDash's words ("The AI provider refused the key, so only name matching was used.", "2 AI suggestions named fields that do not exist and were dropped."), in a `description` paragraph; the provider's text is never shown. | `admin/errors.ts:380-470`; the guide's "Suggestions in the Map step". |
| D16 | **Detect with AI on the new default model (fix round 1, Ruling 63).** On API version 2026-10-21 `temperature`, `top_p` and `top_k` are a 400 on every model, so no Anthropic request sends one. Current models think by default, so Detect reads the first `type: "text"` block, never `content[0]`; a reply with no text block, or with `stop_reason: "refusal"`, is a clear failure ("The AI provider returned no text." / "declined to answer."). `max_tokens` is 16,000 (thinking counts against it) and the call waits up to 90 s. OpenAI-compatible requests are unchanged. | Ruling 63; Claude API reference. |
| D19 | **Detect within the route's time limit (fix round 2).** `ai/detect-setup` sets its 120 s limit at its start and takes a deadline from it, 15 s short (`DEADLINE_MARGIN`). `StructuredCompletion` gives each attempt at most the whole seconds left (a client never waits past its own limit: 90 s Anthropic, 60 s OpenAI), and when the first answer isn't JSON and fewer than 30 s remain (`RETRY_MIN`), it makes no second call: the route answers `502 ai_request_failed` ("The AI provider answered too slowly to ask it again within this request. Try again, or choose a faster model."). The instructions' help text says Detect waits up to 90 s and that a host that stops requests sooner needs a faster model. | Re-review N1. |
| D17 | **Settings copy.** The AI instructions' help text says they reach Detect with AI only, not mapping suggestions (D1). | Review I3. |
| D18 | **Custom rows a user can't be written** (fix round 1): a custom field row is sent only when `TemplateValidator::writableTargetProblem` finds none, which adds the meta key rules of Rulings 59, 60 and 62 (no backslash, plain ASCII user keys, no capability meta) to `fieldTargetProblem`, so the AI never badges a mapping job creation would refuse. A source key starting with NUL is left out of the request (PHP can't hold it as a property name), where it used to fail the route. Meta rows map as `text` (D3): the user picks a number or date type. | Review M1, M2, M3. |
| D15 | **No log line.** EmDash logs one line of codes and counts per suggestion (Ruling 36). The free plugin has no request log, so nothing is logged; the answer carries the same codes and `sent`. | WordPress has no `ctx.log`. |

## 3. Interfaces

- `FluxImporter\Ai\FieldMappingSuggester::suggest(array $target, array $draft, array $custom, ?string $keyColumn,
  array $sample): array` — the answer (D9).
- `SuggestPayload::build($collection, $fields, $sample, $keys)`, `::escapeJson`, `::userMessage`, `::cut`.
- `SuggestReply::SYSTEM_PROMPT`, `::schema()`, `::validate($value, $fields, $keys, $sample, $keyColumn, $keepKey,
  $keepSlug)`, `::cleanRationale`.
- `SuggestMapper::mapping($field, $key, $sample)`, `::mappingTypeOf`, `::nonEmptyValues`, `::numberFailures`,
  `::dateFailures`, `::textOf`.
- `MappingProviderInterface::call($ready, $request)`; `MappingProvider` (real), `::anthropicParams`, `::readMessage`,
  `::readCompletion`, `::timeoutMs`, `::codeForStatus`, `::tokenField`.
- `AiSettings::read()`, `::provider()`, `::warningFor`, `::baseUrl`, `DEFAULT_MODEL`, `MODEL_RE`.
- `CallLimitInterface::take()`; `AiRateLimit` (options row).
- Route body: `{ target: { entity, postType?, taxonomy? }, template: { key?, slug?, fields?, taxonomies? }, custom:
  string[], key_column: string|null, sample: { format, keys, records } }`. `400 invalid_request` for an unknown
  entity or format or no keys; otherwise `200` with the answer.
- Admin: `suggest.js` `byName` (now `[row, mapping, 'name', settled]`), `aiRequest`, `fromAi(answer, template, meta,
  keys, taxonomies)`, `aiNotes(warnings)`; the `rowsSuggested` action takes `null` mappings (a row emptied) and
  `warnings`.

## 4. Tests

- **Named (Task 18):** `FieldMappingSuggesterTest::test_answer_becomes_template_fields`,
  `test_unknown_targets_dropped`, `test_prompt_matches_emdash_payload_shape`, with a fake provider
  (`tests/Support/FakeMappingProvider`), plus no provider, not configured, the limit, a payload too large, a failure,
  invalid output, kept mappings, users and terms.
- **Shared cases:** `SuggestParityTest` runs every case of `ai-suggest-cases.json`: payloads byte for byte, replies
  item for item, the Anthropic body, both envelopes, token field, timeouts, status codes.
- `SuggestPayloadTest`, `SuggestReplyTest`, `SuggestMapperTest`, `MappingProviderTest` (requests through the HTTP stub,
  the key only in the header, failures as codes), `AiSettingsTest`, `AiEndpointTest` (route shape, custom targets
  checked, failure as a warning without the provider's words); WordPress suite `AiRateLimitTest` (real options table).
- Jest: `suggest.test.js` (settled fields, the request, the merge, the notes, lookups dropped), `Wizard.test.jsx` (an
  AI answer laid over name matching with its note; a failure keeping name matching with its reason).
- Browser walk: `wizard-ai-suggestions` with the AI stub answering EmDash's request shape (`tests/e2e/mu-plugins/
  flux-e2e-ai-stub.php`, key `sk-ant-e2e-mapping`).
