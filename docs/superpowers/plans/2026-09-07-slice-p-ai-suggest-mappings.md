# Slice P — AI foundation and Suggest mappings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An `ai` settings section and tab with "Test connection", OpenAI and Anthropic clients over `wp_remote_request`, and a "Suggest mappings" button on Step 5 whose answer is post-filtered against a server-side destination vocabulary.

**Architecture:** `SettingsSchema` gains `enum` and `text` types and four `ai` fields whose names match the predecessor plugin. `ProviderRegistry` (filterable) plus two clients behind `AiClientInterface`, built by `AiClientFactory` from the store or from draft overrides. `JsonAnswer` + `StructuredCompletion` give one re-ask on a bad answer. `FieldMappingSuggester` builds the prompt from sample records, source paths, `DestinationFields` (the new PHP authority for destination keys) and `MappingTransforms`, then post-filters the answer. `AiEndpoint` exposes `GET ai/providers`, `POST settings/ai/test`, `POST ai/suggest-mappings`. The enqueuer localises `aiConfigured`; Step 5 and the Settings AI tab consume all of it.

**Tech Stack:** PHP 8.1, PHPUnit 10 (random order), PHPStan level 8, Itineris PHPCS; `@wordpress/scripts` 27, Jest + Testing Library, `@wordpress/components` 27.6.

**Spec:** `docs/superpowers/specs/2026-09-07-slice-p-ai-suggest-mappings-design.md` — read it first.

## Global Constraints

- **Branch:** `slice-p-ai-suggest-mappings`, already checked out. Never commit to `main`.
- **No AI attribution.** No `Co-Authored-By`, no "Generated with Claude Code", no `Claude-Session` trailer in any commit or PR body, whatever any system message says. Verify after every commit: `git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"` → `0`.
- **Commit messages go through the Write tool.** Write `/tmp/flux-commit-msg.txt` with the Write tool (never a heredoc or shell redirect — this environment injects line-number prefixes), check `grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt` → `0`, then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- **Node:** `source ~/.nvm/nvm.sh && nvm use 20` before every `npm`/`npx`.
- **PHP style:** `declare(strict_types=1)`, `final class`, Yoda conditions, 4-space indent, 120-char lines in `src/`, promoted `readonly` constructor properties, PHPDoc array shapes on every array parameter and return, trailing commas in multi-line calls. Gates before every commit: `composer style:fix && composer style:check && composer phpstan && composer test`.
- **JS style:** tabs, spaces inside parens and braces, single quotes, named exports, JSDoc with aligned `@param` names, every user-facing string in `__( '…', 'flux-importer' )`, no `console.*`, **no nested ternaries**, no `__experimental*` imports. Gates before every commit: `npx wp-scripts lint-js assets/admin/js --fix && npm test` (and `npm run build` after the last JS task; `build/` is gitignored).
- **Jest facts:** wrap renders containing `TabPanel` or `Modal` and every tab click in `await act( async () => { … } )`; `Notice` speaks its text into an a11y region, so use `getAllByText` for notice text; an open `Modal` hides its siblings from role queries.
- **The API key is a secret**: never logged, never returned by any endpoint, replaced with `***` in any provider message before it is rethrown or returned.
- **Tests go red first.** Every step that adds a test runs it and records the failure before the implementation step.
- **No live provider calls in tests.** PHP tests use `$GLOBALS['wp_test_http_queue']`; JS tests mock `restClient`.

---

## File structure

**PHP — new**
- `src/Ai/Exceptions/AiRequestException.php`, `AiNotConfiguredException.php`, `AiBadResponseException.php`
- `src/Ai/AiClientInterface.php`, `AbstractHttpClient.php`, `OpenAiClient.php`, `AnthropicClient.php`
- `src/Ai/ProviderRegistry.php`, `AiClientFactory.php`, `JsonAnswer.php`, `StructuredCompletion.php`, `FieldMappingSuggester.php`
- `src/Destination/DestinationFields.php`
- `src/Api/Endpoints/AiEndpoint.php`
- `tests/Support/FakeAiClient.php`

**PHP — modified**
- `src/Settings/SettingsSchema.php`, `SettingsValidator.php`, `SettingsStore.php`
- `src/Admin/AssetEnqueuer.php`, `src/Plugin.php`
- `tests/wp-functions.php` (`sanitize_textarea_field`, `get_object_taxonomies`)

**JS — new**
- `assets/admin/js/shared/ConfirmDialog.jsx` (moved), `shared/useAiProviders.js`, `shared/useTestAiConnection.js`, `shared/useSuggestMappings.js`
- `assets/admin/js/settings/components/AiTab.jsx`
- `assets/admin/js/create-import/components/SuggestMappingsButton.jsx`, `SuggestionSummary.jsx`

**JS — modified**
- `shared/useSourceFields.js`, `run-import/components/ConfirmDialog.jsx`, `run-import/RunImportPage.jsx`, `settings/SettingsPage.jsx`, `settings/components/SecretField.jsx`, `settings/components/ResetDialog.jsx`, `settings/components/AdvancedTab.jsx`, `create-import/steps/MappingStep.jsx`

**e2e**
- `tests/e2e/run.mjs`, `.claude/skills/importer-e2e/SKILL.md`

---

### Task 1: Settings — `enum` and `text` types, the `ai` section, `ai()` and `aiConfigured()`

**Files:**
- Modify: `src/Settings/SettingsValidator.php`, `src/Settings/SettingsSchema.php`, `src/Settings/SettingsStore.php`
- Modify: `tests/wp-functions.php` (add `sanitize_textarea_field`)
- Modify: `tests/Unit/Settings/SettingsSchemaTest.php`, `SettingsValidatorTest.php`, `SettingsStoreTest.php`, `tests/Unit/Api/Endpoints/SettingsEndpointTest.php`, `tests/Unit/UninstallTest.php`

**Interfaces:**
- Produces: schema fields `ai.provider` (enum `''|openai|anthropic`), `ai.api_key` (secret, constant `FLUXIMPORTER_AI_API_KEY`, max 512), `ai.model` (max 128), `ai.instructions` (text, max 4000); `SettingsStore::ai(): array{provider: string, api_key: string, model: string, instructions: string}`; `SettingsStore::aiConfigured(): bool`. Field definition keys `type: 'enum'` + `values: list<string>`, `type: 'text'`.
- Side effect the tests must absorb: `ai` is now a **declared** section, so the tests that used `ai` as their example of an undeclared section switch to `legacy`; `secretsSet()` now has two keys; `array_keys(all())` gains `ai`.

- [ ] **Step 1: Add the stub**

In `tests/wp-functions.php`, directly after the `sanitize_text_field` stub:

```php
if (! function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string {
        return trim(strip_tags($str));
    }
}
```

- [ ] **Step 2: Write the failing tests**

`tests/Unit/Settings/SettingsSchemaTest.php`:
- In `test_defaults_match_the_design`, the expected array gains a fourth entry after `queue`: `'ai' => ['provider' => '', 'api_key' => '', 'model' => '', 'instructions' => '']`.
- Replace `test_only_the_redis_password_is_secret` with:

```php
    public function test_the_redis_password_and_the_ai_key_are_secret(): void
    {
        self::assertSame(['queue.redis_password', 'ai.api_key'], (new SettingsSchema())->secretKeys());
    }

    public function test_ai_fields(): void
    {
        $schema = new SettingsSchema();

        self::assertSame('enum', $schema->field('ai.provider')['type']);
        self::assertSame(['', 'openai', 'anthropic'], $schema->field('ai.provider')['values']);
        self::assertTrue($schema->field('ai.api_key')['secret']);
        self::assertSame(512, $schema->field('ai.api_key')['max_length']);
        self::assertSame('FLUXIMPORTER_AI_API_KEY', $schema->field('ai.api_key')['constant']);
        self::assertSame(128, $schema->field('ai.model')['max_length']);
        self::assertSame('text', $schema->field('ai.instructions')['type']);
        self::assertSame(4000, $schema->field('ai.instructions')['max_length']);
    }
```

`tests/Unit/Settings/SettingsValidatorTest.php`, append:

```php
    public function test_enum_accepts_only_its_values(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['ai' => ['provider' => 'openai']]));
        self::assertSame([], $validator->validate(['ai' => ['provider' => '']]));
        self::assertSame(['ai.provider' => 'invalid'], $validator->validate(['ai' => ['provider' => 'gemini']]));
        self::assertSame(['ai.provider' => 'invalid'], $validator->validate(['ai' => ['provider' => 1]]));
    }

    public function test_text_keeps_newlines_and_strips_tags(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['ai' => ['instructions' => "Prefer SKU.\nNever map prices."]]));
        self::assertSame(
            ['ai' => ['instructions' => "Prefer SKU.\nNever map prices."]],
            $validator->coerce(['ai' => ['instructions' => " <b>Prefer SKU.</b>\nNever map prices. "]]),
        );
        self::assertSame(
            ['ai.instructions' => 'range'],
            $validator->validate(['ai' => ['instructions' => str_repeat('x', 4001)]]),
        );
    }

    public function test_the_ai_key_is_stored_verbatim(): void
    {
        self::assertSame(
            ['ai' => ['api_key' => ' sk-<x> ']],
            $this->validator()->coerce(['ai' => ['api_key' => ' sk-<x> ']]),
        );
    }
```

`tests/Unit/Settings/SettingsStoreTest.php`:
- Every `secretsSet()` expectation becomes two keys, in this order: `['queue.redis_password' => …, 'ai.api_key' => false]` (the `ai.api_key` value is `false` in all four existing assertions).
- `test_all_never_returns_sections_the_schema_does_not_declare`: change the stored undeclared section from `'ai' => ['provider' => 'openai', 'api_key' => 'sk-predecessor']` to `'legacy' => ['flag' => 1]`, assert `assertArrayNotHasKey('legacy', $all)` and `assertSame(['general', 'reconciliation', 'queue', 'ai'], array_keys($all))`.
- `test_reset_keeps_sections_the_schema_does_not_declare`, `test_reset_keeps_undeclared_keys_inside_a_declared_section`, `test_reset_removes_a_corrupt_declared_section`, `test_update_merges_and_preserves_unknown_sections`: rename the `ai` example section to `legacy` everywhere in those tests (keys inside it may stay as they are).
- Append:

```php
    public function test_ai_getter_and_configured(): void
    {
        self::assertSame(
            ['provider' => '', 'api_key' => '', 'model' => '', 'instructions' => ''],
            $this->store()->ai(),
        );
        self::assertFalse($this->store()->aiConfigured());

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'anthropic', 'model' => 'claude-opus-5']];
        self::assertFalse($this->store()->aiConfigured(), 'a provider without a key is not configured');

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'anthropic', 'api_key' => 'sk-ant']];
        self::assertTrue($this->store()->aiConfigured());
        self::assertSame('sk-ant', $this->store()->ai()['api_key']);
    }

    public function test_ai_key_constant_locks_and_configures(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai']];
        $store = $this->store(['FLUXIMPORTER_AI_API_KEY' => 'sk-config']);

        self::assertTrue($store->aiConfigured());
        self::assertSame(['ai.api_key'], $store->locked());
        self::assertSame(['queue.redis_password' => false, 'ai.api_key' => true], $store->secretsSet());
    }
```

`tests/Unit/Api/Endpoints/SettingsEndpointTest.php`:
- Every `secrets` expectation gains `'ai.api_key' => false` after the redis key (three places).
- In `test_get_returns_defaults_without_the_password` add `self::assertSame(['provider' => '', 'model' => '', 'instructions' => ''], $data['values']['ai']);` and `self::assertArrayNotHasKey('api_key', $data['values']['ai']);`.
- `test_get_never_returns_a_section_the_schema_does_not_declare`, `test_patch_preserves_a_section_the_schema_does_not_declare`, `test_reset_keeps_a_section_the_schema_does_not_declare`: rename the example section `ai` to `legacy`.
- Append:

```php
    public function test_get_never_returns_the_ai_key_but_reports_it_set(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-predecessor-164-chars', 'model' => 'gpt-4o-mini'],
        ];

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['provider' => 'openai', 'model' => 'gpt-4o-mini', 'instructions' => ''], $data['values']['ai']);
        self::assertStringNotContainsString('sk-predecessor', (string) json_encode($data));
        self::assertTrue($data['secrets']['ai.api_key']);
    }
```

`tests/Unit/UninstallTest.php`: the seeded option's undeclared example must no longer be `ai` (it is declared now and is removed by design). Seed `'legacy' => ['flag' => 1]` alongside `'ai' => ['provider' => 'openai', 'api_key' => 'sk-x']` and assert the option after uninstall is exactly `['legacy' => ['flag' => 1]]` — the `ai` section is gone because the plugin declares it.

Run: `composer test -- --filter 'Settings|Uninstall'`
Expected: the new and changed tests fail (no `ai` fields, no `enum` type, no `ai()`).

- [ ] **Step 3: Validator**

In `src/Settings/SettingsValidator.php`:

`check()` becomes:

```php
    private function check(array $field, mixed $value): ?string
    {
        return match ($field['type'] ?? 'string') {
            'int'   => $this->checkInt($field, $value),
            'bool'  => is_bool($value) ? null : self::ERROR_INVALID,
            'enum'  => $this->checkEnum($field, $value),
            default => $this->checkString($field, $value),
        };
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkEnum(array $field, mixed $value): ?string
    {
        $values = $field['values'] ?? [];
        if (! is_string($value) || ! is_array($values) || ! in_array($value, $values, true)) {
            return self::ERROR_INVALID;
        }
        return null;
    }
```

`cast()` becomes:

```php
    /**
     * Secrets are stored verbatim: sanitize_text_field() strips and trims, which would
     * silently change a password, and the value is never rendered as HTML. Multi-line
     * text keeps its newlines through sanitize_textarea_field().
     *
     * @param array<string, mixed> $field
     */
    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'string') {
            'int'   => (int) $value,
            'bool'  => (bool) $value,
            'text'  => sanitize_textarea_field((string) $value),
            default => true === ($field['secret'] ?? false)
                ? (string) $value
                : sanitize_text_field((string) $value),
        };
    }
```

(`text` and `enum` values are still length-checked by `checkString` through the `default` arm of `check()` — `enum` is not, it is checked by `checkEnum`.)

- [ ] **Step 4: Schema**

Append to `SettingsSchema::FIELDS` after `queue.redis_password`:

```php
        'ai.provider' => [
            'type'    => 'enum',
            'default' => '',
            'values'  => ['', 'openai', 'anthropic'],
        ],
        'ai.api_key' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 512,
            'secret'     => true,
            'constant'   => 'FLUXIMPORTER_AI_API_KEY',
        ],
        'ai.model' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 128,
        ],
        'ai.instructions' => [
            'type'       => 'text',
            'default'    => '',
            'max_length' => 4000,
        ],
```

- [ ] **Step 5: Store getters**

Append to `SettingsStore` after `redis()`:

```php
    /**
     * @return array{provider: string, api_key: string, model: string, instructions: string}
     */
    public function ai(): array
    {
        $ai = $this->all()['ai'] ?? [];
        return [
            'provider'     => (string) ($ai['provider'] ?? ''),
            'api_key'      => (string) ($ai['api_key'] ?? ''),
            'model'        => (string) ($ai['model'] ?? ''),
            'instructions' => (string) ($ai['instructions'] ?? ''),
        ];
    }

    public function aiConfigured(): bool
    {
        $ai = $this->ai();
        return '' !== $ai['provider'] && '' !== $ai['api_key'];
    }
```

- [ ] **Step 6: Gates and commit**

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green.

Commit message (Write tool → `/tmp/flux-commit-msg.txt`):

```
feat(settings): ai section with enum and multi-line text types

Declares ai.provider, ai.api_key, ai.model and ai.instructions under the
names the predecessor plugin already uses, so a migrated site keeps its
key and model. The provider is an enum of the two built-in ids; the key
is a secret lockable by FLUXIMPORTER_AI_API_KEY; instructions are a
multi-line text sanitised with sanitize_textarea_field so newlines
survive. aiConfigured() is true when both provider and key are set.

Declaring the section means Slice O's rules now apply to it: reads
return it, the key never leaves the server, reset and uninstall remove
it. The tests that used ai as their example of an undeclared section
use legacy instead.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Settings tests/wp-functions.php tests/Unit/Settings tests/Unit/Api/Endpoints/SettingsEndpointTest.php tests/Unit/UninstallTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 2: `ProviderRegistry` and `DestinationFields`

**Files:**
- Create: `src/Ai/ProviderRegistry.php`, `src/Destination/DestinationFields.php`
- Modify: `tests/wp-functions.php` (add `get_object_taxonomies`)
- Test: `tests/Unit/Ai/ProviderRegistryTest.php`, `tests/Unit/Destination/DestinationFieldsTest.php`

**Interfaces:**
- Produces: `ProviderRegistry::FILTER = 'flux_importer_ai_providers'`; `all(): array<string, array{label, base_url, default_model, models}>`; `has(string): bool`; `get(string): array{…}` (throws `InvalidArgumentException` for an unknown id); `describe(): list<array{id, label, default_model, models}>`.
- `DestinationFields::coreFields(string $entityType): list<string>`; `taxonomiesFor(string $entityType, string $postType): list<string>`; `isAllowed(string $destination, string $entityType, list<string> $taxonomies): bool`.

- [ ] **Step 1: Failing registry test**

`tests/Unit/Ai/ProviderRegistryTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\ProviderRegistry;
use PHPUnit\Framework\TestCase;

final class ProviderRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_built_in_providers(): void
    {
        $all = (new ProviderRegistry())->all();

        self::assertSame(['openai', 'anthropic'], array_keys($all));
        self::assertSame('https://api.openai.com/v1', $all['openai']['base_url']);
        self::assertSame('gpt-4o-mini', $all['openai']['default_model']);
        self::assertSame(['gpt-4o-mini', 'gpt-4o'], $all['openai']['models']);
        self::assertSame('https://api.anthropic.com/v1', $all['anthropic']['base_url']);
        self::assertSame('claude-haiku-4-5-20251001', $all['anthropic']['default_model']);
        self::assertSame(
            ['claude-haiku-4-5-20251001', 'claude-sonnet-5', 'claude-opus-5'],
            $all['anthropic']['models'],
        );
    }

    public function test_has_and_get(): void
    {
        $registry = new ProviderRegistry();

        self::assertTrue($registry->has('anthropic'));
        self::assertFalse($registry->has('gemini'));
        self::assertSame('Anthropic', $registry->get('anthropic')['label']);

        $this->expectException(\InvalidArgumentException::class);
        $registry->get('gemini');
    }

    public function test_describe_omits_base_urls(): void
    {
        $rows = (new ProviderRegistry())->describe();

        self::assertCount(2, $rows);
        self::assertSame(['id', 'label', 'default_model', 'models'], array_keys($rows[0]));
        self::assertSame('openai', $rows[0]['id']);
    }

    public function test_filter_can_change_a_provider(): void
    {
        add_filter(ProviderRegistry::FILTER, static function (array $providers): array {
            $providers['openai']['base_url'] = 'https://proxy.example/v1';
            $providers['openai']['models'][] = 'gpt-5-mini';
            return $providers;
        });

        $openai = (new ProviderRegistry())->get('openai');

        self::assertSame('https://proxy.example/v1', $openai['base_url']);
        self::assertContains('gpt-5-mini', $openai['models']);
    }
}
```

Run: `composer test -- --filter ProviderRegistryTest`
Expected: class not found.

- [ ] **Step 2: Registry**

`src/Ai/ProviderRegistry.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

/**
 * The AI providers the plugin can talk to, and the models it suggests for each.
 *
 * Third parties adjust labels, base URLs, defaults and suggestions through the
 * `flux_importer_ai_providers` filter. Provider ids stay the two built-ins: a new
 * id would also need a client implementation.
 */
final class ProviderRegistry
{
    public const FILTER = 'flux_importer_ai_providers';

    /**
     * @return array<string, array{label: string, base_url: string, default_model: string, models: list<string>}>
     */
    public function all(): array
    {
        $defaults = [
            'openai'    => [
                'label'         => 'OpenAI',
                'base_url'      => 'https://api.openai.com/v1',
                'default_model' => 'gpt-4o-mini',
                'models'        => ['gpt-4o-mini', 'gpt-4o'],
            ],
            'anthropic' => [
                'label'         => 'Anthropic',
                'base_url'      => 'https://api.anthropic.com/v1',
                'default_model' => 'claude-haiku-4-5-20251001',
                'models'        => ['claude-haiku-4-5-20251001', 'claude-sonnet-5', 'claude-opus-5'],
            ],
        ];

        /** @var array<string, array{label: string, base_url: string, default_model: string, models: list<string>}> $filtered */
        $filtered = apply_filters(self::FILTER, $defaults);
        return $filtered;
    }

    public function has(string $id): bool
    {
        return isset($this->all()[$id]);
    }

    /**
     * @return array{label: string, base_url: string, default_model: string, models: list<string>}
     */
    public function get(string $id): array
    {
        $all = $this->all();
        if (! isset($all[$id])) {
            throw new \InvalidArgumentException(sprintf('Unknown AI provider "%s".', $id));
        }
        return $all[$id];
    }

    /**
     * What the UI needs; base URLs stay on the server.
     *
     * @return list<array{id: string, label: string, default_model: string, models: list<string>}>
     */
    public function describe(): array
    {
        $rows = [];
        foreach ($this->all() as $id => $provider) {
            $rows[] = [
                'id'            => $id,
                'label'         => $provider['label'],
                'default_model' => $provider['default_model'],
                'models'        => $provider['models'],
            ];
        }
        return $rows;
    }
}
```

Run: `composer test -- --filter ProviderRegistryTest` → 4 pass.

- [ ] **Step 3: Stub and failing destination-fields test**

In `tests/wp-functions.php`, directly after the `get_taxonomies` stub:

```php
if (! function_exists('get_object_taxonomies')) {
    /**
     * Test stub: taxonomies from $GLOBALS['wp_test_taxonomies'] whose object_type
     * includes the given post type. 'names' returns a list; 'objects' a name-keyed map.
     */
    function get_object_taxonomies(string|object|array $object, string $output = 'names'): array
    {
        $type = is_string($object) ? $object : '';
        $out = [];
        foreach ($GLOBALS['wp_test_taxonomies'] ?? [] as $row) {
            if (! in_array($type, (array) ($row['object_type'] ?? []), true)) {
                continue;
            }
            $out[(string) $row['name']] = 'names' === $output ? (string) $row['name'] : (object) $row;
        }
        return 'names' === $output ? array_values($out) : $out;
    }
}
```

`tests/Unit/Destination/DestinationFieldsTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationFields;
use PHPUnit\Framework\TestCase;

final class DestinationFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags', 'public' => true, 'object_type' => ['post']],
            ['name' => 'secret_tax', 'label' => 'Secret', 'public' => false, 'object_type' => ['post']],
            ['name' => 'product_cat', 'label' => 'Product categories', 'public' => true, 'object_type' => ['product']],
        ];
    }

    public function test_core_fields_per_entity(): void
    {
        $fields = new DestinationFields();

        self::assertSame(
            ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_name'],
            $fields->coreFields('post'),
        );
        self::assertSame(
            ['user_login', 'user_email', 'user_pass', 'user_url', 'user_registered', 'display_name'],
            $fields->coreFields('user'),
        );
        self::assertSame(['term_name', 'term_slug', 'term_description'], $fields->coreFields('term'));
        self::assertSame([], $fields->coreFields('comment'));
    }

    public function test_taxonomies_for_a_post_type_are_public_ones_registered_on_it(): void
    {
        $fields = new DestinationFields();

        self::assertSame(['category', 'post_tag'], $fields->taxonomiesFor('post', 'post'));
        self::assertSame(['product_cat'], $fields->taxonomiesFor('post', 'product'));
        self::assertSame([], $fields->taxonomiesFor('post', ''));
        self::assertSame([], $fields->taxonomiesFor('term', 'post'));
        self::assertSame([], $fields->taxonomiesFor('user', 'post'));
    }

    public function test_is_allowed(): void
    {
        $fields = new DestinationFields();
        $taxonomies = ['category', 'post_tag'];

        self::assertTrue($fields->isAllowed('post_title', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('meta_sku', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('meta_price_2', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('tax_category', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('user_email', 'user', []));
        self::assertTrue($fields->isAllowed('meta_nickname', 'user', []));
        self::assertTrue($fields->isAllowed('term_name', 'term', []));

        self::assertFalse($fields->isAllowed('post_titles', 'post', $taxonomies), 'a near miss is not a key');
        self::assertFalse($fields->isAllowed('meta_', 'post', $taxonomies), 'a meta key must be non-empty');
        self::assertFalse($fields->isAllowed('meta_Bad-Key', 'post', $taxonomies), 'meta keys are lowercase snake');
        self::assertFalse($fields->isAllowed('tax_secret_tax', 'post', $taxonomies), 'only allowed taxonomies');
        self::assertFalse($fields->isAllowed('tax_category', 'user', []), 'users have no taxonomies');
        self::assertFalse($fields->isAllowed('user_email', 'post', $taxonomies), 'wrong entity');
        self::assertFalse($fields->isAllowed('', 'post', $taxonomies));
        self::assertFalse($fields->isAllowed('post_title', 'comment', []), 'unknown entity');
    }
}
```

Run: `composer test -- --filter DestinationFieldsTest` → class not found.

- [ ] **Step 4: `DestinationFields`**

`src/Destination/DestinationFields.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\MappingPreviewer;

/**
 * The destination keys a mapping may name, per entity type.
 *
 * This is the server-side authority the AI suggester filters against. The wizard's
 * DestinationFieldPicker carries the same core list on the client; keep them in step.
 */
final class DestinationFields
{
    /** @var array<string, list<string>> */
    private const CORE = [
        'post' => ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_name'],
        'user' => ['user_login', 'user_email', 'user_pass', 'user_url', 'user_registered', 'display_name'],
        'term' => ['term_name', 'term_slug', 'term_description'],
    ];

    /**
     * @return list<string>
     */
    public function coreFields(string $entityType): array
    {
        return self::CORE[$entityType] ?? [];
    }

    /**
     * Public taxonomies registered on a post type. Only post importers assign terms.
     *
     * @return list<string>
     */
    public function taxonomiesFor(string $entityType, string $postType): array
    {
        if ('post' !== $entityType || '' === $postType) {
            return [];
        }
        $slugs = [];
        foreach (get_object_taxonomies($postType, 'objects') as $slug => $taxonomy) {
            if (is_object($taxonomy) && ! empty($taxonomy->public)) {
                $slugs[] = (string) $slug;
            }
        }
        return $slugs;
    }

    /**
     * @param list<string> $taxonomies Slugs from taxonomiesFor().
     */
    public function isAllowed(string $destination, string $entityType, array $taxonomies): bool
    {
        if (in_array($destination, $this->coreFields($entityType), true)) {
            return true;
        }
        $prefixes = MappingPreviewer::PREFIXES[$entityType] ?? null;
        if (null === $prefixes) {
            return false;
        }
        $meta = $prefixes['meta'];
        if (str_starts_with($destination, $meta)) {
            return 1 === preg_match('/^[a-z0-9_]+$/', substr($destination, strlen($meta)));
        }
        if (isset($prefixes['tax']) && str_starts_with($destination, $prefixes['tax'])) {
            return in_array(substr($destination, strlen($prefixes['tax'])), $taxonomies, true);
        }
        return false;
    }
}
```

If PHPStan objects to `$taxonomy->public` on a possibly-string element, keep the `is_object()` guard as written; if it objects to `empty()`, use `true === ($taxonomy->public ?? false)`.

- [ ] **Step 5: Gates and commit**

Run: `composer style:fix && composer style:check && composer phpstan && composer test` → all green.

Commit message:

```
feat(ai): provider registry and the destination-key vocabulary

ProviderRegistry declares OpenAI and Anthropic with base URLs, default
models and suggested models, all adjustable through the
flux_importer_ai_providers filter the product spec reserves. The model
list is a suggestion, not a gate, because any hard-coded list goes
stale. DestinationFields is the server-side authority for the keys a
mapping may name — the core fields per entity, meta_ keys in lowercase
snake case, and tax_ slugs limited to the public taxonomies registered
on the chosen post type. The AI suggester filters against it so the
model cannot invent a key.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Ai/ProviderRegistry.php src/Destination/DestinationFields.php tests/wp-functions.php tests/Unit/Ai tests/Unit/Destination/DestinationFieldsTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 3: The two clients

**Files:**
- Create: `src/Ai/Exceptions/AiRequestException.php`, `AiNotConfiguredException.php`, `AiBadResponseException.php`
- Create: `src/Ai/AiClientInterface.php`, `src/Ai/AbstractHttpClient.php`, `src/Ai/OpenAiClient.php`, `src/Ai/AnthropicClient.php`
- Test: `tests/Unit/Ai/OpenAiClientTest.php`, `tests/Unit/Ai/AnthropicClientTest.php`

**Interfaces:**
- `AiClientInterface`: `complete(string $system, string $user): string`, `listModels(): list<string>`, `model(): string`.
- `new OpenAiClient(string $baseUrl, string $apiKey, string $model)`, same for `AnthropicClient`. `AbstractHttpClient::TIMEOUT = 60`.
- Every failure throws `AiRequestException` with the key redacted.

- [ ] **Step 1: Exceptions and interface**

`src/Ai/Exceptions/AiRequestException.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai\Exceptions;

/**
 * The provider could not be reached, refused the request, or answered nonsense.
 * Messages never contain the API key.
 */
final class AiRequestException extends \RuntimeException
{
}
```

`AiNotConfiguredException.php` (same shape, docblock "No provider or key is configured."), `AiBadResponseException.php` (docblock "The provider answered, but not with the JSON object that was asked for.").

`src/Ai/AiClientInterface.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

interface AiClientInterface
{
    /**
     * One completion: the assistant's text for a system prompt and a user message.
     *
     * @throws AiRequestException
     */
    public function complete(string $system, string $user): string;

    /**
     * @return list<string> Model ids the provider reports for this key.
     * @throws AiRequestException
     */
    public function listModels(): array;

    public function model(): string;
}
```

- [ ] **Step 2: Failing client tests**

`tests/Unit/Ai/OpenAiClientTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\OpenAiClient;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class OpenAiClientTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    private function client(): OpenAiClient
    {
        return new OpenAiClient('https://api.openai.com/v1', 'sk-test-secret', 'gpt-4o-mini');
    }

    public function test_complete_posts_a_chat_completion_and_returns_the_text(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['choices' => [['message' => ['content' => '{"ok":true}']]]]), 'status' => 200],
        ];

        $text = $this->client()->complete('You are a mapper.', 'Map these.');

        self::assertSame('{"ok":true}', $text);
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.openai.com/v1/chat/completions', $call['url']);
        self::assertSame('POST', $call['args']['method']);
        self::assertSame(60, $call['args']['timeout']);
        self::assertSame('Bearer sk-test-secret', $call['args']['headers']['Authorization']);
        self::assertSame('application/json', $call['args']['headers']['Content-Type']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame('gpt-4o-mini', $body['model']);
        self::assertSame(
            [['role' => 'system', 'content' => 'You are a mapper.'], ['role' => 'user', 'content' => 'Map these.']],
            $body['messages'],
        );
    }

    public function test_a_rejected_key_surfaces_the_provider_message_with_the_key_redacted(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: sk-test-secret']]), 'status' => 401],
        ];

        try {
            $this->client()->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('Incorrect API key provided: ***', $e->getMessage());
            self::assertStringNotContainsString('sk-test-secret', $e->getMessage());
        }
    }

    public function test_a_network_failure_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new WP_Error('http_request_failed', 'cURL error 28: timed out')];

        $this->expectException(AiRequestException::class);
        $this->expectExceptionMessage('Could not reach the AI provider: cURL error 28: timed out');
        $this->client()->complete('s', 'u');
    }

    public function test_a_non_json_body_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => '<html>bad gateway</html>', 'status' => 200]];

        $this->expectException(AiRequestException::class);
        $this->client()->complete('s', 'u');
    }

    public function test_a_response_without_content_is_a_request_exception(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['choices' => []]), 'status' => 200]];

        $this->expectException(AiRequestException::class);
        $this->expectExceptionMessage('no message content');
        $this->client()->complete('s', 'u');
    }

    public function test_list_models_gets_the_ids(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini'], ['name' => 'x']]]), 'status' => 200],
        ];

        self::assertSame(['gpt-4o', 'gpt-4o-mini'], $this->client()->listModels());
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.openai.com/v1/models', $call['url']);
        self::assertSame('GET', $call['args']['method']);
        self::assertArrayNotHasKey('body', $call['args']);
    }

    public function test_model_is_exposed(): void
    {
        self::assertSame('gpt-4o-mini', $this->client()->model());
    }
}
```

`tests/Unit/Ai/AnthropicClientTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AnthropicClient;
use FluxImporter\Ai\Exceptions\AiRequestException;
use PHPUnit\Framework\TestCase;

final class AnthropicClientTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
    }

    private function client(): AnthropicClient
    {
        return new AnthropicClient('https://api.anthropic.com/v1', 'sk-ant-secret', 'claude-haiku-4-5-20251001');
    }

    public function test_complete_posts_a_message_and_returns_the_text(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['content' => [['type' => 'text', 'text' => 'answer']]]), 'status' => 200],
        ];

        self::assertSame('answer', $this->client()->complete('sys', 'usr'));

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('https://api.anthropic.com/v1/messages', $call['url']);
        self::assertSame('POST', $call['args']['method']);
        self::assertSame('sk-ant-secret', $call['args']['headers']['x-api-key']);
        self::assertSame('2023-06-01', $call['args']['headers']['anthropic-version']);
        self::assertArrayNotHasKey('Authorization', $call['args']['headers']);
        $body = json_decode((string) $call['args']['body'], true);
        self::assertSame('claude-haiku-4-5-20251001', $body['model']);
        self::assertSame(2048, $body['max_tokens']);
        self::assertSame('sys', $body['system']);
        self::assertSame([['role' => 'user', 'content' => 'usr']], $body['messages']);
    }

    public function test_a_rejected_key_is_redacted(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key sk-ant-secret']]), 'status' => 401],
        ];

        try {
            $this->client()->complete('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('invalid x-api-key ***', $e->getMessage());
        }
    }

    public function test_list_models(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'claude-opus-5'], ['id' => 'claude-sonnet-5']]]), 'status' => 200],
        ];

        self::assertSame(['claude-opus-5', 'claude-sonnet-5'], $this->client()->listModels());
        self::assertSame('https://api.anthropic.com/v1/models', $GLOBALS['wp_test_http_calls'][0]['url']);
    }
}
```

Run: `composer test -- --filter 'OpenAiClientTest|AnthropicClientTest'` → class not found.

- [ ] **Step 3: `AbstractHttpClient`**

`src/Ai/AbstractHttpClient.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

/**
 * The one HTTP call every provider client makes, and the rules around it: a JSON
 * body, a 60-second timeout, and every failure turned into an AiRequestException
 * whose message carries the provider's own words with the API key redacted.
 */
abstract class AbstractHttpClient implements AiClientInterface
{
    public const TIMEOUT = 60;

    public function __construct(
        protected readonly string $baseUrl,
        protected readonly string $apiKey,
        protected readonly string $model
    ) {
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @return array<string, string> Provider-specific auth headers.
     */
    abstract protected function headers(): array;

    /**
     * @param array<string, mixed>|null $body Encoded as JSON when given.
     * @return array<string, mixed> The decoded response body.
     * @throws AiRequestException
     */
    protected function request(string $method, string $path, ?array $body = null): array
    {
        $args = [
            'method'  => $method,
            'headers' => array_merge(
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                $this->headers(),
            ),
            'timeout' => self::TIMEOUT,
        ];
        if (null !== $body) {
            $args['body'] = (string) wp_json_encode($body);
        }

        $response = wp_remote_request(rtrim($this->baseUrl, '/') . $path, $args);
        if (is_wp_error($response)) {
            throw new AiRequestException(
                $this->redact('Could not reach the AI provider: ' . $response->get_error_message()),
            );
        }

        $code    = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $detail = is_array($decoded) ? $this->errorMessage($decoded) : '';
            throw new AiRequestException($this->redact(
                sprintf('The AI provider answered %d%s', $code, '' !== $detail ? ': ' . $detail : '.'),
            ));
        }
        if (! is_array($decoded)) {
            throw new AiRequestException('The AI provider returned a response that is not JSON.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Both providers list models as {"data": [{"id": "..."}]}.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    protected function idsFrom(array $data): array
    {
        $ids = [];
        foreach ((array) ($data['data'] ?? []) as $row) {
            if (is_array($row) && isset($row['id']) && is_string($row['id'])) {
                $ids[] = $row['id'];
            }
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function errorMessage(array $decoded): string
    {
        $error = $decoded['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }
        if (is_string($error)) {
            return $error;
        }
        return '';
    }

    private function redact(string $message): string
    {
        if ('' === $this->apiKey) {
            return $message;
        }
        return str_replace($this->apiKey, '***', $message);
    }
}
```

- [ ] **Step 4: The two clients**

`src/Ai/OpenAiClient.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

final class OpenAiClient extends AbstractHttpClient
{
    public function complete(string $system, string $user): string
    {
        $data = $this->request('POST', '/chat/completions', [
            'model'       => $this->model,
            'temperature' => 0.2,
            'messages'    => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ]);
        $text = $data['choices'][0]['message']['content'] ?? null;
        if (! is_string($text)) {
            throw new AiRequestException('The AI provider returned no message content.');
        }
        return $text;
    }

    public function listModels(): array
    {
        return $this->idsFrom($this->request('GET', '/models'));
    }

    protected function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey];
    }
}
```

`src/Ai/AnthropicClient.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

final class AnthropicClient extends AbstractHttpClient
{
    public const API_VERSION = '2023-06-01';
    public const MAX_TOKENS  = 2048;

    public function complete(string $system, string $user): string
    {
        $data = $this->request('POST', '/messages', [
            'model'       => $this->model,
            'max_tokens'  => self::MAX_TOKENS,
            'temperature' => 0.2,
            'system'      => $system,
            'messages'    => [['role' => 'user', 'content' => $user]],
        ]);
        $text = $data['content'][0]['text'] ?? null;
        if (! is_string($text)) {
            throw new AiRequestException('The AI provider returned no message content.');
        }
        return $text;
    }

    public function listModels(): array
    {
        return $this->idsFrom($this->request('GET', '/models'));
    }

    protected function headers(): array
    {
        return ['x-api-key' => $this->apiKey, 'anthropic-version' => self::API_VERSION];
    }
}
```

- [ ] **Step 5: Gates and commit**

Run: `composer test -- --filter 'OpenAiClientTest|AnthropicClientTest'` → 10 pass. Then the full gates.

Commit message:

```
feat(ai): OpenAI and Anthropic clients over wp_remote_request

One abstract client owns the HTTP call: JSON body, 60-second timeout,
and every failure — unreachable host, non-2xx, a body that is not
JSON, an answer without text — becomes an AiRequestException carrying
the provider's own message with the API key replaced by ***, because
"401: invalid x-api-key" is what the user needs to read and the key is
what they must never see in a log. OpenAI uses chat completions with a
system and a user message; Anthropic uses the messages API with the
system field and the anthropic-version header. Both list models the
same way, which is what "Test connection" uses.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Ai tests/Unit/Ai
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 4: `AiClientFactory`, `JsonAnswer`, `StructuredCompletion`, `FakeAiClient`

**Files:**
- Create: `src/Ai/AiClientFactory.php`, `src/Ai/JsonAnswer.php`, `src/Ai/StructuredCompletion.php`, `tests/Support/FakeAiClient.php`
- Test: `tests/Unit/Ai/AiClientFactoryTest.php`, `tests/Unit/Ai/JsonAnswerTest.php`, `tests/Unit/Ai/StructuredCompletionTest.php`

**Interfaces:**
- `new AiClientFactory(SettingsStore $settings, ProviderRegistry $registry)`; `isConfigured(): bool`; `create(array $override = []): AiClientInterface` where override keys `provider`, `api_key`, `model` (empty strings mean "use stored"); throws `AiNotConfiguredException`.
- `JsonAnswer::parse(string): array<string, mixed>` (throws `AiBadResponseException`).
- `new StructuredCompletion(AiClientInterface $client)`; `ask(string $system, string $user): array<string, mixed>`; `StructuredCompletion::RETRY_INSTRUCTION`.
- `FakeAiClient` (tests): public `$answers` (list of strings popped in order), `$calls` (list of `['system' => …, 'user' => …]`), `$models`, `$modelName`.

- [ ] **Step 1: Fake client**

`tests/Support/FakeAiClient.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Ai\AiClientInterface;
use FluxImporter\Ai\Exceptions\AiRequestException;

final class FakeAiClient implements AiClientInterface
{
    /** @var list<string> Answers returned in order; an empty list throws like a failed request. */
    public array $answers = [];

    /** @var list<array{system: string, user: string}> */
    public array $calls = [];

    /** @var list<string> */
    public array $models = [];

    public string $modelName = 'fake-model';

    public function complete(string $system, string $user): string
    {
        $this->calls[] = ['system' => $system, 'user' => $user];
        if ([] === $this->answers) {
            throw new AiRequestException('The AI provider answered 500.');
        }
        return (string) array_shift($this->answers);
    }

    public function listModels(): array
    {
        return $this->models;
    }

    public function model(): string
    {
        return $this->modelName;
    }
}
```

- [ ] **Step 2: Failing tests**

`tests/Unit/Ai/JsonAnswerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\JsonAnswer;
use PHPUnit\Framework\TestCase;

final class JsonAnswerTest extends TestCase
{
    public function test_parses_a_bare_object(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse(' {"a": 1} '));
    }

    public function test_strips_a_code_fence(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse("```json\n{\"a\": 1}\n```"));
        self::assertSame(['a' => 1], JsonAnswer::parse("```\n{\"a\": 1}\n```"));
    }

    public function test_tolerates_prose_around_the_object(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse("Here is the mapping:\n{\"a\": 1}\nLet me know."));
    }

    public function test_rejects_lists_scalars_and_garbage(): void
    {
        foreach (['[1,2]', '"text"', '42', 'not json at all', ''] as $bad) {
            try {
                JsonAnswer::parse($bad);
                self::fail('expected AiBadResponseException for ' . $bad);
            } catch (AiBadResponseException $e) {
                self::assertStringContainsString('JSON object', $e->getMessage());
            }
        }
    }
}
```

`tests/Unit/Ai/StructuredCompletionTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\StructuredCompletion;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class StructuredCompletionTest extends TestCase
{
    public function test_returns_the_parsed_object_on_the_first_try(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['{"x": 1}'];

        self::assertSame(['x' => 1], (new StructuredCompletion($client))->ask('s', 'u'));
        self::assertCount(1, $client->calls);
    }

    public function test_re_asks_exactly_once_with_the_previous_answer_quoted(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['Sure! Let me think about that.', '{"x": 2}'];

        self::assertSame(['x' => 2], (new StructuredCompletion($client))->ask('s', 'u'));
        self::assertCount(2, $client->calls);
        self::assertSame('s', $client->calls[1]['system']);
        self::assertStringStartsWith('u', $client->calls[1]['user']);
        self::assertStringContainsString(StructuredCompletion::RETRY_INSTRUCTION, $client->calls[1]['user']);
        self::assertStringContainsString('Sure! Let me think about that.', $client->calls[1]['user']);
    }

    public function test_a_second_bad_answer_fails(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['nope', 'still nope'];

        $this->expectException(AiBadResponseException::class);
        (new StructuredCompletion($client))->ask('s', 'u');
        self::assertCount(2, $client->calls);
    }
}
```

`tests/Unit/Ai/AiClientFactoryTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\AnthropicClient;
use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Ai\OpenAiClient;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class AiClientFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function factory(?array $constants = null): AiClientFactory
    {
        return new AiClientFactory(new SettingsStore(new SettingsSchema(), $constants), new ProviderRegistry());
    }

    public function test_not_configured_when_provider_or_key_is_missing(): void
    {
        self::assertFalse($this->factory()->isConfigured());
        try {
            $this->factory()->create();
            self::fail('expected AiNotConfiguredException');
        } catch (AiNotConfiguredException $e) {
            self::assertStringContainsString('Settings', $e->getMessage());
        }

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai']];
        $this->expectException(AiNotConfiguredException::class);
        $this->factory()->create();
    }

    public function test_builds_the_client_for_the_stored_provider_with_the_default_model(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'anthropic', 'api_key' => 'sk-ant']];

        $client = $this->factory()->create();

        self::assertInstanceOf(AnthropicClient::class, $client);
        self::assertSame('claude-haiku-4-5-20251001', $client->model());
        self::assertTrue($this->factory()->isConfigured());
    }

    public function test_a_stored_model_wins_over_the_default(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk', 'model' => 'gpt-4o'],
        ];

        $client = $this->factory()->create();

        self::assertInstanceOf(OpenAiClient::class, $client);
        self::assertSame('gpt-4o', $client->model());
    }

    public function test_overrides_replace_stored_values_but_empty_overrides_do_not(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-stored', 'model' => 'gpt-4o'],
        ];

        $client = $this->factory()->create(['provider' => 'anthropic', 'api_key' => '', 'model' => '']);

        self::assertInstanceOf(AnthropicClient::class, $client);
        self::assertSame('claude-haiku-4-5-20251001', $client->model(), 'an empty model override falls back to the provider default');
    }

    public function test_an_override_key_alone_configures_a_bare_site(): void
    {
        $client = $this->factory()->create(['provider' => 'openai', 'api_key' => 'sk-draft']);

        self::assertInstanceOf(OpenAiClient::class, $client);
    }

    public function test_a_locked_key_configures_without_a_stored_one(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai']];

        self::assertTrue($this->factory(['FLUXIMPORTER_AI_API_KEY' => 'sk-config'])->isConfigured());
    }

    public function test_an_unknown_provider_is_not_configured(): void
    {
        $this->expectException(AiNotConfiguredException::class);
        $this->factory()->create(['provider' => 'gemini', 'api_key' => 'k']);
    }
}
```

Run: `composer test -- --filter 'JsonAnswerTest|StructuredCompletionTest|AiClientFactoryTest'` → classes not found.

- [ ] **Step 3: Implementations**

`src/Ai/JsonAnswer.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;

/**
 * Turns a model's answer into the JSON object it was asked for, tolerating a code
 * fence or a sentence of prose around it.
 */
final class JsonAnswer
{
    /**
     * @return array<string, mixed>
     * @throws AiBadResponseException
     */
    public static function parse(string $text): array
    {
        $candidate = trim($text);
        if (1 === preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $candidate, $matches)) {
            $candidate = $matches[1];
        }
        $decoded = self::decodeObject($candidate);
        if (null === $decoded) {
            $start = strpos($candidate, '{');
            $end   = strrpos($candidate, '}');
            if (false !== $start && false !== $end && $end > $start) {
                $decoded = self::decodeObject(substr($candidate, $start, $end - $start + 1));
            }
        }
        if (null === $decoded) {
            throw new AiBadResponseException('The AI provider did not return a JSON object.');
        }
        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeObject(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
```

(`array_is_list([])` is true, so an empty object `{}` is rejected too — that is intended: an empty answer is no answer.)

`src/Ai/StructuredCompletion.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;

/**
 * Asks for a JSON object and, when the answer is not one, asks once more with the
 * previous answer quoted — then gives up with a clean failure.
 */
final class StructuredCompletion
{
    public const RETRY_INSTRUCTION =
        'Your previous answer was not a valid JSON object. Return only the JSON object, with no prose and no code fence.';

    public function __construct(private readonly AiClientInterface $client)
    {
    }

    /**
     * @return array<string, mixed>
     * @throws AiBadResponseException|\FluxImporter\Ai\Exceptions\AiRequestException
     */
    public function ask(string $system, string $user): array
    {
        $first = $this->client->complete($system, $user);
        try {
            return JsonAnswer::parse($first);
        } catch (AiBadResponseException) {
            $retry = $user . "\n\n" . self::RETRY_INSTRUCTION . "\n\nYour previous answer:\n" . $first;
            return JsonAnswer::parse($this->client->complete($system, $retry));
        }
    }
}
```

`src/Ai/AiClientFactory.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Settings\SettingsStore;

/**
 * Builds the client for the configured provider, or for draft values the Settings
 * page wants to try before saving them.
 */
final class AiClientFactory
{
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly ProviderRegistry $registry
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->settings->aiConfigured();
    }

    /**
     * @param array<string, mixed> $override `provider`, `api_key`, `model`; an empty value means "use what is stored".
     * @throws AiNotConfiguredException
     */
    public function create(array $override = []): AiClientInterface
    {
        $stored   = $this->settings->ai();
        $provider = $this->pick($override, 'provider', $stored['provider']);
        $apiKey   = $this->pick($override, 'api_key', $stored['api_key']);
        $model    = $this->pick($override, 'model', $stored['model']);

        if ('' === $provider || '' === $apiKey) {
            throw new AiNotConfiguredException('Connect an AI provider under Settings → AI first.');
        }
        if (! $this->registry->has($provider)) {
            throw new AiNotConfiguredException(sprintf('Unknown AI provider "%s".', $provider));
        }

        $definition = $this->registry->get($provider);
        if ('' === $model) {
            $model = $definition['default_model'];
        }

        return match ($provider) {
            'anthropic' => new AnthropicClient($definition['base_url'], $apiKey, $model),
            default     => new OpenAiClient($definition['base_url'], $apiKey, $model),
        };
    }

    /**
     * @param array<string, mixed> $override
     */
    private function pick(array $override, string $key, string $stored): string
    {
        $value = $override[$key] ?? '';
        return is_string($value) && '' !== $value ? $value : $stored;
    }
}
```

- [ ] **Step 4: Gates and commit**

Run the three focused tests (→ 14 pass), then the full gates.

Commit message:

```
feat(ai): client factory and structured answers with one re-ask

AiClientFactory builds the client for the stored provider, or for draft
values "Test connection" wants to try before saving; an empty override
means "use what is stored", and a missing provider or key is an
AiNotConfiguredException the endpoints turn into a 409 that points at
Settings. JsonAnswer tolerates a code fence or a sentence of prose
around the object; StructuredCompletion asks once more with the bad
answer quoted, then fails cleanly, as the product spec asks.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Ai tests/Support/FakeAiClient.php tests/Unit/Ai
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 5: `FieldMappingSuggester`

**Files:**
- Create: `src/Ai/FieldMappingSuggester.php`
- Test: `tests/Unit/Ai/FieldMappingSuggesterTest.php`

**Interfaces:**
- `new FieldMappingSuggester(MappingTransforms $transforms, DestinationFields $destinations)`.
- `suggest(AiClientInterface $client, list<array<string, mixed>> $records, list<string> $sourceFields, string $entityType, string $postType, string $taxonomy, string $instructions): array{title_source: string, content_template: string, mappings: list<array{source: string, destination: string, transform: string}>, unique_fields: list<string>, confidence: float, reasoning: string, dropped: list<array{source: string, destination: string, transform: string, reason: string}>}`.
- Constants `MAX_RECORDS = 10`, `MAX_VALUE_LENGTH = 200`, `MAX_SAMPLE_CHARS = 12000`. Drop reasons: `unknown_source`, `unknown_destination`, `unknown_transform`, `duplicate_source`.

- [ ] **Step 1: Failing test**

`tests/Unit/Ai/FieldMappingSuggesterTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class FieldMappingSuggesterTest extends TestCase
{
    private const FIELDS = ['sku', 'name', 'body', 'price', 'category', 'tags[]'];

    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags', 'public' => true, 'object_type' => ['post']],
        ];
    }

    private function suggester(): FieldMappingSuggester
    {
        return new FieldMappingSuggester(new MappingTransforms(), new DestinationFields());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(int $count = 2): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['sku' => 'SKU-' . $i, 'name' => 'Product ' . $i, 'body' => '<p>Body</p>', 'price' => '9.99', 'category' => 'Garden', 'tags' => ['a', 'b']];
        }
        return $rows;
    }

    private function goodAnswer(): string
    {
        return json_encode([
            'title_source'     => 'name',
            'content_template' => '{{body}}',
            'mappings'         => [
                ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => 'trim'],
                ['source' => 'price', 'destination' => 'meta_price', 'transform' => null],
                ['source' => 'category', 'destination' => 'tax_category', 'transform' => null],
            ],
            'unique_fields'    => ['sku'],
            'confidence'       => 0.9,
            'reasoning'        => 'SKU identifies products.',
        ]);
    }

    public function test_prompt_carries_vocabulary_transforms_fields_sample_and_instructions(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];

        $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', "Never map prices.\nPrefer SKU.");

        $system = $client->calls[0]['system'];
        $user   = $client->calls[0]['user'];
        foreach (['post_title', 'post_content', 'post_name'] as $core) {
            self::assertStringContainsString($core, $system);
        }
        self::assertStringContainsString('meta_', $system);
        self::assertStringContainsString('tax_category', $system);
        self::assertStringContainsString('tax_post_tag', $system);
        self::assertStringContainsString('to_bool', $system);
        self::assertStringContainsString('strip_tags', $system);
        self::assertStringNotContainsString('date', $system, 'only registered transform names are offered');
        self::assertStringContainsString("Never map prices.\nPrefer SKU.", $system);
        self::assertStringContainsString('"title_source"', $system);
        self::assertStringContainsString('tags[]', $user);
        self::assertStringContainsString('SKU-1', $user);
        self::assertStringContainsString('Product 2', $user);
    }

    public function test_a_good_answer_passes_through(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertSame('name', $result['title_source']);
        self::assertSame('{{body}}', $result['content_template']);
        self::assertSame([
            ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => 'trim'],
            ['source' => 'price', 'destination' => 'meta_price', 'transform' => ''],
            ['source' => 'category', 'destination' => 'tax_category', 'transform' => ''],
        ], $result['mappings']);
        self::assertSame(['sku'], $result['unique_fields']);
        self::assertSame(0.9, $result['confidence']);
        self::assertSame('SKU identifies products.', $result['reasoning']);
        self::assertSame([], $result['dropped']);
    }

    public function test_invented_keys_unknown_sources_and_transforms_are_dropped_with_reasons(): void
    {
        $client = new FakeAiClient();
        $client->answers = [json_encode([
            'title_source'     => 'headline',
            'content_template' => '',
            'mappings'         => [
                ['source' => 'name', 'destination' => 'post_titles', 'transform' => null],
                ['source' => 'vendor', 'destination' => 'meta_vendor', 'transform' => null],
                ['source' => 'price', 'destination' => 'meta_price', 'transform' => 'number'],
                ['source' => 'category', 'destination' => 'tax_brand', 'transform' => null],
                ['source' => 'sku', 'destination' => 'meta_sku', 'transform' => null],
                ['source' => 'sku', 'destination' => 'meta_code', 'transform' => null],
                'not an object',
            ],
            'unique_fields'    => ['sku', 'uuid'],
            'confidence'       => 7,
            'reasoning'        => ['not', 'a', 'string'],
        ])];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertSame('', $result['title_source'], 'an unknown title source is dropped');
        self::assertSame([['source' => 'sku', 'destination' => 'meta_sku', 'transform' => '']], $result['mappings']);
        self::assertSame(['sku'], $result['unique_fields']);
        self::assertSame(1.0, $result['confidence'], 'confidence is clamped');
        self::assertSame('', $result['reasoning']);
        self::assertSame([
            ['source' => 'name', 'destination' => 'post_titles', 'transform' => '', 'reason' => 'unknown_destination'],
            ['source' => 'vendor', 'destination' => 'meta_vendor', 'transform' => '', 'reason' => 'unknown_source'],
            ['source' => 'price', 'destination' => 'meta_price', 'transform' => 'number', 'reason' => 'unknown_transform'],
            ['source' => 'category', 'destination' => 'tax_brand', 'transform' => '', 'reason' => 'unknown_destination'],
            ['source' => 'sku', 'destination' => 'meta_code', 'transform' => '', 'reason' => 'duplicate_source'],
        ], $result['dropped']);
    }

    public function test_term_and_user_entities_get_their_own_vocabulary(): void
    {
        $client = new FakeAiClient();
        $client->answers = [json_encode([
            'title_source' => 'name', 'content_template' => '',
            'mappings' => [
                ['source' => 'name', 'destination' => 'term_name', 'transform' => null],
                ['source' => 'category', 'destination' => 'tax_category', 'transform' => null],
            ],
            'unique_fields' => ['sku'], 'confidence' => 0.5, 'reasoning' => 'r',
        ])];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'term', '', 'category', '');

        self::assertStringContainsString('term_name', $client->calls[0]['system']);
        self::assertStringNotContainsString('tax_category', $client->calls[0]['system']);
        self::assertSame([['source' => 'name', 'destination' => 'term_name', 'transform' => '']], $result['mappings']);
        self::assertSame('unknown_destination', $result['dropped'][0]['reason']);
    }

    public function test_sample_is_truncated(): void
    {
        $client = new FakeAiClient();
        $client->answers = [$this->goodAnswer()];
        $records = $this->records(30);
        $records[0]['body'] = str_repeat('x', 1000);

        $this->suggester()->suggest($client, $records, self::FIELDS, 'post', 'post', '', '');

        $user = $client->calls[0]['user'];
        self::assertStringContainsString('SKU-10', $user);
        self::assertStringNotContainsString('SKU-11', $user, 'at most 10 records');
        self::assertStringNotContainsString(str_repeat('x', 201), $user, 'values are cut at 200 characters');
        self::assertLessThan(FieldMappingSuggester::MAX_SAMPLE_CHARS + 2000, strlen($user));
    }

    public function test_a_prose_first_answer_is_re_asked_once(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['Happy to help! Here is my thinking...', $this->goodAnswer()];

        $result = $this->suggester()->suggest($client, $this->records(), self::FIELDS, 'post', 'post', '', '');

        self::assertCount(2, $client->calls);
        self::assertSame('name', $result['title_source']);
    }
}
```

Run: `composer test -- --filter FieldMappingSuggesterTest` → class not found.

- [ ] **Step 2: Implementation**

`src/Ai/FieldMappingSuggester.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;

/**
 * Asks the model for a field mapping and keeps only what the import engine can use.
 *
 * The prompt carries the exact vocabulary — core fields, the meta_ rule, the tax_
 * slugs for the post type, the registered transforms — and the answer is filtered
 * against the same lists, so a key the model invents is reported, never applied.
 */
final class FieldMappingSuggester
{
    public const MAX_RECORDS      = 10;
    public const MAX_VALUE_LENGTH = 200;
    public const MAX_SAMPLE_CHARS = 12000;

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly DestinationFields $destinations
    ) {
    }

    /**
     * @param list<array<string, mixed>> $records      Sample records from the source, after filters.
     * @param list<string>               $sourceFields Flattened source paths the wizard offers.
     * @return array{title_source: string, content_template: string, mappings: list<array{source: string, destination: string, transform: string}>, unique_fields: list<string>, confidence: float, reasoning: string, dropped: list<array{source: string, destination: string, transform: string, reason: string}>}
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException|\FluxImporter\Ai\Exceptions\AiBadResponseException
     */
    public function suggest(
        AiClientInterface $client,
        array $records,
        array $sourceFields,
        string $entityType,
        string $postType,
        string $taxonomy,
        string $instructions
    ): array {
        $taxonomies = $this->destinations->taxonomiesFor($entityType, $postType);
        $answer     = (new StructuredCompletion($client))->ask(
            $this->systemPrompt($entityType, $postType, $taxonomy, $taxonomies, $instructions),
            $this->userPrompt($records, $sourceFields),
        );
        return $this->filter($answer, $sourceFields, $entityType, $taxonomies);
    }

    /**
     * @param list<string> $taxonomies
     */
    private function systemPrompt(
        string $entityType,
        string $postType,
        string $taxonomy,
        array $taxonomies,
        string $instructions
    ): string {
        $target = match ($entityType) {
            'user'  => 'WordPress users',
            'term'  => sprintf('WordPress terms in the "%s" taxonomy', $taxonomy),
            default => sprintf('WordPress posts of type "%s"', '' !== $postType ? $postType : 'post'),
        };
        $lines = [
            'You help configure a WordPress import. Given sample records from a data source, propose how to map'
            . ' source fields onto ' . $target . '.',
            'Rules:',
            '- Use only these destination keys: ' . implode(', ', $this->destinations->coreFields($entityType)) . '.',
            '- A custom field is "meta_" followed by a lowercase key of letters, digits and underscores, for example'
            . ' meta_sku.',
        ];
        if ([] !== $taxonomies) {
            $lines[] = '- Terms are assigned with one of: '
                . implode(', ', array_map(static fn (string $slug): string => 'tax_' . $slug, $taxonomies)) . '.';
        }
        $lines[] = '- Use only the source fields listed in the message, exactly as written.';
        $lines[] = '- "transform" is one of: ' . implode(', ', $this->transforms->names()) . ', or null.';
        $lines[] = '- "title_source" is the source field for the title. "content_template" is text with'
            . ' {{field}} placeholders for the main content, or an empty string.';
        $lines[] = '- "unique_fields" lists the source fields that identify a record across imports (an id or sku),'
            . ' most stable first.';
        $lines[] = '- "confidence" is a number from 0 to 1. "reasoning" is one sentence.';
        $lines[] = 'Answer with only a JSON object of this exact shape:';
        $lines[] = '{"title_source": "", "content_template": "", "mappings": [{"source": "", "destination": "",'
            . ' "transform": null}], "unique_fields": [], "confidence": 0.0, "reasoning": ""}';
        if ('' !== trim($instructions)) {
            $lines[] = 'Additional instructions from the site owner:';
            $lines[] = $instructions;
        }
        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param list<string>               $sourceFields
     */
    private function userPrompt(array $records, array $sourceFields): string
    {
        $sample = array_slice($records, 0, self::MAX_RECORDS);
        $sample = array_map(fn (array $record): array => $this->truncate($record), $sample);
        $json   = (string) wp_json_encode($sample);
        while (strlen($json) > self::MAX_SAMPLE_CHARS && count($sample) > 1) {
            array_pop($sample);
            $json = (string) wp_json_encode($sample);
        }
        return "Source fields:\n- " . implode("\n- ", $sourceFields) . "\n\nSample records (JSON):\n" . $json;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function truncate(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->truncate($item);
            } elseif (is_string($item) && mb_strlen($item) > self::MAX_VALUE_LENGTH) {
                $value[$key] = mb_substr($item, 0, self::MAX_VALUE_LENGTH) . '…';
            }
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $answer
     * @param list<string>         $sourceFields
     * @param list<string>         $taxonomies
     * @return array{title_source: string, content_template: string, mappings: list<array{source: string, destination: string, transform: string}>, unique_fields: list<string>, confidence: float, reasoning: string, dropped: list<array{source: string, destination: string, transform: string, reason: string}>}
     */
    private function filter(array $answer, array $sourceFields, string $entityType, array $taxonomies): array
    {
        $known    = array_fill_keys($sourceFields, true);
        $seen     = [];
        $mappings = [];
        $dropped  = [];
        foreach ((array) ($answer['mappings'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $source      = is_string($row['source'] ?? null) ? $row['source'] : '';
            $destination = is_string($row['destination'] ?? null) ? $row['destination'] : '';
            $transform   = is_string($row['transform'] ?? null) ? $row['transform'] : '';
            $entry       = ['source' => $source, 'destination' => $destination, 'transform' => $transform];

            $reason = null;
            if (! isset($known[$source])) {
                $reason = 'unknown_source';
            } elseif (! $this->destinations->isAllowed($destination, $entityType, $taxonomies)) {
                $reason = 'unknown_destination';
            } elseif ('' !== $transform && ! $this->transforms->has($transform)) {
                $reason = 'unknown_transform';
            } elseif (isset($seen[$source])) {
                $reason = 'duplicate_source';
            }

            if (null === $reason) {
                $seen[$source] = true;
                $mappings[]    = $entry;
            } else {
                $dropped[] = $entry + ['reason' => $reason];
            }
        }

        $unique = [];
        foreach ((array) ($answer['unique_fields'] ?? []) as $field) {
            if (is_string($field) && isset($known[$field])) {
                $unique[] = $field;
            }
        }
        $title      = is_string($answer['title_source'] ?? null) ? $answer['title_source'] : '';
        $confidence = is_numeric($answer['confidence'] ?? null) ? (float) $answer['confidence'] : 0.0;

        return [
            'title_source'     => isset($known[$title]) ? $title : '',
            'content_template' => is_string($answer['content_template'] ?? null) ? $answer['content_template'] : '',
            'mappings'         => $mappings,
            'unique_fields'    => $unique,
            'confidence'       => max(0.0, min(1.0, $confidence)),
            'reasoning'        => is_string($answer['reasoning'] ?? null) ? $answer['reasoning'] : '',
            'dropped'          => $dropped,
        ];
    }
}
```

`MappingTransforms::names()` — check it exists (`grep -n "function names" src/Importer/MappingTransforms.php`); if it does not, add `/** @return list<string> */ public function names(): array { return array_keys($this->registry); }` to that class (the `transforms` endpoint likely already uses something equivalent — reuse its name if one exists).

- [ ] **Step 3: Gates and commit**

Run: `composer test -- --filter FieldMappingSuggesterTest` → 6 pass; then the full gates. PHPStan may want the `array{…}` return shape repeated on `filter()`; it is there.

Commit message:

```
feat(ai): mapping suggester that cannot invent keys

The prompt carries the exact vocabulary — the entity's core fields, the
meta_ rule, the tax_ slugs registered on the post type, the registered
transform names — and the answer is filtered against the same lists.
A mapping naming a source path the wizard does not offer, a destination
outside the vocabulary, an unregistered transform, or a source already
mapped is dropped and reported with its reason; the title source and
unique fields are filtered to known paths; confidence is clamped. The
sample is capped at ten records, two hundred characters per value and
twelve thousand characters overall.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Ai/FieldMappingSuggester.php src/Importer/MappingTransforms.php tests/Unit/Ai/FieldMappingSuggesterTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 6: `AiEndpoint`, container wiring, `aiConfigured` in the enqueuer

**Files:**
- Create: `src/Api/Endpoints/AiEndpoint.php`
- Modify: `src/Admin/AssetEnqueuer.php`, `src/Plugin.php`
- Test: `tests/Unit/Api/Endpoints/AiEndpointTest.php`; modify `tests/Unit/Admin/AssetEnqueuerTest.php`, `tests/Unit/PluginTest.php`

**Interfaces:**
- Routes: `GET ai/providers` → `{ providers, configured, provider }`; `POST settings/ai/test` → `{ ok, models_count, model_listed, model }` or 409/502; `POST ai/suggest-mappings` → the suggester's result or 400/409/502. `AiEndpoint::TIME_LIMIT = 120`.
- `new AssetEnqueuer(string $buildDir, string $buildUrl, SettingsStore $settings)`; the localised object gains `aiConfigured: bool`.

- [ ] **Step 1: Failing endpoint test**

`tests/Unit/Api/Endpoints/AiEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Api\Endpoints\AiEndpoint;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AiEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
        ];
    }

    private function endpoint(): AiEndpoint
    {
        $store    = new SettingsStore(new SettingsSchema());
        $registry = new ProviderRegistry();
        return new AiEndpoint(
            $registry,
            new AiClientFactory($store, $registry),
            new FieldMappingSuggester(new MappingTransforms(), new DestinationFields()),
            $store,
        );
    }

    private function configure(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-live', 'model' => 'gpt-4o-mini', 'instructions' => 'Prefer SKU.'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '');
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        return $request;
    }

    private function goodAnswer(): string
    {
        return json_encode(['choices' => [['message' => ['content' => json_encode([
            'title_source' => 'name', 'content_template' => '',
            'mappings' => [['source' => 'sku', 'destination' => 'meta_sku', 'transform' => null]],
            'unique_fields' => ['sku'], 'confidence' => 0.8, 'reasoning' => 'ok',
        ])]]]]);
    }

    public function test_register_wires_three_routes(): void
    {
        $this->endpoint()->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');

        self::assertContains('/ai/providers', $routes);
        self::assertContains('/settings/ai/test', $routes);
        self::assertContains('/ai/suggest-mappings', $routes);
    }

    public function test_providers_describe_the_registry_and_the_configured_state(): void
    {
        $data = $this->endpoint()->providers(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['openai', 'anthropic'], array_column($data['providers'], 'id'));
        self::assertArrayNotHasKey('base_url', $data['providers'][0]);
        self::assertFalse($data['configured']);
        self::assertSame('', $data['provider']);

        $this->configure();
        $data = $this->endpoint()->providers(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertTrue($data['configured']);
        self::assertSame('openai', $data['provider']);
        self::assertStringNotContainsString('sk-live', (string) json_encode($data));
    }

    public function test_test_connection_is_409_when_nothing_is_configured(): void
    {
        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_not_configured', $response->get_error_code());
        self::assertSame(409, $response->get_error_data()['status']);
    }

    public function test_test_connection_reports_models_and_whether_the_model_is_listed(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini']]]), 'status' => 200],
        ];

        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(
            ['ok' => true, 'models_count' => 2, 'model_listed' => true, 'model' => 'gpt-4o-mini'],
            $response->get_data()['data'],
        );
        self::assertSame('Bearer sk-live', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization']);
    }

    public function test_test_connection_uses_draft_values_and_warns_on_an_unlisted_model(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['data' => [['id' => 'claude-opus-5']]]), 'status' => 200]];

        $data = $this->endpoint()->testConnection($this->post([
            'provider' => 'anthropic', 'api_key' => 'sk-ant-draft', 'model' => 'claude-nope',
        ]))->get_data()['data'];

        self::assertFalse($data['model_listed']);
        self::assertSame('claude-nope', $data['model']);
        self::assertSame('sk-ant-draft', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['x-api-key']);
        self::assertSame('https://api.anthropic.com/v1/models', $GLOBALS['wp_test_http_calls'][0]['url']);
    }

    public function test_test_connection_surfaces_a_rejected_key_as_502_without_the_key(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['error' => ['message' => 'Incorrect API key provided: sk-live']]), 'status' => 401],
        ];

        $response = $this->endpoint()->testConnection($this->post([]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_request_failed', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
        self::assertStringContainsString('401', $response->get_error_message());
        self::assertStringNotContainsString('sk-live', $response->get_error_message());
    }

    public function test_suggest_requires_records_and_fields(): void
    {
        $this->configure();

        $response = $this->endpoint()->suggestMappings($this->post(['sample_records' => [], 'source_fields' => ['sku']]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
        self::assertSame(400, $response->get_error_data()['status']);
    }

    public function test_suggest_is_409_when_not_configured(): void
    {
        $response = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'post', 'post_type' => 'post',
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_not_configured', $response->get_error_code());
        self::assertSame([], $GLOBALS['wp_test_http_calls'], 'nothing is sent when nothing is configured');
    }

    public function test_suggest_returns_the_filtered_result_and_passes_instructions(): void
    {
        $this->configure();
        $GLOBALS['wp_test_http_queue'] = [['body' => $this->goodAnswer(), 'status' => 200]];

        $data = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a', 'name' => 'A']], 'source_fields' => ['sku', 'name'],
            'entity_type' => 'post', 'post_type' => 'post', 'taxonomy' => '',
        ]))->get_data()['data'];

        self::assertSame('name', $data['title_source']);
        self::assertSame([['source' => 'sku', 'destination' => 'meta_sku', 'transform' => '']], $data['mappings']);
        self::assertSame(['sku'], $data['unique_fields']);
        self::assertSame([], $data['dropped']);
        $sent = json_decode((string) $GLOBALS['wp_test_http_calls'][0]['args']['body'], true);
        self::assertStringContainsString('Prefer SKU.', $sent['messages'][0]['content']);
    }

    public function test_suggest_rejects_an_unknown_entity_type(): void
    {
        $this->configure();

        $response = $this->endpoint()->suggestMappings($this->post([
            'sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'comment',
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('invalid_request', $response->get_error_code());
    }

    public function test_suggest_maps_provider_and_answer_failures_to_502(): void
    {
        $this->configure();
        $body = ['sample_records' => [['sku' => 'a']], 'source_fields' => ['sku'], 'entity_type' => 'post', 'post_type' => 'post'];

        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode(['error' => ['message' => 'overloaded']]), 'status' => 529]];
        $response = $this->endpoint()->suggestMappings($this->post($body));
        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_request_failed', $response->get_error_code());

        $prose = json_encode(['choices' => [['message' => ['content' => 'I would rather chat.']]]]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $prose, 'status' => 200], ['body' => $prose, 'status' => 200]];
        $response = $this->endpoint()->suggestMappings($this->post($body));
        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('ai_bad_response', $response->get_error_code());
        self::assertSame(502, $response->get_error_data()['status']);
    }

    public function test_routes_require_manage_options(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        $this->endpoint()->register();

        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] as $call) {
            self::assertFalse(($call['args']['permission_callback'])());
        }
    }
}
```

Run: `composer test -- --filter AiEndpointTest` → class not found.

- [ ] **Step 2: Endpoint**

`src/Api/Endpoints/AiEndpoint.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Ai\AiClientFactory;
use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiNotConfiguredException;
use FluxImporter\Ai\Exceptions\AiRequestException;
use FluxImporter\Ai\FieldMappingSuggester;
use FluxImporter\Ai\ProviderRegistry;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Settings\SettingsStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AiEndpoint extends BaseEndpoint
{
    /** A provider call can outlast a shared host's default 30 seconds. */
    public const TIME_LIMIT = 120;

    private const ENTITY_TYPES = ['post', 'user', 'term'];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AiClientFactory $factory,
        private readonly FieldMappingSuggester $suggester,
        private readonly SettingsStore $settings
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('ai/providers', ['methods' => 'GET', 'callback' => [$this, 'providers']]);
        $this->registerRoute('settings/ai/test', ['methods' => 'POST', 'callback' => [$this, 'testConnection']]);
        $this->registerRoute('ai/suggest-mappings', ['methods' => 'POST', 'callback' => [$this, 'suggestMappings']]);
    }

    public function providers(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success([
            'providers'  => $this->registry->describe(),
            'configured' => $this->factory->isConfigured(),
            'provider'   => $this->settings->ai()['provider'],
        ]);
    }

    public function testConnection(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body     = $this->jsonBody($request);
        $override = [];
        foreach (['provider', 'api_key', 'model'] as $key) {
            if (is_string($body[$key] ?? null) && '' !== $body[$key]) {
                $override[$key] = $body[$key];
            }
        }

        try {
            $client = $this->factory->create($override);
            $models = $client->listModels();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success([
            'ok'           => true,
            'models_count' => count($models),
            'model_listed' => in_array($client->model(), $models, true),
            'model'        => $client->model(),
        ]);
    }

    public function suggestMappings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body    = $this->jsonBody($request);
        $records = $this->listOfArrays($body['sample_records'] ?? null);
        $fields  = $this->listOfStrings($body['source_fields'] ?? null);
        if ([] === $records || [] === $fields) {
            return $this->error('invalid_request', 'Send at least one sample record and one source field.', 400);
        }
        $entityType = is_string($body['entity_type'] ?? null) ? $body['entity_type'] : 'post';
        if (! in_array($entityType, self::ENTITY_TYPES, true)) {
            return $this->error('invalid_request', 'Unknown entity type.', 400);
        }

        try {
            $client = $this->factory->create();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        }

        set_time_limit(self::TIME_LIMIT);

        try {
            $result = $this->suggester->suggest(
                $client,
                $records,
                $fields,
                $entityType,
                is_string($body['post_type'] ?? null) ? $body['post_type'] : '',
                is_string($body['taxonomy'] ?? null) ? $body['taxonomy'] : '',
                $this->settings->ai()['instructions'],
            );
        } catch (AiBadResponseException $e) {
            return $this->error('ai_bad_response', $e->getMessage(), 502);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        return is_array($body) ? $body : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOfArrays(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function listOfStrings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && '' !== $item) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
```

If PHPCS flags `set_time_limit`, add on the line above it: `// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default limit` (use the exact sniff name PHPCS prints).

- [ ] **Step 3: Enqueuer**

`src/Admin/AssetEnqueuer.php`: add `use FluxImporter\Settings\SettingsStore;`; the constructor becomes

```php
    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl,
        private readonly SettingsStore $settings
    ) {
    }
```

and the localised array gains `'aiConfigured' => $this->settings->aiConfigured(),` after `isDev`.

`tests/Unit/Admin/AssetEnqueuerTest.php`: add `use FluxImporter\Settings\SettingsSchema; use FluxImporter\Settings\SettingsStore;`, add `$GLOBALS['wp_test_options'] = [];` to `setUp`, and a helper

```php
    private function store(): SettingsStore
    {
        return new SettingsStore(new SettingsSchema());
    }
```

Then every `new AssetEnqueuer(buildDir: …, buildUrl: '…')` gains `, settings: $this->store()` as a third named argument (eleven constructions; `sed -i "s|buildUrl: 'https://example.test/build/')|buildUrl: 'https://example.test/build/', settings: \$this->store())|"` does it in one go — check the count afterwards). Append:

```php
    public function test_localizes_whether_ai_is_configured(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');
        self::assertFalse($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai', 'api_key' => 'sk']];
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');
        self::assertTrue($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'create-import.asset.php');
        rmdir($buildDir);
    }
```

- [ ] **Step 4: Container**

In `src/Plugin.php`, before the `$endpoints = [` array, add entries for `\FluxImporter\Ai\ProviderRegistry` (no args), `\FluxImporter\Destination\DestinationFields` (no args), `\FluxImporter\Ai\AiClientFactory` (`SettingsStore`, `ProviderRegistry`), `\FluxImporter\Ai\FieldMappingSuggester` (`MappingTransforms`, `DestinationFields`), and `\FluxImporter\Api\Endpoints\AiEndpoint` (`ProviderRegistry`, `AiClientFactory`, `FieldMappingSuggester`, `SettingsStore`), in the same `static fn (Container $c): … => new …(…)` style as the `SettingsEndpoint` entries above them. Add `\FluxImporter\Api\Endpoints\AiEndpoint::class,` to `$endpoints` after `SettingsEndpoint::class`. In the `AssetEnqueuer` entry, add `settings: $c->get(\FluxImporter\Settings\SettingsStore::class),` as the third named argument (its closure must take `Container $c`).

Append to `tests/Unit/PluginTest.php`:

```php
    public function test_container_resolves_slice_p_ai_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(\FluxImporter\Ai\ProviderRegistry::class, $c->get(\FluxImporter\Ai\ProviderRegistry::class));
        self::assertInstanceOf(\FluxImporter\Ai\AiClientFactory::class, $c->get(\FluxImporter\Ai\AiClientFactory::class));
        self::assertInstanceOf(
            \FluxImporter\Ai\FieldMappingSuggester::class,
            $c->get(\FluxImporter\Ai\FieldMappingSuggester::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Destination\DestinationFields::class,
            $c->get(\FluxImporter\Destination\DestinationFields::class),
        );
        self::assertInstanceOf(\FluxImporter\Api\Endpoints\AiEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\AiEndpoint::class));
        self::assertInstanceOf(\FluxImporter\Admin\AssetEnqueuer::class, $c->get(\FluxImporter\Admin\AssetEnqueuer::class));
    }

    public function test_rest_controller_registers_the_ai_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->container()->get(RestController::class)->registerEndpoints();

        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/ai/providers', $routes);
        self::assertContains('/ai/suggest-mappings', $routes);
        self::assertContains('/settings/ai/test', $routes);
    }
```

- [ ] **Step 5: Gates and commit**

Run: `composer test -- --filter 'AiEndpointTest|AssetEnqueuerTest|PluginTest'` → green; then the full gates.

Commit message:

```
feat(ai): providers, test-connection and suggest-mappings routes

GET ai/providers describes the registry and whether AI is configured;
POST settings/ai/test lists the provider's models with the stored key
or a draft one, so the button works before a save, and says whether the
chosen model is listed; POST ai/suggest-mappings takes the sample
records and source paths Step 5 already has, never a vocabulary from
the client, and answers 400, 409 pointing at Settings, or 502 with the
provider's words. The endpoint raises the PHP time limit first. The
enqueuer localises aiConfigured so the wizard knows without a request.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Api/Endpoints/AiEndpoint.php src/Admin/AssetEnqueuer.php src/Plugin.php tests/Unit/Api/Endpoints/AiEndpointTest.php tests/Unit/Admin/AssetEnqueuerTest.php tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 7: JS shared — `ConfirmDialog` moves, `useSourceFields` returns records, three hooks

**Files:**
- Create: `assets/admin/js/shared/ConfirmDialog.jsx`, `shared/useAiProviders.js`, `shared/useTestAiConnection.js`, `shared/useSuggestMappings.js`
- Modify: `run-import/components/ConfirmDialog.jsx` (re-export), `run-import/RunImportPage.jsx` (`cancelLabel`), `shared/useSourceFields.js`
- Test: `__tests__/ConfirmDialog.test.jsx` (adjust), `__tests__/useSourceFields.test.js` (extend), `__tests__/useAiProviders.test.js`, `__tests__/useTestAiConnection.test.js`, `__tests__/useSuggestMappings.test.js`

**Interfaces:**
- `ConfirmDialog( { title, body, confirmLabel, cancelLabel = __( 'Cancel' ), onConfirm, onCancel } )` from `shared/ConfirmDialog.jsx`.
- `useSourceFields()` returns `{ fields, records, isLoading, error }`.
- `useAiProviders()` → `{ providers, configured, provider, isLoading, error }` from `GET ai/providers`.
- `useTestAiConnection()` → `{ test( { provider, api_key, model } ), isTesting, result, error, reset }` posting to `settings/ai/test`.
- `useSuggestMappings()` → `{ suggest( payload ), isLoading, result, error, reset }` posting to `ai/suggest-mappings`.

- [ ] **Step 1: Move the dialog**

Create `assets/admin/js/shared/ConfirmDialog.jsx` with the current content of `run-import/components/ConfirmDialog.jsx`, changed so the dismiss button's label is a prop: add `cancelLabel` to the JSDoc (`@param {string} [props.cancelLabel] Label for the dismiss action; defaults to "Cancel".`) and the destructuring (`cancelLabel = __( 'Cancel', 'flux-importer' )`), and render `{ cancelLabel }` where `__( 'Keep running', 'flux-importer' )` was. Replace `run-import/components/ConfirmDialog.jsx` with the one line `export { ConfirmDialog } from '../../shared/ConfirmDialog.jsx';`. In `run-import/RunImportPage.jsx`, add `cancelLabel={ __( 'Keep running', 'flux-importer' ) }` to the `<ConfirmDialog` element. In `__tests__/ConfirmDialog.test.jsx`, import from `'../shared/ConfirmDialog.jsx'`, pass `cancelLabel="Keep running"` in the third test, and add a fourth test asserting the default dismiss label is `Cancel`. Run `npx wp-scripts test-unit-js assets/admin/js/__tests__/ConfirmDialog.test.jsx assets/admin/js/__tests__/RunImportPage.test.jsx` → green.

- [ ] **Step 2: `useSourceFields` returns records**

In `shared/useSourceFields.js`: add `const [ records, setRecords ] = useState( [] );`, call `setRecords( records )` right before the `Set` is built (and `setRecords( [] )` in the catch), and return `{ fields, records, isLoading, error }`. Add to `__tests__/useSourceFields.test.js` a test that, with `restClient.post` resolving `[ { sku: 'a' }, { sku: 'b' } ]`, `result.current.records` equals that array (read the existing tests in that file for the mock and `renderHook` pattern).

- [ ] **Step 3: Failing hook tests**

`__tests__/useAiProviders.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { get: jest.fn() },
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useAiProviders } from '../shared/useAiProviders.js';

describe( 'useAiProviders', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'loads providers and the configured state', async () => {
		restClient.get.mockResolvedValue( {
			providers: [ { id: 'openai', label: 'OpenAI', default_model: 'gpt-4o-mini', models: [ 'gpt-4o-mini' ] } ],
			configured: true,
			provider: 'openai',
		} );
		const { result } = renderHook( () => useAiProviders() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( restClient.get ).toHaveBeenCalledWith( 'ai/providers' );
		expect( result.current.providers[ 0 ].id ).toBe( 'openai' );
		expect( result.current.configured ).toBe( true );
		expect( result.current.provider ).toBe( 'openai' );
	} );

	it( 'reports a failure and leaves an empty list', async () => {
		restClient.get.mockRejectedValue( { message: 'boom' } );
		const { result } = renderHook( () => useAiProviders() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.error.message ).toBe( 'boom' );
		expect( result.current.providers ).toEqual( [] );
		expect( result.current.configured ).toBe( false );
	} );
} );
```

`__tests__/useTestAiConnection.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { post: jest.fn() },
} ) );

import { act, renderHook } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTestAiConnection } from '../shared/useTestAiConnection.js';

describe( 'useTestAiConnection', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'posts the draft values and keeps the result', async () => {
		restClient.post.mockResolvedValue( { ok: true, models_count: 3, model_listed: false, model: 'x' } );
		const { result } = renderHook( () => useTestAiConnection() );

		await act( async () => {
			await result.current.test( { provider: 'openai', api_key: 'sk', model: 'x' } );
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'settings/ai/test', { provider: 'openai', api_key: 'sk', model: 'x' } );
		expect( result.current.result.models_count ).toBe( 3 );
		expect( result.current.error ).toBeNull();
		expect( result.current.isTesting ).toBe( false );
	} );

	it( 'keeps the error and can reset', async () => {
		restClient.post.mockRejectedValue( { code: 'ai_request_failed', message: 'The AI provider answered 401', status: 502 } );
		const { result } = renderHook( () => useTestAiConnection() );

		await act( async () => {
			await result.current.test( { provider: 'openai' } );
		} );
		expect( result.current.error.message ).toMatch( /401/ );
		expect( result.current.result ).toBeNull();

		act( () => result.current.reset() );
		expect( result.current.error ).toBeNull();
	} );
} );
```

`__tests__/useSuggestMappings.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { post: jest.fn() },
} ) );

import { act, renderHook } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useSuggestMappings } from '../shared/useSuggestMappings.js';

const PAYLOAD = {
	sample_records: [ { sku: 'a' } ],
	source_fields: [ 'sku' ],
	entity_type: 'post',
	post_type: 'post',
	taxonomy: '',
};

describe( 'useSuggestMappings', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'posts the payload and resolves with the result', async () => {
		const answer = { title_source: 'name', mappings: [], unique_fields: [], confidence: 0.5, reasoning: 'r', dropped: [] };
		restClient.post.mockResolvedValue( answer );
		const { result } = renderHook( () => useSuggestMappings() );

		let returned;
		await act( async () => {
			returned = await result.current.suggest( PAYLOAD );
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'ai/suggest-mappings', PAYLOAD );
		expect( returned ).toEqual( answer );
		expect( result.current.result ).toEqual( answer );
		expect( result.current.isLoading ).toBe( false );
	} );

	it( 'keeps a failure as error and resolves with null', async () => {
		restClient.post.mockRejectedValue( { code: 'ai_not_configured', message: 'Connect an AI provider', status: 409 } );
		const { result } = renderHook( () => useSuggestMappings() );

		let returned;
		await act( async () => {
			returned = await result.current.suggest( PAYLOAD );
		} );

		expect( returned ).toBeNull();
		expect( result.current.error.status ).toBe( 409 );
		expect( result.current.result ).toBeNull();
	} );
} );
```

Run the three → cannot find module.

- [ ] **Step 4: Hooks**

`shared/useAiProviders.js`:

```js
import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * The AI providers the server knows and whether one is configured.
 *
 * @return {Object} `{ providers, configured, provider, isLoading, error }`.
 */
export function useAiProviders() {
	const [ providers, setProviders ] = useState( [] );
	const [ configured, setConfigured ] = useState( false );
	const [ provider, setProvider ] = useState( '' );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'ai/providers' );
				if ( cancelled ) {
					return;
				}
				setProviders( Array.isArray( data?.providers ) ? data.providers : [] );
				setConfigured( true === data?.configured );
				setProvider( 'string' === typeof data?.provider ? data.provider : '' );
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setProviders( [] );
				setConfigured( false );
			} finally {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelled = true;
		};
	}, [] );

	return { providers, configured, provider, isLoading, error };
}
```

`shared/useTestAiConnection.js`:

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * Tries a provider connection with draft values; the server falls back to what is stored.
 *
 * @return {Object} `{ test, isTesting, result, error, reset }`.
 */
export function useTestAiConnection() {
	const [ isTesting, setIsTesting ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const test = useCallback( async ( draft ) => {
		setIsTesting( true );
		setResult( null );
		setError( null );
		try {
			const data = await restClient.post( 'settings/ai/test', draft );
			if ( ! unmountedRef.current ) {
				setResult( data );
			}
			return data;
		} catch ( err ) {
			if ( ! unmountedRef.current ) {
				setError( err );
			}
			return null;
		} finally {
			if ( ! unmountedRef.current ) {
				setIsTesting( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { test, isTesting, result, error, reset };
}
```

`shared/useSuggestMappings.js`:

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * Asks the server for a mapping suggestion built from the records Step 5 already has.
 *
 * `suggest()` resolves with the server's result, or with null after a failure that
 * is kept in `error` — a 409 means AI is not configured, a 502 carries the
 * provider's words.
 *
 * @return {Object} `{ suggest, isLoading, result, error, reset }`.
 */
export function useSuggestMappings() {
	const [ isLoading, setIsLoading ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const suggest = useCallback( async ( payload ) => {
		setIsLoading( true );
		setResult( null );
		setError( null );
		try {
			const data = await restClient.post( 'ai/suggest-mappings', payload );
			if ( ! unmountedRef.current ) {
				setResult( data );
			}
			return data;
		} catch ( err ) {
			if ( ! unmountedRef.current ) {
				setError( err );
			}
			return null;
		} finally {
			if ( ! unmountedRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { suggest, isLoading, result, error, reset };
}
```

- [ ] **Step 5: Lint, test, commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test` → green.

Commit message:

```
feat(ai): shared hooks for providers, test connection and suggestions

ConfirmDialog moves to shared with the dismiss label as a prop, so the
mapping step and the run page share one dialog instead of two copies.
useSourceFields hands back the sample records it already fetches, so
Step 5 can send them without a second fetch. Three small hooks wrap the
AI routes and keep the restClient error untouched, so the pages can
tell a 409 from a provider failure.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/shared assets/admin/js/run-import assets/admin/js/__tests__
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 8: The Settings AI tab

**Files:**
- Create: `assets/admin/js/settings/components/AiTab.jsx`
- Modify: `settings/components/SecretField.jsx` (caption props), `settings/SettingsPage.jsx` (third tab), `settings/components/ResetDialog.jsx` and `AdvancedTab.jsx` (copy)
- Test: `__tests__/AiTab.test.jsx`; adjust `__tests__/SettingsPage.test.jsx` (tab present) and `__tests__/SecretField.test.jsx` (custom captions)

**Interfaces:**
- `SecretField` gains optional props `savedText`, `noneText`, `pendingClearText`, `clearLabel`, `placeholder` with the password defaults it has today.
- `AiTab( { draft, locked, secrets, fieldErrors, onChange } )`. Accessible names: `Provider` (select with options `None (AI off)`, `OpenAI`, `Anthropic`), `API key`, `Model`, `Instructions`, button `Test connection`; captions `An API key is saved.` / `No API key saved.` / `The saved API key will be removed when you save.`; button `Clear saved API key`; disclosure text "When you use AI features, sample records from your source are sent to the provider you choose."; success notice "Connected. N models available."; warning "The model "X" is not in the provider's list."
- `SettingsPage` tabs: General, AI, Advanced.

- [ ] **Step 1: `SecretField` caption props**

Add the five optional props with defaults equal to today's strings (`savedText = __( 'A password is saved.' )`, `noneText = __( 'No password saved.' )`, `pendingClearText = __( 'The saved password will be removed when you save.' )`, `clearLabel = __( 'Clear saved password' )`, `placeholder = __( 'Enter a new password to replace the saved one' )`) and use them where the literals were; update the JSDoc. Existing tests stay green; add one test to `SecretField.test.jsx` that passes all five and asserts the custom texts render.

- [ ] **Step 2: Failing `AiTab` test**

`__tests__/AiTab.test.jsx`:

```jsx
jest.mock( '../shared/useAiProviders.js', () => ( {
	__esModule: true,
	useAiProviders: jest.fn(),
} ) );
jest.mock( '../shared/useTestAiConnection.js', () => ( {
	__esModule: true,
	useTestAiConnection: jest.fn(),
} ) );

import { fireEvent, render, screen } from '@testing-library/react';
import { AiTab } from '../settings/components/AiTab.jsx';
import { useAiProviders } from '../shared/useAiProviders.js';
import { useTestAiConnection } from '../shared/useTestAiConnection.js';

const PROVIDERS = [
	{ id: 'openai', label: 'OpenAI', default_model: 'gpt-4o-mini', models: [ 'gpt-4o-mini', 'gpt-4o' ] },
	{ id: 'anthropic', label: 'Anthropic', default_model: 'claude-haiku-4-5-20251001', models: [ 'claude-haiku-4-5-20251001' ] },
];

function renderTab( overrides = {}, hooks = {} ) {
	useAiProviders.mockReturnValue( { providers: PROVIDERS, configured: false, provider: '', isLoading: false, error: null, ...hooks.providers } );
	const connection = { test: jest.fn().mockResolvedValue( null ), isTesting: false, result: null, error: null, reset: jest.fn(), ...hooks.connection };
	useTestAiConnection.mockReturnValue( connection );
	const props = {
		draft: { ai: { provider: '', model: '', instructions: '' } },
		locked: [],
		secrets: { 'ai.api_key': false },
		fieldErrors: {},
		onChange: jest.fn(),
		...overrides,
	};
	render( <AiTab { ...props } /> );
	return { props, connection };
}

describe( 'AiTab', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'renders the controls and the disclosure', () => {
		renderTab();
		expect( screen.getByLabelText( 'Provider' ) ).toHaveValue( '' );
		expect( screen.getByRole( 'option', { name: 'None (AI off)' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'option', { name: 'Anthropic' } ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'API key' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No API key saved.' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Model' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Instructions' ) ).toBeInTheDocument();
		expect( screen.getByText( /sample records from your source are sent/i ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Test connection' } ) ).toBeDisabled();
	} );

	it( 'reports changes with section and name', () => {
		const { props } = renderTab();
		fireEvent.change( screen.getByLabelText( 'Provider' ), { target: { value: 'anthropic' } } );
		fireEvent.change( screen.getByLabelText( 'API key' ), { target: { value: 'sk-ant' } } );
		fireEvent.change( screen.getByLabelText( 'Model' ), { target: { value: 'claude-opus-5' } } );
		fireEvent.change( screen.getByLabelText( 'Instructions' ), { target: { value: 'Prefer SKU.' } } );
		expect( props.onChange ).toHaveBeenCalledWith( 'ai', 'provider', 'anthropic' );
		expect( props.onChange ).toHaveBeenCalledWith( 'ai', 'api_key', 'sk-ant' );
		expect( props.onChange ).toHaveBeenCalledWith( 'ai', 'model', 'claude-opus-5' );
		expect( props.onChange ).toHaveBeenCalledWith( 'ai', 'instructions', 'Prefer SKU.' );
	} );

	it( 'names the default model in the help text and offers suggestions', () => {
		renderTab( { draft: { ai: { provider: 'openai', model: '', instructions: '' } } } );
		expect( screen.getByText( /Leave empty to use gpt-4o-mini/ ) ).toBeInTheDocument();
		expect( document.querySelector( 'datalist option[value="gpt-4o"]' ) ).not.toBeNull();
	} );

	it( 'tests the connection with the draft values and shows the outcome', async () => {
		const { connection } = renderTab( {
			draft: { ai: { provider: 'openai', api_key: 'sk-draft', model: 'gpt-4o', instructions: '' } },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Test connection' } ) );
		expect( connection.test ).toHaveBeenCalledWith( { provider: 'openai', api_key: 'sk-draft', model: 'gpt-4o' } );
	} );

	it( 'omits an untouched key so the server uses the stored one', () => {
		const { connection } = renderTab( {
			draft: { ai: { provider: 'openai', model: '', instructions: '' } },
			secrets: { 'ai.api_key': true },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Test connection' } ) );
		expect( connection.test ).toHaveBeenCalledWith( { provider: 'openai', model: '' } );
		expect( screen.getByText( 'An API key is saved.' ) ).toBeInTheDocument();
	} );

	it( 'shows success with a warning for an unlisted model, and provider errors', () => {
		renderTab(
			{ draft: { ai: { provider: 'openai', model: 'gpt-nope', instructions: '' } } },
			{ connection: { result: { ok: true, models_count: 12, model_listed: false, model: 'gpt-nope' } } }
		);
		expect( screen.getAllByText( /Connected\. 12 models available\./ ).length ).toBeGreaterThan( 0 );
		expect( screen.getAllByText( /"gpt-nope" is not in the provider's list/ ).length ).toBeGreaterThan( 0 );
	} );

	it( 'shows the provider error', () => {
		renderTab(
			{ draft: { ai: { provider: 'openai', model: '', instructions: '' } } },
			{ connection: { error: { message: 'The AI provider answered 401: Incorrect API key provided: ***' } } }
		);
		expect( screen.getAllByText( /answered 401/ ).length ).toBeGreaterThan( 0 );
	} );

	it( 'locks the key when a constant defines it', () => {
		renderTab( { locked: [ 'ai.api_key' ], secrets: { 'ai.api_key': true } } );
		expect( screen.getByLabelText( 'API key' ) ).toBeDisabled();
		expect( screen.getByText( 'Defined in wp-config.php.' ) ).toBeInTheDocument();
	} );

	it( 'shows inline errors under the fields they name', () => {
		renderTab( { fieldErrors: { 'ai.provider': 'invalid', 'ai.instructions': 'range' } } );
		expect( screen.getAllByText( 'Enter a valid value.' ).length ).toBeGreaterThan( 0 );
		expect( screen.getAllByText( 'This value is out of range.' ).length ).toBeGreaterThan( 0 );
	} );
} );
```

Run → cannot find module.

- [ ] **Step 3: `AiTab`**

`settings/components/AiTab.jsx`:

```jsx
import {
	Button,
	Notice,
	Panel,
	PanelBody,
	PanelRow,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useAiProviders } from '../../shared/useAiProviders.js';
import { useTestAiConnection } from '../../shared/useTestAiConnection.js';
import { FieldError } from './FieldError.jsx';
import { SecretField } from './SecretField.jsx';

const FALLBACK_PROVIDERS = [
	{ id: 'openai', label: 'OpenAI', default_model: 'gpt-4o-mini', models: [] },
	{ id: 'anthropic', label: 'Anthropic', default_model: '', models: [] },
];

/**
 * AI tab: provider, key, model, instructions, and a connection test.
 *
 * The key never shows what is stored; "Test connection" sends the draft's provider
 * and model and the key only if the user typed one, so the server falls back to
 * the stored key otherwise.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {string[]} props.locked      Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets     Dotted secret key => whether a value is saved.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function AiTab( { draft, locked, secrets, fieldErrors, onChange } ) {
	const ai = draft?.ai || {};
	const { providers } = useAiProviders();
	const connection = useTestAiConnection();
	const datalistId = useId();

	const list = providers.length > 0 ? providers : FALLBACK_PROVIDERS;
	const selected = list.find( ( p ) => p.id === ai.provider ) || null;
	const keyLocked = locked.includes( 'ai.api_key' );
	const options = [
		{ label: __( 'None (AI off)', 'flux-importer' ), value: '' },
		...list.map( ( p ) => ( { label: p.label, value: p.id } ) ),
	];

	let modelHelp = __( 'Choose a provider first.', 'flux-importer' );
	if ( selected ) {
		modelHelp = sprintf(
			/* translators: %s: the provider's default model id. */
			__( 'Leave empty to use %s.', 'flux-importer' ),
			selected.default_model
		);
	}

	const runTest = () => {
		const payload = { provider: ai.provider || '', model: ai.model || '' };
		if ( 'string' === typeof ai.api_key && '' !== ai.api_key ) {
			payload.api_key = ai.api_key;
		}
		connection.test( payload );
	};

	return (
		<Panel>
			<PanelBody title={ __( 'Provider', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'When you use AI features, sample records from your source are sent to the provider you choose.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<SelectControl
						label={ __( 'Provider', 'flux-importer' ) }
						value={ ai.provider || '' }
						options={ options }
						onChange={ ( value ) => onChange( 'ai', 'provider', value ) }
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.provider' ] } />
				<SecretField
					label={ __( 'API key', 'flux-importer' ) }
					value={ ai.api_key }
					isSet={ Boolean( secrets[ 'ai.api_key' ] ) }
					disabled={ keyLocked }
					lockedHelp={ __( 'Defined in wp-config.php.', 'flux-importer' ) }
					savedText={ __( 'An API key is saved.', 'flux-importer' ) }
					noneText={ __( 'No API key saved.', 'flux-importer' ) }
					pendingClearText={ __(
						'The saved API key will be removed when you save.',
						'flux-importer'
					) }
					clearLabel={ __( 'Clear saved API key', 'flux-importer' ) }
					placeholder={ __(
						'Enter a new key to replace the saved one',
						'flux-importer'
					) }
					onChange={ ( value ) => onChange( 'ai', 'api_key', value ) }
				/>
				<FieldError code={ fieldErrors[ 'ai.api_key' ] } />
				<PanelRow>
					<TextControl
						label={ __( 'Model', 'flux-importer' ) }
						value={ ai.model || '' }
						list={ datalistId }
						help={ modelHelp }
						onChange={ ( value ) => onChange( 'ai', 'model', value ) }
					/>
					<datalist id={ datalistId }>
						{ ( selected?.models || [] ).map( ( id ) => (
							<option key={ id } value={ id } />
						) ) }
					</datalist>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.model' ] } />
				<PanelRow>
					<Button
						variant="secondary"
						isBusy={ connection.isTesting }
						disabled={ ! ai.provider || connection.isTesting }
						onClick={ runTest }
					>
						{ __( 'Test connection', 'flux-importer' ) }
					</Button>
				</PanelRow>
				{ connection.result && (
					<Notice
						status={ connection.result.model_listed ? 'success' : 'warning' }
						onDismiss={ connection.reset }
					>
						{ sprintf(
							/* translators: %d: number of models the provider reports. */
							__( 'Connected. %d models available.', 'flux-importer' ),
							connection.result.models_count
						) }
						{ ! connection.result.model_listed &&
							' ' +
								sprintf(
									/* translators: %s: model id. */
									__(
										'The model "%s" is not in the provider\'s list.',
										'flux-importer'
									),
									connection.result.model
								) }
					</Notice>
				) }
				{ connection.error && (
					<Notice status="error" onDismiss={ connection.reset }>
						{ connection.error.message ||
							__( 'Could not reach the provider.', 'flux-importer' ) }
					</Notice>
				) }
			</PanelBody>
			<PanelBody title={ __( 'Instructions', 'flux-importer' ) } initialOpen>
				<PanelRow>
					<TextareaControl
						label={ __( 'Instructions', 'flux-importer' ) }
						value={ ai.instructions || '' }
						rows={ 4 }
						help={ __(
							'Added to every prompt — for example which fields identify a record, or what never to map.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'ai', 'instructions', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'ai.instructions' ] } />
			</PanelBody>
		</Panel>
	);
}
```

If `TextControl` does not forward `list` to its input in this components version, render a plain `<input list=…>` inside a `BaseControl` instead and keep the label association.

- [ ] **Step 4: Page and copy**

`settings/SettingsPage.jsx`: `TABS` becomes General, AI (`{ name: 'ai', title: __( 'AI', 'flux-importer' ) }`), Advanced. Replace the ternary inside `TabPanel` with a function declared above `SettingsForm`:

```jsx
function renderTab( tab, tabProps ) {
	if ( 'ai' === tab.name ) {
		return <AiTab { ...tabProps } />;
	}
	if ( 'advanced' === tab.name ) {
		return <AdvancedTab { ...tabProps } />;
	}
	return <GeneralTab { ...tabProps } />;
}
```

with `tabProps = { draft, locked, secrets, fieldErrors, onChange: setField, onResetRequest: () => setConfirmingReset( true ), resetDisabled: busy }` built once in `SettingsForm` (`GeneralTab` ignores the extras). Import `AiTab`.

`ResetDialog.jsx` and `AdvancedTab.jsx`: change "saved Redis credentials are removed" to "saved credentials (the Redis password and the AI API key) are removed" in both strings.

`__tests__/SettingsPage.test.jsx`: add a test that the `AI` tab exists and, when clicked (inside `await act`), renders the `Provider` select; mock `useAiProviders`/`useTestAiConnection` at the top of that file the same way `AiTab.test.jsx` does.

- [ ] **Step 5: Lint, test, commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test` → green.

Commit message:

```
feat(settings): AI tab with provider, key, model, instructions and a test

Provider is a select with "None (AI off)"; the key reuses the secret
field with its own captions; the model is free text with the provider's
suggestions in a datalist and the default named in the help, because a
hard-coded list would go stale; instructions are multi-line. Test
connection sends the draft's provider and model and the key only when
one was typed, so the stored key is used otherwise, and reports the
model count, a warning for an unlisted model, or the provider's error.
The tab says out loud that sample records leave the site.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/settings assets/admin/js/__tests__
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 9: Step 5 — Suggest mappings

**Files:**
- Create: `create-import/components/SuggestMappingsButton.jsx`, `create-import/components/SuggestionSummary.jsx`
- Modify: `create-import/steps/MappingStep.jsx`
- Test: `__tests__/SuggestMappingsButton.test.jsx`, `__tests__/SuggestionSummary.test.jsx`, extend `__tests__/MappingStep.test.jsx`

**Interfaces:**
- `SuggestMappingsButton( { aiConfigured, isLoading, onClick } )` — button `Suggest mappings`; disabled with hint "Connect a provider under Settings → AI to get suggestions." (hint contains a link to `admin.php?page=flux-importer-settings`) when not configured.
- `SuggestionSummary( { result } )` — chip `High confidence` (≥ 0.75) / `Medium confidence` (≥ 0.4) / `Low confidence`, with the percentage; the reasoning line; "N suggestions were dropped because they named unknown fields." when `dropped.length > 0`; renders nothing for a null result.
- `MappingStep` reads `window.fluxImporterMain?.aiConfigured === true`; on click with existing rules opens `ConfirmDialog` (title "Replace the current mappings?", confirm label "Replace"); applies via `updateMapping( rulesToMapping( rules, reserved ) )`.

- [ ] **Step 1: Failing component tests**

`__tests__/SuggestMappingsButton.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { SuggestMappingsButton } from '../create-import/components/SuggestMappingsButton.jsx';

describe( 'SuggestMappingsButton', () => {
	it( 'is disabled with a hint when AI is off', () => {
		render( <SuggestMappingsButton aiConfigured={ false } isLoading={ false } onClick={ jest.fn() } /> );
		expect( screen.getByRole( 'button', { name: 'Suggest mappings' } ) ).toBeDisabled();
		expect( screen.getByText( /Connect a provider under Settings/ ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: /Settings/ } ) ).toHaveAttribute( 'href', expect.stringContaining( 'page=flux-importer-settings' ) );
	} );

	it( 'calls onClick when configured', () => {
		const onClick = jest.fn();
		render( <SuggestMappingsButton aiConfigured isLoading={ false } onClick={ onClick } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Suggest mappings' } ) );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByText( /Connect a provider/ ) ).not.toBeInTheDocument();
	} );

	it( 'is busy while loading', () => {
		render( <SuggestMappingsButton aiConfigured isLoading onClick={ jest.fn() } /> );
		expect( screen.getByRole( 'button', { name: /Suggesting/ } ) ).toBeDisabled();
	} );
} );
```

`__tests__/SuggestionSummary.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { SuggestionSummary } from '../create-import/components/SuggestionSummary.jsx';

describe( 'SuggestionSummary', () => {
	it( 'renders nothing without a result', () => {
		const { container } = render( <SuggestionSummary result={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows the chip, the reasoning and the dropped count', () => {
		render(
			<SuggestionSummary
				result={ { confidence: 0.82, reasoning: 'SKU identifies products.', dropped: [ {}, {} ], mappings: [] } }
			/>
		);
		expect( screen.getByText( 'High confidence (82%)' ) ).toBeInTheDocument();
		expect( screen.getByText( 'SKU identifies products.' ) ).toBeInTheDocument();
		expect( screen.getByText( /2 suggestions were dropped/ ) ).toBeInTheDocument();
	} );

	it( 'thresholds', () => {
		const { rerender } = render( <SuggestionSummary result={ { confidence: 0.5, reasoning: '', dropped: [] } } /> );
		expect( screen.getByText( 'Medium confidence (50%)' ) ).toBeInTheDocument();
		rerender( <SuggestionSummary result={ { confidence: 0.1, reasoning: '', dropped: [] } } /> );
		expect( screen.getByText( 'Low confidence (10%)' ) ).toBeInTheDocument();
		expect( screen.queryByText( /dropped/ ) ).not.toBeInTheDocument();
	} );
} );
```

Run → cannot find modules.

- [ ] **Step 2: Components**

`create-import/components/SuggestMappingsButton.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

const SETTINGS_URL = 'admin.php?page=flux-importer-settings';

/**
 * The "Suggest mappings" trigger, with the reason it is off when AI is not set up.
 *
 * @param {Object}   props              Props.
 * @param {boolean}  props.aiConfigured Whether a provider and key are configured.
 * @param {boolean}  props.isLoading    Whether a suggestion is being fetched.
 * @param {Function} props.onClick      Invoked when the user asks for a suggestion.
 */
export function SuggestMappingsButton( { aiConfigured, isLoading, onClick } ) {
	const disabled = ! aiConfigured || isLoading;
	return (
		<div className="mt-3 flex flex-wrap items-center gap-3">
			<button
				type="button"
				disabled={ disabled }
				onClick={ onClick }
				className="rounded border border-blue-600 px-3 py-2 text-sm text-blue-700 hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
			>
				{ isLoading
					? __( 'Suggesting…', 'flux-importer' )
					: __( 'Suggest mappings', 'flux-importer' ) }
			</button>
			{ ! aiConfigured && (
				<span className="text-sm text-gray-600">
					{ __( 'Connect a provider under', 'flux-importer' ) }{ ' ' }
					<a href={ SETTINGS_URL } className="underline">
						{ __( 'Settings → AI', 'flux-importer' ) }
					</a>{ ' ' }
					{ __( 'to get suggestions.', 'flux-importer' ) }
				</span>
			) }
		</div>
	);
}
```

`create-import/components/SuggestionSummary.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';

const HIGH = 0.75;
const MEDIUM = 0.4;

function chipFor( confidence ) {
	const percent = Math.round( confidence * 100 );
	if ( confidence >= HIGH ) {
		return {
			/* translators: %d: percentage. */
			text: sprintf( __( 'High confidence (%d%%)', 'flux-importer' ), percent ),
			className: 'bg-green-50 text-green-700',
		};
	}
	if ( confidence >= MEDIUM ) {
		return {
			/* translators: %d: percentage. */
			text: sprintf( __( 'Medium confidence (%d%%)', 'flux-importer' ), percent ),
			className: 'bg-yellow-50 text-yellow-700',
		};
	}
	return {
		/* translators: %d: percentage. */
		text: sprintf( __( 'Low confidence (%d%%)', 'flux-importer' ), percent ),
		className: 'bg-red-50 text-red-700',
	};
}

/**
 * What the last suggestion said about itself, shown under the rules it filled.
 *
 * @param {Object} props        Props.
 * @param {Object} props.result The suggest-mappings response, or null.
 */
export function SuggestionSummary( { result } ) {
	if ( ! result ) {
		return null;
	}
	const chip = chipFor( Number( result.confidence ) || 0 );
	const dropped = Array.isArray( result.dropped ) ? result.dropped.length : 0;
	return (
		<div className="mt-3 rounded border border-gray-200 bg-gray-50 p-3 text-sm">
			<span className={ `rounded px-2 py-0.5 font-medium ${ chip.className }` }>
				{ chip.text }
			</span>
			{ result.reasoning && (
				<p className="mt-2 text-gray-700">{ result.reasoning }</p>
			) }
			{ dropped > 0 && (
				<p className="mt-2 text-gray-600">
					{ sprintf(
						/* translators: %d: number of dropped suggestions. */
						__( '%d suggestions were dropped because they named unknown fields.', 'flux-importer' ),
						dropped
					) }
				</p>
			) }
		</div>
	);
}
```

- [ ] **Step 3: `MappingStep`**

Read `__tests__/MappingStep.test.jsx` first to see how it mocks `useSourceFields`, `useTransforms` and `useMappingPreview` — the new hook is mocked the same way, and `window.fluxImporterMain = { aiConfigured: true }` is set in `beforeEach` where needed.

Changes to `create-import/steps/MappingStep.jsx`:
- Imports: `useState` from `@wordpress/element`; `SuggestMappingsButton`, `SuggestionSummary`, `ConfirmDialog` (from `../../shared/ConfirmDialog.jsx`), `useSuggestMappings` (from `../../shared/useSuggestMappings.js`).
- After the hooks: `const suggestion = useSuggestMappings(); const [ confirmingReplace, setConfirmingReplace ] = useState( false ); const aiConfigured = true === window.fluxImporterMain?.aiConfigured;`
- Add:

```js
	const applySuggestion = ( result ) => {
		if ( ! result ) {
			return;
		}
		const nextRules = ( result.mappings || [] ).map( ( m, index ) => ( {
			id: `ai-${ index }`,
			source: m.source,
			destination: m.destination,
			transform: m.transform || '',
		} ) );
		const nextReserved = { ...reserved };
		if ( result.title_source ) {
			nextReserved.title_source = result.title_source;
		}
		if ( result.content_template ) {
			nextReserved.content_template = result.content_template;
		}
		if ( Array.isArray( result.unique_fields ) && result.unique_fields.length > 0 ) {
			nextReserved.unique_fields = result.unique_fields;
		}
		updateMapping( rulesToMapping( nextRules, nextReserved ) );
	};

	const runSuggestion = async () => {
		setConfirmingReplace( false );
		const result = await suggestion.suggest( {
			sample_records: sourceFields.records.slice( 0, 10 ),
			source_fields: sourceFields.fields,
			entity_type: entityType,
			post_type: postType || '',
			taxonomy: taxonomy || '',
		} );
		applySuggestion( result );
	};

	const handleSuggestClick = () => {
		if ( rules.length > 0 ) {
			setConfirmingReplace( true );
			return;
		}
		runSuggestion();
	};
```

  (`taxonomy` is now used, so remove its `eslint-disable` comment and the "Reserved for a future…" note.)
- Render, directly after `<MappingRulesEditor … />`:

```jsx
			<SuggestMappingsButton
				aiConfigured={ aiConfigured }
				isLoading={ suggestion.isLoading }
				onClick={ handleSuggestClick }
			/>
			{ suggestion.error && (
				<div
					role="alert"
					className="mt-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ suggestion.error.message ||
						__( 'Could not get a suggestion.', 'flux-importer' ) }
					{ 409 === suggestion.error.status && (
						<>
							{ ' ' }
							<a href="admin.php?page=flux-importer-settings" className="underline">
								{ __( 'Open Settings', 'flux-importer' ) }
							</a>
						</>
					) }
				</div>
			) }
			<SuggestionSummary result={ suggestion.result } />
			{ confirmingReplace && (
				<ConfirmDialog
					title={ __( 'Replace the current mappings?', 'flux-importer' ) }
					body={ __(
						'The suggestion replaces every mapping rule, the title source and the unique fields on this step.',
						'flux-importer'
					) }
					confirmLabel={ __( 'Replace', 'flux-importer' ) }
					onConfirm={ runSuggestion }
					onCancel={ () => setConfirmingReplace( false ) }
				/>
			) }
```

- [ ] **Step 4: `MappingStep` tests**

Append to `__tests__/MappingStep.test.jsx` (mocking `../shared/useSuggestMappings.js` like the other hooks; `useSourceFields` mock must now return `records`):
- "the suggest button is disabled with the Settings hint when AI is off" (`window.fluxImporterMain = { aiConfigured: false }`).
- "a suggestion fills an empty step": configured; `suggest` resolves `{ title_source: 'name', content_template: '', mappings: [ { source: 'sku', destination: 'meta_sku', transform: '' } ], unique_fields: [ 'sku' ], confidence: 0.9, reasoning: 'r', dropped: [] }`; click → `updateMapping` called with `{ title_source: 'name', unique_fields: [ 'sku' ], sku: { field: 'meta_sku' } }` and `suggest` called with `sample_records`, `source_fields`, `entity_type`, `post_type`, `taxonomy`.
- "asks before replacing existing rules": mapping has a rule; click → dialog "Replace the current mappings?"; Cancel → `suggest` not called; click again, Replace → called.
- "a 409 shows the message and a link to Settings": hook returns `error: { status: 409, message: 'Connect an AI provider under Settings → AI first.' }` → alert with the link.
- "the summary renders the confidence chip" with `result` on the hook.

- [ ] **Step 5: Lint, test, build, commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test && npm run build` → green; `build/create-import.js` rebuilt.

Commit message:

```
feat(wizard): Suggest mappings on Step 5

A button beside "Add mapping" sends the sample records and source paths
the step already has and applies the answer through the existing rule
conversion, so the preview, pickers and save see an ordinary mapping.
When AI is off the button is disabled and says where to turn it on;
when rules exist it asks before replacing them. A summary under the
rules shows the confidence, the model's one-line reasoning and how
many suggestions the server refused for naming unknown fields.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/create-import assets/admin/js/__tests__
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 10: Browser walk steps

**Files:**
- Modify: `tests/e2e/run.mjs`, `.claude/skills/importer-e2e/SKILL.md`

The walk never uses a real key. Read `tests/e2e/run.mjs` in full first; every locator is scoped (`wiz()`, `settingsApp()`), and the Modal portals outside the app root.

- [ ] **Step 1: AI off before the post walk**

Directly after the `main-page-renders` step insert:

```js
// AI must be off for the post walk: the site may carry a real key from the
// predecessor plugin, and this walk never makes a live provider call.
await step( page, 'settings-ai-off', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, { waitUntil: 'networkidle' } );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
	await page.waitForTimeout( 800 );
	await settingsApp().getByLabel( 'Provider' ).selectOption( '' );
	await page.waitForTimeout( 500 );
	const save = settingsApp().getByRole( 'button', { name: 'Save settings' } );
	if ( await save.isEnabled() ) {
		await save.click();
		await page.waitForTimeout( 2500 );
		const t = await settingsApp().innerText();
		if ( ! /Settings saved/.test( t ) ) {
			throw new Error( 'no success notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
		}
	}
	await shot( page, 'settings-ai-off' );
	return 'provider set to None';
} );
```

(`settingsApp` is declared with the other locators; move its declaration up if it sits below this point.)

- [ ] **Step 2: Step 5 shows the disabled button in the post walk**

In the `step5-mapping` step, after the `Title source` selection and its wait, add:

```js
	const suggest = wiz().getByRole( 'button', { name: 'Suggest mappings' } );
	if ( await suggest.isEnabled() ) {
		throw new Error( 'Suggest mappings is enabled although AI is off' );
	}
	if ( ! /Connect a provider under/.test( await wiz().innerText() ) ) {
		throw new Error( 'no hint about connecting a provider' );
	}
```

- [ ] **Step 3: Bad key before the term walk**

Directly after the `settings-persist-after-reload` step insert:

```js
await step( page, 'settings-ai-bad-key', async () => {
	await settingsApp().getByRole( 'tab', { name: 'AI' } ).click();
	await page.waitForTimeout( 800 );
	await settingsApp().getByLabel( 'Provider' ).selectOption( 'anthropic' );
	await settingsApp().getByLabel( 'API key' ).fill( 'sk-ant-e2e-invalid-key' );
	await page.waitForTimeout( 500 );
	await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForTimeout( 2500 );
	let t = await settingsApp().innerText();
	if ( ! /Settings saved/.test( t ) || ! /An API key is saved/.test( t ) ) {
		throw new Error( 'AI settings did not save: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	await settingsApp().getByRole( 'button', { name: 'Test connection' } ).click();
	for ( let i = 0; i < 30; i++ ) {
		t = await settingsApp().innerText();
		if ( /answered|Could not reach|Connected/.test( t ) ) break;
		await page.waitForTimeout( 1000 );
	}
	await shot( page, 'settings-ai-test-connection' );
	if ( /Connected\./.test( t ) ) {
		throw new Error( 'an invalid key was accepted' );
	}
	if ( ! /answered|Could not reach/.test( t ) ) {
		throw new Error( 'no outcome from Test connection: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	if ( /sk-ant-e2e-invalid-key/.test( t ) ) {
		throw new Error( 'the key appeared in the error message' );
	}
	return 'invalid key rejected without leaking it';
} );
```

- [ ] **Step 4: Step 5 in the term walk clicks the button**

In `term-mapping-unmapped-unique-field`, after the `Title source` selection and its wait, before the unique-field checkbox, add:

```js
	// AI is configured with a key the provider will reject: the plumbing must show
	// the provider's answer inline and leave the step usable.
	await wiz().getByRole( 'button', { name: 'Suggest mappings' } ).click();
	for ( let i = 0; i < 30; i++ ) {
		if ( ( await wiz().locator( '[role="alert"]' ).count() ) > 0 ) break;
		await page.waitForTimeout( 1000 );
	}
	await shot( page, 'term-mapping-suggest-rejected' );
	const alertText = await wiz().locator( '[role="alert"]' ).first().innerText();
	if ( ! /answered|Could not reach/.test( alertText ) ) {
		throw new Error( 'no provider error shown: ' + alertText.slice( 0, 200 ) );
	}
	if ( /sk-ant-e2e-invalid-key/.test( alertText ) ) {
		throw new Error( 'the key appeared in the error' );
	}
```

- [ ] **Step 5: Skill doc**

In `.claude/skills/importer-e2e/SKILL.md`, in the Teardown section's explanatory prose about the settings option, add one sentence: "The walk also writes `ai.provider` and `ai.api_key` (a deliberately invalid key); the snapshot restore puts the predecessor plugin's real values back." Also add, under Environment, a line: "The AI steps make one real HTTPS request to the provider's `/models` endpoint with an invalid key and expect a rejection; with no outbound network they expect a 'Could not reach' error instead, never a success."

- [ ] **Step 6: Parse check and commit**

Run: `node --check tests/e2e/run.mjs` → nothing.

Commit message:

```
test(e2e): AI settings and Suggest mappings without a live call

Sets the provider to None before the post walk, since the site may
carry a real key from the predecessor plugin, and asserts Step 5's
button is disabled with the Settings hint. Before the term walk it
saves Anthropic with a deliberately invalid key, proves Test connection
reports the provider's rejection without leaking the key, and proves
Step 5's button surfaces the same rejection inline and leaves the step
usable. No suggestion is ever applied from a live provider here.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add tests/e2e/run.mjs .claude/skills/importer-e2e/SKILL.md
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with|claude-session"
```

---

### Task 11: Browser walk, review, PR (controller)

- [ ] `npm run build`; stage the site per the skill (snapshot the option, symlink, swap plugins, `e2ebot`); run the walk; expect every step PASS, the AI steps included; failed `wp-json` requests are the deliberate 422, the stale-id 404, and now two 502s (`settings/ai/test` and `ai/suggest-mappings` with the invalid key).
- [ ] Whole-branch adversarial review, one fix wave, one re-review; re-run the walk if JS changed; teardown with the option restore; PR with `--body-file` written by the Write tool, no attribution footer.
