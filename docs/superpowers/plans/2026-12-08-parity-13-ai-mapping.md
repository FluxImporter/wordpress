# Parity slice 13 — AI mapping suggestions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** `POST flux-importer/v1/ai/suggest-mappings` asks the provider about the fields the Map step's draft leaves
empty in EmDash's payload, prompt and schema, validates the reply by EmDash's rules, and answers template field
mappings; the Map step merges them over name matching as EmDash does and says in EmDash's words why anything was
dropped or the provider wasn't used.

**Architecture:** `FieldMappingSuggester` (`src/Ai/`) turns the target into EmDash fields, builds the payload
(`SuggestPayload`), takes a call from the hourly limit (`AiRateLimit`), calls the provider (`MappingProvider`), and
validates the reply (`SuggestReply`, with `SuggestMapper`'s value checks). `AiSettings` reads the WordPress settings in
EmDash's order. The browser's `suggest.js` builds the request (`aiRequest`) and merges the answer (`fromAi`).

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the walk.

**Spec:** `docs/superpowers/specs/2026-12-08-parity-13-ai-mapping-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- The shared fixtures pass unchanged; `ai-suggest-cases.json` comes from emdash PR #133, synced with
  `bin/sync-shared-fixtures.sh d101c33eb3a7d70c5ed9eb260bb4dc34cf5ab80e`.
- No network call in any test: a fake provider (`tests/Support/FakeMappingProvider`) or the HTTP stub; the walk's
  provider is the AI stub mu-plugin.
- The API key goes only in the provider's auth header: never in a body, an answer, an error or a log.
- No database change (version 19 stays). No new admin styles: theme classes and components only. Stay out of the
  files Task 16's fix round touches (meta-key capability checks, the parent loop).
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` on WordPress 7.1.5, `--filter 'FieldMappingSuggesterTest|SuggestParityTest'`,
  the shared-fixtures check, and the browser walk. Actions is off (Ruling 48): the results go in the PR body.

## Review Focus

1. **Nothing invented survives.** Only targets sent can come back; lookups and taxonomies are never sent; unknown keys,
   repeats and unreadable options are dropped and counted (`SuggestParityTest` replies, `test_unknown_targets_dropped`).
2. **The request is EmDash's.** Prompt, schema, payload bytes and the Anthropic body match the shared cases.
3. **The key.** Only in the `Authorization` header; a provider error that echoes it never reaches the answer.
4. **Failures fall back.** Every provider-side failure is a warning on a `200`; the Map step keeps name matching.

## Task 1: Spec, plan and the shared fixture

- [x] emdash PR #133 "Add the AI suggestion fixture" merged (`d101c33`); the fixtures synced.
- [x] This plan and the spec, committed on `parity-13-ai-mapping`.

## Task 2: Failing tests

**Files:** `tests/Unit/Ai/FieldMappingSuggesterTest.php`, `tests/Unit/Ai/SuggestParityTest.php`.

- [x] `FieldMappingSuggesterTest::test_answer_becomes_template_fields`, `test_unknown_targets_dropped`,
  `test_prompt_matches_emdash_payload_shape`; `SuggestParityTest` over every shared case.
- [x] Run them: they fail (the old suggester answers the rewrite's `mappings` vocabulary; no `SuggestPayload`).

## Task 3: The suggester

**Files:** `src/Ai/SuggestPayload.php`, `SuggestReply.php`, `SuggestMapper.php`, `MappingProviderInterface.php`,
`MappingProvider.php`, `AiSettings.php`, `CallLimitInterface.php`, `AiRateLimit.php`, `FieldMappingSuggester.php`
(rewritten), `ProviderRegistry.php` (Anthropic default), `src/Api/Endpoints/AiEndpoint.php` (`suggestMappings`),
`src/Plugin.php`, `src/Multisite/SiteLifecycle.php` (uninstall removes the usage row).

**Interfaces:** spec §3.

- [x] Port payload, reply, value checks, provider requests and envelopes, settings, rate limit.
- [x] The route: body `{ target, template, custom, key_column, sample }`, answer of spec D9.
- [x] Unit tests for each class; WordPress `AiRateLimitTest`.

## Task 4: The Map step

**Files:** `assets/admin/js/imports/wizard/map/suggest.js`, `map/MapStep.jsx`, `state.js`,
`settings/components/AiTab.jsx` (fallback default model); Jest in `suggest.test.js`, `Wizard.test.jsx`,
`AiTab.test.jsx`.

- [x] `byName` marks settled fields; `aiRequest`; `fromAi` merges; `aiNotes`; the status line and notes.

## Task 5: Verify and merge

- [x] The AI stub answers EmDash's request for the walk's key; the walk step `wizard-ai-suggestions`; README.
- [x] Definition of done on WordPress 7.1.5; the walk; PR "Parity slice 13: AI mapping"; rebase onto origin/main;
  merge.

## Fix round 1 (review I1-I3, M1-M2; Ruling 63)

**Files:** `src/Ai/AnthropicAuth.php` (new), `AnthropicClient.php`, `AbstractHttpClient.php` (per-call timeout),
`MappingProvider.php`, `src/Template/TemplateValidator.php` (`writableTargetProblem`), `src/Api/Endpoints/AiEndpoint.php`,
`assets/admin/js/settings/components/AiTab.jsx`; tests `AnthropicAuthTest`, `AnthropicClientTest`,
`MappingProviderTest`, `AiEndpointTest`, `AiTab.test.jsx`.

- [x] One Anthropic auth scheme for all three calls (`x-api-key`, `anthropic-version: 2026-10-21`), tested alike.
- [x] Detect with AI: no sampling parameters, first text block, refusal and no text as clear failures, 16,000 tokens.
- [x] Settings help text for the instructions.
- [x] Custom rows screened by the meta key rules; NUL-leading keys left out.

## Fix round 2 (re-review N1)

**Files:** `src/Ai/StructuredCompletion.php`, `AiClientInterface.php`, `AnthropicClient.php`, `OpenAiClient.php`,
`SetupDetector.php`, `src/Api/Endpoints/AiEndpoint.php`, `assets/admin/js/settings/components/AiTab.jsx`; tests
`StructuredCompletionTest`, `AnthropicClientTest`, `SetupDetectorTest`, `AiTab.test.jsx`, `tests/Support/FakeAiClient`.

- [x] The route's deadline reaches each attempt; no retry with under 30 s left; the limit set at the route's start.
- [x] Help text on slow hosts.
