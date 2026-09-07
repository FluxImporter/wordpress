# Slice O — Settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Settings page reached from the plugin menu, backed by one REST endpoint and one option, exposing chunk size, the reconciliation switch and the Redis connection — the only knobs with a consumer in the code today.

**Architecture:** `SettingsSchema` declares every field once; `SettingsStore` merges defaults ← stored ← wp-config constants and offers typed getters; `SettingsValidator` turns a PATCH document into a dotted-key error map or typed values; `SettingsEndpoint` exposes `GET settings`, `PATCH settings`, `POST settings/reset`. `PrepareImportEndpoint` and `ChunkQueueFactory` read the store. A new `settings` webpack entry renders the page from native `@wordpress/components`; the enqueuer treats it as a native entry and does not load the Tailwind stylesheet.

**Tech Stack:** PHP 8.1, PHPUnit 10 (random order), PHPStan level 8, Itineris PHPCS; `@wordpress/scripts` 27, Jest + Testing Library, `@wordpress/components` 27.6 (devDependency, already committed).

**Spec:** `docs/superpowers/specs/2026-09-07-slice-o-settings-design.md` — read it first; the plan argues from it.

## Global Constraints

- **Branch:** `slice-o-settings`, already checked out. Never commit to `main`.
- **No AI attribution.** No `Co-Authored-By`, no "Generated with Claude Code", in commits or PR bodies. Verify after every commit: `git log -1 --format=%B | grep -ciE "co-authored|generated with"` → `0`.
- **Commit messages go through the Write tool.** This environment injects `cat -n` line-number prefixes into anything that reaches a file through a shell redirect or heredoc. Write `/tmp/flux-commit-msg.txt` with the Write tool, check `grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt` → `0`, then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`. Never `git commit -m` with a multi-line message, never a heredoc.
- **Node:** `source ~/.nvm/nvm.sh && nvm use 20` before every `npm`/`npx` command (system Node is 16 and fails the engine check).
- **PHP style:** `declare(strict_types=1)`, `final class`, Yoda conditions (`'x' === $value`), 4-space indent, 120-char lines, promoted `readonly` constructor properties, PHPDoc array shapes for every array parameter and return, trailing commas in multi-line calls. Run `composer style:fix && composer style:check && composer phpstan && composer test` before each commit.
- **JS style:** tabs, spaces inside parens and braces (`fn( a )`, `{ a }`), single quotes, named exports, JSDoc on every component and hook with aligned `@param` names, every user-facing string in `__( '…', 'flux-importer' )`, no `console.*`, no nested ternaries, no `__experimental*` imports. Run `npx wp-scripts lint-js assets/admin/js --fix && npm test` before each commit.
- **Native components under Jest:** wrap a render that contains `TabPanel` in `await act( async () => { render( … ); } )` and wrap tab clicks the same way — Ariakit updates tab state asynchronously and `@wordpress/jest-console` fails a test on the `act()` warning. An open `Modal` sets `aria-hidden` on its siblings, so role queries outside the dialog fail while it is open: query inside `screen.getByRole( 'dialog' )`. Verified on this repo before the plan was written; no polyfills are needed.
- **Tests must go red first.** Every step that adds a test runs it and records the failure before the implementation step.

---

## File structure

**PHP — new**
- `src/Settings/SettingsSchema.php` — field definitions, defaults, `parts()`.
- `src/Settings/SettingsStore.php` — `all()`, `update()`, `reset()`, `locked()`, `secretsSet()`, typed getters.
- `src/Settings/SettingsValidator.php` — `validate()`, `coerce()`.
- `src/Api/Endpoints/SettingsEndpoint.php` — three routes.
- `src/Admin/SettingsPageController.php` — mount point.

**PHP — modified**
- `src/Api/Endpoints/PrepareImportEndpoint.php` — ninth ctor param; chunk size; reconciliation gate.
- `src/Queue/ChunkQueueFactory.php` — store instead of `envHost`; port and `auth()`.
- `src/Admin/MenuRegistrar.php` — fifth ctor param; `flux-importer-settings` after Run Import.
- `src/Admin/AssetEnqueuer.php` — native-entry branch.
- `src/Plugin.php` — container entries, endpoint list, ctor args.
- `tests/wp-classes.php` — `WP_REST_Request::get_json_params()` stub.

**JS — new, under `assets/admin/js/settings/`**
- `buildPatch.js`, `errorMessages.js`, `hooks/useSettings.js`, `components/FieldError.jsx`, `components/GeneralTab.jsx`, `components/AdvancedTab.jsx`, `components/SecretField.jsx`, `components/ResetDialog.jsx`, `SettingsPage.jsx`, `index.js`.
- `assets/admin/css/settings.css`.

**Build / e2e**
- `webpack.config.js` — `settings` entry.
- `tests/e2e/run.mjs` — settings steps; `.claude/skills/importer-e2e/SKILL.md` — teardown line.

---

### Task 1: `SettingsSchema` and `SettingsStore`

**Files:**
- Create: `src/Settings/SettingsSchema.php`
- Create: `src/Settings/SettingsStore.php`
- Test: `tests/Unit/Settings/SettingsSchemaTest.php`
- Test: `tests/Unit/Settings/SettingsStoreTest.php`

**Interfaces:**
- Consumes: `FluxImporter\Importer\ChunkedProcessor::DEFAULT_CHUNK_SIZE` (int, 50); the `get_option` / `update_option` / `delete_option` stubs backed by `$GLOBALS['wp_test_options']`.
- Produces:
  - `SettingsSchema::OPTION_NAME = 'flux_importer_settings'`
  - `SettingsSchema::fields(): array<string, array<string, mixed>>` keyed by dotted key
  - `SettingsSchema::has(string $key): bool`, `field(string $key): array`, `defaults(): array`, `secretKeys(): list<string>`
  - `SettingsSchema::parts(string $key): array{0: string, 1: string}` (static)
  - `new SettingsStore(SettingsSchema $schema, ?array $definedConstants = null)`
  - `SettingsStore::all(): array<string, array<string, mixed>>`, `update(array $values): void`, `reset(): void`, `locked(): list<string>`, `secretsSet(): array<string, bool>`, `chunkSize(): int`, `reconciliationEnabled(): bool`, `redis(): array{host: string, port: int, password: string}`

- [ ] **Step 1: Write the failing schema test**

`tests/Unit/Settings/SettingsSchemaTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Settings\SettingsSchema;
use PHPUnit\Framework\TestCase;

final class SettingsSchemaTest extends TestCase
{
    public function test_defaults_match_the_design(): void
    {
        self::assertSame([
            'general'        => ['chunk_size' => 50],
            'reconciliation' => ['enabled' => true],
            'queue'          => ['redis_host' => '', 'redis_port' => 6379, 'redis_password' => ''],
        ], (new SettingsSchema())->defaults());
    }

    public function test_chunk_size_default_is_the_processor_default(): void
    {
        $field = (new SettingsSchema())->field('general.chunk_size');

        self::assertSame(ChunkedProcessor::DEFAULT_CHUNK_SIZE, $field['default']);
    }

    public function test_has_and_field(): void
    {
        $schema = new SettingsSchema();

        self::assertTrue($schema->has('queue.redis_port'));
        self::assertFalse($schema->has('queue.nope'));
        self::assertFalse($schema->has('general'));
        self::assertSame([], $schema->field('queue.nope'));
    }

    public function test_ranges_and_lengths(): void
    {
        $schema = new SettingsSchema();

        self::assertSame(1, $schema->field('general.chunk_size')['min']);
        self::assertSame(1000, $schema->field('general.chunk_size')['max']);
        self::assertSame(1, $schema->field('queue.redis_port')['min']);
        self::assertSame(65535, $schema->field('queue.redis_port')['max']);
        self::assertSame(255, $schema->field('queue.redis_host')['max_length']);
    }

    public function test_only_the_redis_password_is_secret(): void
    {
        self::assertSame(['queue.redis_password'], (new SettingsSchema())->secretKeys());
    }

    public function test_redis_fields_name_their_constants(): void
    {
        $schema = new SettingsSchema();

        self::assertSame('FLUXIMPORTER_REDIS_HOST', $schema->field('queue.redis_host')['constant']);
        self::assertSame('FLUXIMPORTER_REDIS_PORT', $schema->field('queue.redis_port')['constant']);
        self::assertSame('FLUXIMPORTER_REDIS_PASSWORD', $schema->field('queue.redis_password')['constant']);
        self::assertArrayNotHasKey('constant', $schema->field('general.chunk_size'));
    }

    public function test_parts_splits_on_the_first_dot(): void
    {
        self::assertSame(['queue', 'redis_host'], SettingsSchema::parts('queue.redis_host'));
        self::assertSame(['general', ''], SettingsSchema::parts('general'));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `composer test -- --filter SettingsSchemaTest`
Expected: error — `Class "FluxImporter\Settings\SettingsSchema" not found`.

- [ ] **Step 3: Write `SettingsSchema`**

`src/Settings/SettingsSchema.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

use FluxImporter\Importer\ChunkedProcessor;

/**
 * The single source of truth for plugin settings: every field's key, type,
 * default, range, secret flag and the wp-config constant that can lock it.
 *
 * Keys are dotted "section.name" paths; the option stores them nested by section.
 */
final class SettingsSchema
{
    public const OPTION_NAME = 'flux_importer_settings';

    /**
     * @var array<string, array<string, mixed>>
     */
    private const FIELDS = [
        'general.chunk_size' => [
            'type'    => 'int',
            'default' => ChunkedProcessor::DEFAULT_CHUNK_SIZE,
            'min'     => 1,
            'max'     => 1000,
        ],
        'reconciliation.enabled' => [
            'type'    => 'bool',
            'default' => true,
        ],
        'queue.redis_host' => [
            'type'       => 'string',
            'default'    => '',
            'max_length' => 255,
            'constant'   => 'FLUXIMPORTER_REDIS_HOST',
        ],
        'queue.redis_port' => [
            'type'     => 'int',
            'default'  => 6379,
            'min'      => 1,
            'max'      => 65535,
            'constant' => 'FLUXIMPORTER_REDIS_PORT',
        ],
        'queue.redis_password' => [
            'type'     => 'string',
            'default'  => '',
            'secret'   => true,
            'constant' => 'FLUXIMPORTER_REDIS_PASSWORD',
        ],
    ];

    /**
     * @return array<string, array<string, mixed>> Field definitions keyed by dotted key.
     */
    public function fields(): array
    {
        return self::FIELDS;
    }

    public function has(string $key): bool
    {
        return isset(self::FIELDS[$key]);
    }

    /**
     * @return array<string, mixed> The field definition, or an empty array for an unknown key.
     */
    public function field(string $key): array
    {
        return self::FIELDS[$key] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>> Defaults nested by section.
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach (self::FIELDS as $key => $field) {
            [$section, $name] = self::parts($key);
            $defaults[$section][$name] = $field['default'];
        }
        return $defaults;
    }

    /**
     * @return list<string> Dotted keys of fields whose value must never leave the server.
     */
    public function secretKeys(): array
    {
        $keys = [];
        foreach (self::FIELDS as $key => $field) {
            if (true === ($field['secret'] ?? false)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Splits "section.name" into its two parts.
     *
     * @return array{0: string, 1: string}
     */
    public static function parts(string $key): array
    {
        $dot = strpos($key, '.');
        if (false === $dot) {
            return [$key, ''];
        }
        return [substr($key, 0, $dot), substr($key, $dot + 1)];
    }
}
```

- [ ] **Step 4: Run the schema test to verify it passes**

Run: `composer test -- --filter SettingsSchemaTest`
Expected: 7 tests pass.

- [ ] **Step 5: Write the failing store test**

`tests/Unit/Settings/SettingsStoreTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class SettingsStoreTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function store(?array $constants = null): SettingsStore
    {
        return new SettingsStore(new SettingsSchema(), $constants);
    }

    public function test_all_returns_defaults_when_nothing_is_stored(): void
    {
        self::assertSame((new SettingsSchema())->defaults(), $this->store()->all());
    }

    public function test_a_missing_key_reads_as_its_default(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $all = $this->store()->all();

        self::assertSame(10, $all['general']['chunk_size']);
        self::assertTrue($all['reconciliation']['enabled']);
        self::assertSame(6379, $all['queue']['redis_port']);
    }

    public function test_update_merges_and_preserves_unknown_sections(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'ai'      => ['provider' => 'openai'],
        ];

        $this->store()->update(['queue' => ['redis_host' => 'redis.local']]);

        self::assertSame([
            'general' => ['chunk_size' => 10],
            'ai'      => ['provider' => 'openai'],
            'queue'   => ['redis_host' => 'redis.local'],
        ], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_update_overwrites_a_stored_key(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $this->store()->update(['general' => ['chunk_size' => 20]]);

        self::assertSame(['general' => ['chunk_size' => 20]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_reset_deletes_the_option(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 10]];

        $this->store()->reset();

        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
        self::assertSame(50, $this->store()->chunkSize());
    }

    public function test_a_section_that_is_not_an_array_is_ignored(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => 'oops'];

        self::assertSame(50, $this->store()->chunkSize());
    }

    public function test_an_option_that_is_not_an_array_is_ignored(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = 'oops';

        self::assertSame((new SettingsSchema())->defaults(), $this->store()->all());
    }

    public function test_a_defined_constant_wins_and_is_reported_locked(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_host' => 'stored.local']];
        $store = $this->store(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']);

        self::assertSame('wpconfig.local', $store->all()['queue']['redis_host']);
        self::assertSame(['queue.redis_host'], $store->locked());
        self::assertSame('wpconfig.local', $store->redis()['host']);
    }

    public function test_nothing_is_locked_without_constants(): void
    {
        self::assertSame([], $this->store()->locked());
    }

    public function test_secrets_set_reflects_stored_and_constant_values(): void
    {
        self::assertSame(['queue.redis_password' => false], $this->store()->secretsSet());

        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_password' => 'hunter2']];
        self::assertSame(['queue.redis_password' => true], $this->store()->secretsSet());

        $GLOBALS['wp_test_options'] = [];
        self::assertSame(
            ['queue.redis_password' => true],
            $this->store(['FLUXIMPORTER_REDIS_PASSWORD' => 'from-config'])->secretsSet(),
        );
    }

    public function test_typed_getters(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general'        => ['chunk_size' => 2],
            'reconciliation' => ['enabled' => false],
            'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ];
        $store = $this->store();

        self::assertSame(2, $store->chunkSize());
        self::assertFalse($store->reconciliationEnabled());
        self::assertSame(['host' => 'redis.local', 'port' => 6380, 'password' => 'pw'], $store->redis());
    }

    public function test_chunk_size_never_drops_below_one(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 0]];

        self::assertSame(1, $this->store()->chunkSize());
    }

    public function test_redis_port_constant_is_cast_to_int(): void
    {
        self::assertSame(6380, $this->store(['FLUXIMPORTER_REDIS_PORT' => '6380'])->redis()['port']);
    }
}
```

- [ ] **Step 6: Run it to verify it fails**

Run: `composer test -- --filter SettingsStoreTest`
Expected: error — `Class "FluxImporter\Settings\SettingsStore" not found`.

- [ ] **Step 7: Write `SettingsStore`**

`src/Settings/SettingsStore.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

/**
 * Reads and writes the settings option, applying defaults and wp-config constants.
 *
 * Effective values are defaults, then whatever is stored, then any defined constant,
 * so a consumer never sees a missing key and a constant always wins. Writes merge
 * into the stored array, so sections this class does not declare survive a save.
 */
final class SettingsStore
{
    /**
     * @param SettingsSchema            $schema           Field definitions.
     * @param array<string, mixed>|null $definedConstants Test seam: constant name => value to treat as
     *                                                    defined. Null reads the real constants.
     */
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly ?array $definedConstants = null
    ) {
    }

    /**
     * @return array<string, array<string, mixed>> Effective values nested by section.
     */
    public function all(): array
    {
        /** @var array<string, array<string, mixed>> $values */
        $values = array_replace_recursive($this->schema->defaults(), $this->stored());
        foreach ($this->schema->fields() as $key => $field) {
            $constant = $this->constantValue($field);
            if (null === $constant) {
                continue;
            }
            [$section, $name] = SettingsSchema::parts($key);
            $values[$section][$name] = $constant;
        }
        return $values;
    }

    /**
     * @param array<string, array<string, mixed>> $values Validated, coerced values nested by section.
     */
    public function update(array $values): void
    {
        update_option(SettingsSchema::OPTION_NAME, array_replace_recursive($this->stored(), $values));
    }

    public function reset(): void
    {
        delete_option(SettingsSchema::OPTION_NAME);
    }

    /**
     * @return list<string> Dotted keys whose wp-config constant is defined.
     */
    public function locked(): array
    {
        $locked = [];
        foreach ($this->schema->fields() as $key => $field) {
            if (null !== $this->constantValue($field)) {
                $locked[] = $key;
            }
        }
        return $locked;
    }

    /**
     * @return array<string, bool> Secret dotted key => whether a non-empty value is in effect.
     */
    public function secretsSet(): array
    {
        $all = $this->all();
        $set = [];
        foreach ($this->schema->secretKeys() as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            $set[$key] = '' !== (string) ($all[$section][$name] ?? '');
        }
        return $set;
    }

    public function chunkSize(): int
    {
        return max(1, (int) ($this->all()['general']['chunk_size'] ?? 1));
    }

    public function reconciliationEnabled(): bool
    {
        return (bool) ($this->all()['reconciliation']['enabled'] ?? true);
    }

    /**
     * @return array{host: string, port: int, password: string}
     */
    public function redis(): array
    {
        $queue = $this->all()['queue'] ?? [];
        return [
            'host'     => (string) ($queue['redis_host'] ?? ''),
            'port'     => (int) ($queue['redis_port'] ?? 6379),
            'password' => (string) ($queue['redis_password'] ?? ''),
        ];
    }

    /**
     * @return array<string, array<string, mixed>> Stored sections; anything that is not an array is dropped.
     */
    private function stored(): array
    {
        $raw = get_option(SettingsSchema::OPTION_NAME, []);
        if (! is_array($raw)) {
            return [];
        }
        $sections = [];
        foreach ($raw as $section => $fields) {
            if (is_array($fields)) {
                $sections[(string) $section] = $fields;
            }
        }
        return $sections;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function constantValue(array $field): mixed
    {
        $name = $field['constant'] ?? null;
        if (! is_string($name)) {
            return null;
        }
        if (null !== $this->definedConstants) {
            return array_key_exists($name, $this->definedConstants) ? $this->definedConstants[$name] : null;
        }
        return defined($name) ? constant($name) : null;
    }
}
```

- [ ] **Step 8: Run both tests, then the full gates**

Run: `composer test -- --filter 'SettingsSchemaTest|SettingsStoreTest'`
Expected: 21 tests pass.

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green. If PHPStan complains about `$values[$section][$name] = $constant` widening the array type, keep the `/** @var */` on `$values` — it is there for that.

- [ ] **Step 9: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): schema and store for the plugin settings option

SettingsSchema declares each field once: dotted key, type, default,
range, secret flag and the wp-config constant that locks it. The chunk
size default is ChunkedProcessor::DEFAULT_CHUNK_SIZE rather than a
second copy of the number.

SettingsStore merges defaults, the stored option and defined constants
in that order, so a consumer never sees a missing key and a constant
always wins. Writes merge into what is stored so sections this slice
does not declare survive a save. Typed getters are what consumers call;
none of them depends on the option layout.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Settings tests/Unit/Settings
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 2: `SettingsValidator`

**Files:**
- Create: `src/Settings/SettingsValidator.php`
- Test: `tests/Unit/Settings/SettingsValidatorTest.php`

**Interfaces:**
- Consumes: `SettingsSchema::has()`, `field()`; `SettingsStore::locked()`; the `sanitize_text_field` stub (`trim(strip_tags($str))`).
- Produces:
  - `new SettingsValidator(SettingsSchema $schema, SettingsStore $store)`
  - `validate(array $patch): array<string, string>` — dotted key => one of `unknown`, `locked`, `invalid`, `range`; empty when valid
  - `coerce(array $patch): array<string, array<string, mixed>>` — typed values, known keys only
  - Constants `ERROR_UNKNOWN`, `ERROR_LOCKED`, `ERROR_INVALID`, `ERROR_RANGE`

- [ ] **Step 1: Write the failing test**

`tests/Unit/Settings/SettingsValidatorTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Settings;

use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use PHPUnit\Framework\TestCase;

final class SettingsValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function validator(?array $constants = null): SettingsValidator
    {
        $schema = new SettingsSchema();
        return new SettingsValidator($schema, new SettingsStore($schema, $constants));
    }

    public function test_a_valid_patch_has_no_errors(): void
    {
        self::assertSame([], $this->validator()->validate([
            'general'        => ['chunk_size' => 25],
            'reconciliation' => ['enabled' => false],
            'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ]));
    }

    public function test_an_empty_patch_is_valid(): void
    {
        self::assertSame([], $this->validator()->validate([]));
    }

    public function test_unknown_key_and_unknown_section(): void
    {
        self::assertSame(
            ['general.nope' => 'unknown', 'ai.provider' => 'unknown'],
            $this->validator()->validate(['general' => ['nope' => 1], 'ai' => ['provider' => 'x']]),
        );
    }

    public function test_a_section_that_is_not_an_array_is_invalid(): void
    {
        self::assertSame(['general' => 'invalid'], $this->validator()->validate(['general' => 5]));
    }

    public function test_a_locked_key_is_refused(): void
    {
        $validator = $this->validator(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']);

        self::assertSame(
            ['queue.redis_host' => 'locked'],
            $validator->validate(['queue' => ['redis_host' => 'other', 'redis_port' => 6379]]),
        );
    }

    public function test_int_accepts_digit_strings_and_rejects_the_rest(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate(['general' => ['chunk_size' => '25']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '2.5']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '-5']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => 2.5]]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => '']]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => null]]));
        self::assertSame(['general.chunk_size' => 'invalid'], $validator->validate(['general' => ['chunk_size' => true]]));
    }

    public function test_int_range(): void
    {
        $validator = $this->validator();

        self::assertSame(['general.chunk_size' => 'range'], $validator->validate(['general' => ['chunk_size' => 0]]));
        self::assertSame(['general.chunk_size' => 'range'], $validator->validate(['general' => ['chunk_size' => 1001]]));
        self::assertSame(['queue.redis_port' => 'range'], $validator->validate(['queue' => ['redis_port' => 70000]]));
        self::assertSame([], $validator->validate(['general' => ['chunk_size' => 1000]]));
        self::assertSame([], $validator->validate(['general' => ['chunk_size' => '1']]));
    }

    public function test_bool_must_be_a_real_bool(): void
    {
        $validator = $this->validator();

        self::assertSame(['reconciliation.enabled' => 'invalid'], $validator->validate(['reconciliation' => ['enabled' => 'true']]));
        self::assertSame(['reconciliation.enabled' => 'invalid'], $validator->validate(['reconciliation' => ['enabled' => 1]]));
        self::assertSame([], $validator->validate(['reconciliation' => ['enabled' => true]]));
        self::assertSame([], $validator->validate(['reconciliation' => ['enabled' => false]]));
    }

    public function test_string_type_and_length(): void
    {
        $validator = $this->validator();

        self::assertSame(['queue.redis_host' => 'invalid'], $validator->validate(['queue' => ['redis_host' => 123]]));
        self::assertSame(['queue.redis_host' => 'range'], $validator->validate(['queue' => ['redis_host' => str_repeat('h', 256)]]));
        self::assertSame([], $validator->validate(['queue' => ['redis_host' => str_repeat('h', 255)]]));
        self::assertSame([], $validator->validate(['queue' => ['redis_host' => '']]));
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        self::assertSame(
            ['general.chunk_size' => 'range', 'queue.redis_port' => 'invalid', 'queue.nope' => 'unknown'],
            $this->validator()->validate([
                'general' => ['chunk_size' => 0],
                'queue'   => ['redis_port' => 'abc', 'nope' => 1],
            ]),
        );
    }

    public function test_coerce_casts_and_sanitises_but_leaves_secrets_alone(): void
    {
        self::assertSame(
            [
                'general'        => ['chunk_size' => 25],
                'reconciliation' => ['enabled' => true],
                'queue'          => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => ' <b>raw</b> '],
            ],
            $this->validator()->coerce([
                'general'        => ['chunk_size' => '25'],
                'reconciliation' => ['enabled' => true],
                'queue'          => [
                    'redis_host'     => ' <b>redis.local</b> ',
                    'redis_port'     => '6380',
                    'redis_password' => ' <b>raw</b> ',
                ],
            ]),
        );
    }

    public function test_coerce_drops_unknown_keys_and_non_array_sections(): void
    {
        self::assertSame(
            ['general' => ['chunk_size' => 2]],
            $this->validator()->coerce(['general' => ['chunk_size' => 2, 'nope' => 1], 'ai' => 'x']),
        );
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `composer test -- --filter SettingsValidatorTest`
Expected: error — `Class "FluxImporter\Settings\SettingsValidator" not found`.

- [ ] **Step 3: Write `SettingsValidator`**

`src/Settings/SettingsValidator.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Settings;

/**
 * Checks a PATCH document against the schema and coerces it to typed values.
 *
 * validate() reports every problem at once as a dotted-key => code map so the UI
 * can put each message under its field. coerce() assumes validate() returned no
 * errors and produces exactly what SettingsStore::update() stores.
 */
final class SettingsValidator
{
    public const ERROR_UNKNOWN = 'unknown';
    public const ERROR_LOCKED  = 'locked';
    public const ERROR_INVALID = 'invalid';
    public const ERROR_RANGE   = 'range';

    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsStore $store
    ) {
    }

    /**
     * @param array<string, mixed> $patch Nested document as sent by the client.
     * @return array<string, string> Dotted key => error code; empty when valid.
     */
    public function validate(array $patch): array
    {
        $errors = [];
        $locked = $this->store->locked();
        foreach ($patch as $section => $fields) {
            $section = (string) $section;
            if (! is_array($fields)) {
                $errors[$section] = self::ERROR_INVALID;
                continue;
            }
            foreach ($fields as $name => $value) {
                $key = $section . '.' . (string) $name;
                if (! $this->schema->has($key)) {
                    $errors[$key] = self::ERROR_UNKNOWN;
                    continue;
                }
                if (in_array($key, $locked, true)) {
                    $errors[$key] = self::ERROR_LOCKED;
                    continue;
                }
                $error = $this->check($this->schema->field($key), $value);
                if (null !== $error) {
                    $errors[$key] = $error;
                }
            }
        }
        return $errors;
    }

    /**
     * @param array<string, mixed> $patch A document validate() accepted.
     * @return array<string, array<string, mixed>> Typed values nested by section, known keys only.
     */
    public function coerce(array $patch): array
    {
        $out = [];
        foreach ($patch as $section => $fields) {
            if (! is_array($fields)) {
                continue;
            }
            $section = (string) $section;
            foreach ($fields as $name => $value) {
                $name = (string) $name;
                $key  = $section . '.' . $name;
                if (! $this->schema->has($key)) {
                    continue;
                }
                $out[$section][$name] = $this->cast($this->schema->field($key), $value);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function check(array $field, mixed $value): ?string
    {
        return match ($field['type'] ?? 'string') {
            'int'   => $this->checkInt($field, $value),
            'bool'  => is_bool($value) ? null : self::ERROR_INVALID,
            default => $this->checkString($field, $value),
        };
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkInt(array $field, mixed $value): ?string
    {
        // Form inputs arrive as strings; a string of digits is the same number.
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (! is_int($value)) {
            return self::ERROR_INVALID;
        }
        $min = (int) ($field['min'] ?? PHP_INT_MIN);
        $max = (int) ($field['max'] ?? PHP_INT_MAX);
        if ($value < $min || $value > $max) {
            return self::ERROR_RANGE;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkString(array $field, mixed $value): ?string
    {
        if (! is_string($value)) {
            return self::ERROR_INVALID;
        }
        $max = $field['max_length'] ?? null;
        if (is_int($max) && mb_strlen($value) > $max) {
            return self::ERROR_RANGE;
        }
        return null;
    }

    /**
     * Secrets are stored verbatim: sanitize_text_field() strips and trims, which would
     * silently change a password, and the value is never rendered as HTML.
     *
     * @param array<string, mixed> $field
     */
    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'string') {
            'int'   => (int) $value,
            'bool'  => (bool) $value,
            default => true === ($field['secret'] ?? false)
                ? (string) $value
                : sanitize_text_field((string) $value),
        };
    }
}
```

- [ ] **Step 4: Run the test, then the gates**

Run: `composer test -- --filter SettingsValidatorTest`
Expected: 12 tests pass.

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green.

- [ ] **Step 5: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): validate and coerce a settings patch

Every problem in a PATCH document is reported at once as a dotted-key
map — unknown, locked, invalid, range — so the page can put each message
under its field, and nothing is written when any key fails. Ints accept
a string of digits because form inputs arrive that way; bools must be
real bools. Secrets are stored verbatim: sanitize_text_field() would
silently change a password, and the value is never rendered.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Settings/SettingsValidator.php tests/Unit/Settings/SettingsValidatorTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 3: `SettingsEndpoint` and container wiring

**Files:**
- Create: `src/Api/Endpoints/SettingsEndpoint.php`
- Modify: `tests/wp-classes.php` (the `WP_REST_Request` stub, after `get_params()`)
- Modify: `src/Plugin.php` (container entries before the `$endpoints = [` list; the list itself)
- Test: `tests/Unit/Api/Endpoints/SettingsEndpointTest.php`
- Test: `tests/Unit/PluginTest.php` (append two tests)

**Interfaces:**
- Consumes: `SettingsSchema::secretKeys()`, `SettingsSchema::parts()`; `SettingsStore::all()`, `update()`, `reset()`, `locked()`, `secretsSet()`; `SettingsValidator::validate()`, `coerce()`; `BaseEndpoint::registerRoute()`, `success()`, `error()`.
- Produces: routes `GET /settings`, `PATCH /settings`, `POST /settings/reset` on namespace `wp/v2/fluximporter`; the envelope `{ values, locked, secrets }` with every secret key removed from `values`; 422 `validation_failed` with `data.errors` as a dotted-key map. Container entries for `SettingsSchema`, `SettingsStore`, `SettingsValidator`, `SettingsEndpoint`.

- [ ] **Step 1: Add `get_json_params()` to the request stub**

In `tests/wp-classes.php`, inside `class WP_REST_Request`, directly after the `get_params()` method:

```php
        /**
         * The stub keeps one parameter bag, so the JSON body is whatever set_param() stored.
         *
         * @return array<string, mixed>
         */
        public function get_json_params(): array
        {
            return $this->params;
        }
```

- [ ] **Step 2: Write the failing endpoint test**

`tests/Unit/Api/Endpoints/SettingsEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\SettingsEndpoint;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_current_user_can'] = true;
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function endpoint(?array $constants = null): SettingsEndpoint
    {
        $schema = new SettingsSchema();
        $store  = new SettingsStore($schema, $constants);
        return new SettingsEndpoint($schema, $store, new SettingsValidator($schema, $store));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(array $body): WP_REST_Request
    {
        $request = new WP_REST_Request('PATCH', '');
        foreach ($body as $section => $fields) {
            $request->set_param($section, $fields);
        }
        return $request;
    }

    public function test_register_wires_three_routes(): void
    {
        $this->endpoint()->register();

        $byRoute = [];
        foreach ($GLOBALS['wp_test_calls']['register_rest_route'] ?? [] as $call) {
            $byRoute[$call['route']][] = $call['args']['methods'];
        }
        self::assertSame(['GET', 'PATCH'], $byRoute['/settings']);
        self::assertSame(['POST'], $byRoute['/settings/reset']);
    }

    public function test_get_returns_defaults_without_the_password(): void
    {
        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertSame(['chunk_size' => 50], $data['values']['general']);
        self::assertSame(['enabled' => true], $data['values']['reconciliation']);
        self::assertSame(['redis_host' => '', 'redis_port' => 6379], $data['values']['queue']);
        self::assertArrayNotHasKey('redis_password', $data['values']['queue']);
        self::assertSame([], $data['locked']);
        self::assertSame(['queue.redis_password' => false], $data['secrets']);
    }

    public function test_get_never_returns_a_stored_password(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_password' => 'hunter2']];

        $data = $this->endpoint()->get(new WP_REST_Request('GET', ''))->get_data()['data'];

        self::assertStringNotContainsString('hunter2', (string) json_encode($data));
        self::assertSame(['queue.redis_password' => true], $data['secrets']);
    }

    public function test_get_reports_locked_keys_with_the_constant_value(): void
    {
        $data = $this->endpoint(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local'])
            ->get(new WP_REST_Request('GET', ''))
            ->get_data()['data'];

        self::assertSame('wpconfig.local', $data['values']['queue']['redis_host']);
        self::assertSame(['queue.redis_host'], $data['locked']);
    }

    public function test_patch_merges_and_returns_the_envelope(): void
    {
        $response = $this->endpoint()->update($this->patch(['general' => ['chunk_size' => '2']]));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(2, $response->get_data()['data']['values']['general']['chunk_size']);
        self::assertSame(['general' => ['chunk_size' => 2]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_patch_with_a_bad_value_is_422_and_writes_nothing(): void
    {
        $response = $this->endpoint()->update($this->patch([
            'general' => ['chunk_size' => 0],
            'queue'   => ['redis_host' => 'redis.local'],
        ]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('validation_failed', $response->get_error_code());
        $errorData = $response->get_error_data();
        self::assertSame(422, $errorData['status']);
        self::assertSame(['general.chunk_size' => 'range'], $errorData['errors']);
        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
    }

    public function test_patch_of_a_locked_key_is_422(): void
    {
        $response = $this->endpoint(['FLUXIMPORTER_REDIS_PORT' => 6380])
            ->update($this->patch(['queue' => ['redis_port' => 6381]]));

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame(['queue.redis_port' => 'locked'], $response->get_error_data()['errors']);
    }

    public function test_patch_with_an_empty_body_changes_nothing(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];

        $response = $this->endpoint()->update(new WP_REST_Request('PATCH', ''));

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(['general' => ['chunk_size' => 2]], $GLOBALS['wp_test_options']['flux_importer_settings']);
    }

    public function test_secret_replace_clear_keep(): void
    {
        $endpoint = $this->endpoint();

        $endpoint->update($this->patch(['queue' => ['redis_password' => 'first']]));
        self::assertSame('first', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Omitted: kept.
        $endpoint->update($this->patch(['queue' => ['redis_host' => 'redis.local']]));
        self::assertSame('first', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Non-empty: replaced.
        $endpoint->update($this->patch(['queue' => ['redis_password' => 'second']]));
        self::assertSame('second', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);

        // Empty: cleared.
        $response = $endpoint->update($this->patch(['queue' => ['redis_password' => '']]));
        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame('', $GLOBALS['wp_test_options']['flux_importer_settings']['queue']['redis_password']);
        self::assertSame(['queue.redis_password' => false], $response->get_data()['data']['secrets']);
    }

    public function test_reset_deletes_the_option_and_returns_defaults(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];

        $data = $this->endpoint()->reset(new WP_REST_Request('POST', ''))->get_data()['data'];

        self::assertArrayNotHasKey('flux_importer_settings', $GLOBALS['wp_test_options']);
        self::assertSame(50, $data['values']['general']['chunk_size']);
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

- [ ] **Step 3: Run it to verify it fails**

Run: `composer test -- --filter SettingsEndpointTest`
Expected: error — `Class "FluxImporter\Api\Endpoints\SettingsEndpoint" not found`.

- [ ] **Step 4: Write `SettingsEndpoint`**

`src/Api/Endpoints/SettingsEndpoint.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Settings\SettingsValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsStore $store,
        private readonly SettingsValidator $validator
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('settings', ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute('settings', ['methods' => 'PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute('settings/reset', ['methods' => 'POST', 'callback' => [$this, 'reset']]);
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->envelope());
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        // The JSON body only: get_params() would also carry query arguments such as the
        // _locale=user that api-fetch appends to every request, and those are not settings.
        $patch = $request->get_json_params();
        if (! is_array($patch)) {
            $patch = [];
        }

        $errors = $this->validator->validate($patch);
        if ([] !== $errors) {
            return $this->error('validation_failed', 'Settings are not valid', 422, ['errors' => $errors]);
        }

        $this->store->update($this->validator->coerce($patch));
        return $this->success($this->envelope());
    }

    public function reset(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $this->store->reset();
        return $this->success($this->envelope());
    }

    /**
     * Effective values with every secret removed, plus what is locked and which secrets are set.
     *
     * @return array{values: array<string, array<string, mixed>>, locked: list<string>, secrets: array<string, bool>}
     */
    private function envelope(): array
    {
        $values = $this->store->all();
        foreach ($this->schema->secretKeys() as $key) {
            [$section, $name] = SettingsSchema::parts($key);
            unset($values[$section][$name]);
        }
        return [
            'values'  => $values,
            'locked'  => $this->store->locked(),
            'secrets' => $this->store->secretsSet(),
        ];
    }
}
```

- [ ] **Step 5: Run the endpoint test to verify it passes**

Run: `composer test -- --filter SettingsEndpointTest`
Expected: 11 tests pass.

- [ ] **Step 6: Write the failing container tests**

Append to `tests/Unit/PluginTest.php`, before the final `}`:

```php
    public function test_container_resolves_slice_o_settings_services(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsSchema::class,
            $c->get(\FluxImporter\Settings\SettingsSchema::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsStore::class,
            $c->get(\FluxImporter\Settings\SettingsStore::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Settings\SettingsValidator::class,
            $c->get(\FluxImporter\Settings\SettingsValidator::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\SettingsEndpoint::class),
        );
    }

    public function test_rest_controller_registers_the_settings_routes(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        Plugin::getInstance()->container()->get(RestController::class)->registerEndpoints();

        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/settings', $routes);
        self::assertContains('/settings/reset', $routes);
    }
```

Run: `composer test -- --filter PluginTest`
Expected: the two new tests fail with `ContainerNotFoundException` / missing route.

- [ ] **Step 7: Wire the container**

In `src/Plugin.php`, directly **before** the line `$endpoints = [` inside `registerCoreServices()`, add:

```php
        $this->container->set(
            \FluxImporter\Settings\SettingsSchema::class,
            static fn (): \FluxImporter\Settings\SettingsSchema => new \FluxImporter\Settings\SettingsSchema(),
        );
        $this->container->set(
            \FluxImporter\Settings\SettingsStore::class,
            static fn (Container $c): \FluxImporter\Settings\SettingsStore =>
                new \FluxImporter\Settings\SettingsStore($c->get(\FluxImporter\Settings\SettingsSchema::class)),
        );
        $this->container->set(
            \FluxImporter\Settings\SettingsValidator::class,
            static fn (Container $c): \FluxImporter\Settings\SettingsValidator =>
                new \FluxImporter\Settings\SettingsValidator(
                    $c->get(\FluxImporter\Settings\SettingsSchema::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                ),
        );
        $this->container->set(
            \FluxImporter\Api\Endpoints\SettingsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\SettingsEndpoint =>
                new \FluxImporter\Api\Endpoints\SettingsEndpoint(
                    $c->get(\FluxImporter\Settings\SettingsSchema::class),
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
                    $c->get(\FluxImporter\Settings\SettingsValidator::class),
                ),
        );
```

Then add `\FluxImporter\Api\Endpoints\SettingsEndpoint::class,` to the `$endpoints` array, after `\FluxImporter\Api\Endpoints\DestinationEndpoint::class,`.

- [ ] **Step 8: Run the gates**

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green.

- [ ] **Step 9: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): REST endpoint for reading, patching and resetting settings

GET settings returns the effective values with every secret removed,
the keys locked by wp-config constants, and which secrets are set.
PATCH settings merges a partial document: a non-empty secret replaces,
an empty one clears, an omitted one is kept, which is why the client
never needs to know a secret to leave it alone. Any failing key answers
422 with the dotted-key map the wizard already renders, and nothing is
written. POST settings/reset deletes the option.

The endpoint reads the JSON body only. get_params() would also carry
the _locale=user query argument api-fetch appends to every request, and
an unknown key is a 422 here by design.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Api/Endpoints/SettingsEndpoint.php src/Plugin.php tests/wp-classes.php \
  tests/Unit/Api/Endpoints/SettingsEndpointTest.php tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 4: `PrepareImportEndpoint` reads chunk size and the reconciliation switch

**Files:**
- Modify: `src/Api/Endpoints/PrepareImportEndpoint.php` (constructor; the `if ('post' === $entityType)` gate; the `array_chunk` line; the `use` block)
- Modify: `src/Plugin.php` (the `PrepareImportEndpoint` container entry)
- Modify: `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php` (`setUp`; two new tests)
- Modify: `tests/Integration/ImporterRunTest.php` (the `new PrepareImportEndpoint(` call)

**Interfaces:**
- Consumes: `SettingsStore::chunkSize()`, `reconciliationEnabled()`.
- Produces: `PrepareImportEndpoint` constructor gains a ninth parameter `SettingsStore $settings`. Behaviour: records are chunked by `chunkSize()`; reconciliation runs only for post importers when `reconciliationEnabled()` is true.

- [ ] **Step 1: Update the constructions so the suite compiles, then write the failing tests**

In `tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php`:

Add to the `use` block:

```php
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
```

In `setUp()`, add `$GLOBALS['wp_test_options'] = [];` after `$GLOBALS['wp_test_calls'] = [];`, and add a ninth argument to the `new PrepareImportEndpoint(` call, after `$this->queue,`:

```php
            new SettingsStore(new SettingsSchema()),
```

Append these two tests before the final `}`:

```php
    public function test_chunk_size_comes_from_settings(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
            ['name' => 'D', 'sku' => 'd1'],
            ['name' => 'E', 'sku' => 'e1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);

        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame(5, $data['total_records']);
        self::assertSame(3, $data['total_chunks']);
        self::assertCount(2, $this->queue->dequeue($id, 0));
        self::assertCount(1, $this->queue->dequeue($id, 2));
    }

    public function test_reconciliation_off_skips_the_service_for_post_importers(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['reconciliation' => ['enabled' => false]];
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode([['name' => 'A', 'sku' => 'a1']]), 'status' => 200],
        ];

        $this->importers->create([
            'id'            => 'imp-p-off',
            'name'          => 'Posts',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/posts'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            'entity_type'   => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // A post this importer created earlier whose sku is absent from the feed. With
        // reconciliation on it would be marked removed; off, it must be untouched.
        $GLOBALS['wp_test_posts'][50] = ['ID' => 50, 'post_status' => 'publish', 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][50] = [
            \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-p-off',
            \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'sku=orphan',
        ];

        $request = new WP_REST_Request('POST', '');
        $request->set_param('id', 'imp-p-off');

        $data = $this->endpoint->handle($request)->get_data()['data'];

        self::assertSame(['removed' => 0, 'restored' => 0], $data['reconciliation']);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][50]['post_status']);
    }
```

In `tests/Integration/ImporterRunTest.php`, add the same two `use` lines and the same ninth argument `new SettingsStore(new SettingsSchema()),` after `$this->queue,` in its `new PrepareImportEndpoint(` call.

- [ ] **Step 2: Run to verify the new tests fail**

Run: `composer test -- --filter PrepareImportEndpointTest`
Expected: every test errors with `Too few arguments`-style failure until the constructor changes; that is the red state for this task.

- [ ] **Step 3: Change `PrepareImportEndpoint`**

In `src/Api/Endpoints/PrepareImportEndpoint.php`:

1. Add `use FluxImporter\Settings\SettingsStore;` to the `use` block (keep the block alphabetical). Remove `use FluxImporter\Importer\ChunkedProcessor;` **only if** it becomes unused — check with `grep -n ChunkedProcessor src/Api/Endpoints/PrepareImportEndpoint.php` after step 3 below; PHPCS fails on an unused import.
2. Add a ninth promoted constructor parameter after `private readonly ChunkQueueInterface $queue`:

```php
        private readonly ChunkQueueInterface $queue,
        private readonly SettingsStore $settings
```

3. Replace the reconciliation gate and the chunking line:

```php
        $entityType = (string) ($importer['entity_type'] ?? 'post');
        if ('post' === $entityType && $this->settings->reconciliationEnabled()) {
```

```php
        $chunks = array_chunk($records, $this->settings->chunkSize());
```

- [ ] **Step 4: Wire the container**

In `src/Plugin.php`, in the `PrepareImportEndpoint` entry, add after `$c->get(\FluxImporter\Queue\ChunkQueueInterface::class),`:

```php
                    $c->get(\FluxImporter\Settings\SettingsStore::class),
```

- [ ] **Step 5: Run the gates**

Run: `composer test -- --filter 'PrepareImportEndpointTest|ImporterRunTest'`
Expected: all pass, including the two new tests.

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): chunk size and the reconciliation switch come from settings

PrepareImportEndpoint chunked with a hard-coded 50 and reconciled every
post importer unconditionally. The second is the one with teeth: a
partial feed marked every other imported post Removed, and the only way
to stop it was to edit the plugin. Both now read SettingsStore. With
reconciliation off the response carries removed: 0, restored: 0, exactly
as user and term importers report today.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Api/Endpoints/PrepareImportEndpoint.php src/Plugin.php \
  tests/Unit/Api/Endpoints/PrepareImportEndpointTest.php tests/Integration/ImporterRunTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 5: `ChunkQueueFactory` reads the Redis connection from settings

**Files:**
- Modify: `src/Queue/ChunkQueueFactory.php` (whole file — the constructor changes)
- Modify: `src/Plugin.php` (the `ChunkQueueFactory` container entry)
- Modify: `tests/Unit/Queue/ChunkQueueFactoryTest.php` (whole file)

**Interfaces:**
- Consumes: `SettingsStore::redis(): array{host: string, port: int, password: string}`; `FluxImporter\Tests\Support\FakeRedis` (has `ping()`).
- Produces: `new ChunkQueueFactory(SettingsStore $settings, mixed $redisFactory = null)` where `$redisFactory` is `callable(array{host: string, port: int, password: string}): object`. The `envHost` parameter is gone; the host constant is applied by the store.

- [ ] **Step 1: Rewrite the factory test (red)**

Replace `tests/Unit/Queue/ChunkQueueFactoryTest.php` with:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\ChunkQueueFactory;
use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class ChunkQueueFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function store(?array $constants = null): SettingsStore
    {
        return new SettingsStore(new SettingsSchema(), $constants);
    }

    private function withHost(string $host): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_host' => $host]];
    }

    public function test_returns_transient_queue_when_no_host_is_configured(): void
    {
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => new FakeRedis(),
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_returns_redis_queue_when_host_set_and_ping_succeeds(): void
    {
        $this->withHost('redis.local');
        $fake = new FakeRedis();
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => $fake,
        );

        self::assertInstanceOf(RedisChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_ping_fails(): void
    {
        $this->withHost('redis.local');
        $fake = new FakeRedis();
        $fake->pingReturns = false;
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => $fake,
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_redis_factory_throws(): void
    {
        $this->withHost('redis.local');
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static function (array $config): object {
                throw new \RuntimeException('connect failed');
            },
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_passes_the_resolved_connection_to_the_redis_factory(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'queue' => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ];
        $seen = null;
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static function (array $config) use (&$seen): object {
                $seen = $config;
                return new FakeRedis();
            },
        );

        $factory->create();

        self::assertSame(['host' => 'redis.local', 'port' => 6380, 'password' => 'pw'], $seen);
    }

    public function test_a_constant_beats_the_stored_host(): void
    {
        $this->withHost('stored.local');
        $seen = null;
        $factory = new ChunkQueueFactory(
            $this->store(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']),
            redisFactory: static function (array $config) use (&$seen): object {
                $seen = $config;
                return new FakeRedis();
            },
        );

        $factory->create();

        self::assertSame('wpconfig.local', $seen['host']);
    }

    public function test_without_ext_redis_a_host_alone_still_means_transients(): void
    {
        if (class_exists(\Redis::class)) {
            self::markTestSkipped('ext-redis is installed here; the default factory would try to connect.');
        }
        $this->withHost('redis.local');

        self::assertInstanceOf(TransientChunkQueue::class, (new ChunkQueueFactory($this->store()))->create());
    }
}
```

Run: `composer test -- --filter ChunkQueueFactoryTest`
Expected: errors — the constructor does not accept a `SettingsStore`.

- [ ] **Step 2: Rewrite `ChunkQueueFactory`**

Replace `src/Queue/ChunkQueueFactory.php` with:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

use FluxImporter\Settings\SettingsStore;

final class ChunkQueueFactory
{
    /**
     * @param SettingsStore $settings     Source of the Redis host, port and password; wp-config
     *                                    constants are already applied by the store.
     * @param mixed         $redisFactory `callable(array{host: string, port: int, password: string}): object`,
     *                                    injected for tests; when null, ext-redis is used if present.
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly mixed $redisFactory = null
    ) {
    }

    public function create(): ChunkQueueInterface
    {
        $config = $this->settings->redis();
        if ('' === $config['host']) {
            return new TransientChunkQueue();
        }

        try {
            /** @var (callable(array{host: string, port: int, password: string}): object)|null $redisFactory */
            $redisFactory = $this->redisFactory ?? $this->defaultRedisFactory();
            if (null === $redisFactory) {
                return new TransientChunkQueue();
            }
            $redis = $redisFactory($config);
            // @phpstan-ignore-next-line method.notFound
            if (true !== $redis->ping()) {
                return new TransientChunkQueue();
            }

            return new RedisChunkQueue($redis);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- boot-time fallback notice per design spec
            error_log('[FluxImporter] Redis queue unavailable, falling back to transients: ' . $e->getMessage());

            return new TransientChunkQueue();
        }
    }

    /**
     * @return (callable(array{host: string, port: int, password: string}): object)|null
     */
    private function defaultRedisFactory(): ?callable
    {
        if (! class_exists(\Redis::class)) {
            return null;
        }

        /** @param array{host: string, port: int, password: string} $config */
        return static function (array $config): object {
            $client = new \Redis();
            $client->connect($config['host'], $config['port'], 1.0);
            if ('' !== $config['password']) {
                $client->auth($config['password']);
            }

            return $client;
        };
    }
}
```

- [ ] **Step 3: Wire the container**

In `src/Plugin.php`, replace the `ChunkQueueFactory` entry:

```php
        $this->container->set(
            \FluxImporter\Queue\ChunkQueueFactory::class,
            static fn (Container $c): \FluxImporter\Queue\ChunkQueueFactory =>
                new \FluxImporter\Queue\ChunkQueueFactory($c->get(\FluxImporter\Settings\SettingsStore::class)),
        );
```

- [ ] **Step 4: Run the gates**

Run: `composer test -- --filter ChunkQueueFactoryTest`
Expected: 6 pass, 1 skipped or passed depending on ext-redis.

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green. The `@param array{…}` docblock on the closure in `defaultRedisFactory()` is what lets PHPStan type `connect()`'s arguments; keep it.

- [ ] **Step 5: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): Redis connection comes from settings, with port and auth

ChunkQueueFactory read the host from FLUXIMPORTER_REDIS_HOST only and
hard-coded port 6379 with no authentication. It now takes the resolved
connection from SettingsStore, which applies the host, port and password
constants over whatever is stored, connects to host:port, and calls
auth() when a password is set. The injected test factory receives the
resolved config so a test can assert what would have been connected to.
The fallback to transients is unchanged.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Queue/ChunkQueueFactory.php src/Plugin.php tests/Unit/Queue/ChunkQueueFactoryTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 6: Admin page, menu entry and native asset enqueue

**Files:**
- Create: `src/Admin/SettingsPageController.php`
- Modify: `src/Admin/MenuRegistrar.php` (constructor; a new `add_submenu_page` between Run Import and Edit Import)
- Modify: `src/Admin/AssetEnqueuer.php` (`SCREENS`; new consts; `enqueue()`)
- Modify: `src/Plugin.php` (`SettingsPageController` entry; the `MenuRegistrar` entry)
- Test: `tests/Unit/Admin/SettingsPageControllerTest.php`
- Modify: `tests/Unit/Admin/MenuRegistrarTest.php` (every construction; two new tests)
- Modify: `tests/Unit/Admin/AssetEnqueuerTest.php` (three new tests)
- Modify: `tests/Unit/PluginTest.php` (one new test)

**Interfaces:**
- Produces: screen hook `flux-importer_page_flux-importer-settings` → entry `settings`; handles `flux-importer-settings` (script and style); root element `#flux-importer-settings`; `MenuRegistrar` constructor gains a fifth parameter `SettingsPageController $settingsController`.

- [ ] **Step 1: Write the failing controller test**

`tests/Unit/Admin/SettingsPageControllerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\SettingsPageController;
use PHPUnit\Framework\TestCase;

final class SettingsPageControllerTest extends TestCase
{
    private function render(): string
    {
        ob_start();
        (new SettingsPageController())->render();
        return (string) ob_get_clean();
    }

    public function test_render_outputs_the_settings_mount_point(): void
    {
        self::assertStringContainsString('id="flux-importer-settings"', $this->render());
    }

    public function test_render_uses_the_native_wrap_and_heading_without_the_tailwind_scope(): void
    {
        $html = $this->render();

        self::assertStringContainsString('class="wrap"', $html);
        self::assertStringContainsString('<h1>Settings</h1>', $html);
        // Native components page: the Tailwind scope class must not wrap it.
        self::assertStringNotContainsString('flux-importer-app', $html);
    }

    public function test_render_includes_a_noscript_fallback(): void
    {
        self::assertStringContainsString('<noscript>', $this->render());
    }
}
```

Run: `composer test -- --filter SettingsPageControllerTest`
Expected: error — class not found.

- [ ] **Step 2: Write the controller**

`src/Admin/SettingsPageController.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * Mount point for the Settings page.
 *
 * Unlike the other pages this one is built from native WordPress components, so
 * the root is not wrapped in the `.flux-importer-app` Tailwind scope.
 */
final class SettingsPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><h1>' . esc_html__('Settings', 'flux-importer') . '</h1>';
        echo '<div id="flux-importer-settings"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div>';
    }
}
```

Run: `composer test -- --filter SettingsPageControllerTest`
Expected: 3 pass.

- [ ] **Step 3: Update the menu tests (red)**

In `tests/Unit/Admin/MenuRegistrarTest.php`:

1. Add `use FluxImporter\Admin\SettingsPageController;` to the `use` block.
2. Every `new MenuRegistrar(` call gets a fifth argument. Where the test builds named variables, add `$settings = new SettingsPageController();` and pass `$settings`; where it inlines constructors, pass `new SettingsPageController()` as the last argument. There are eight constructions.
3. `test_register_invokes_add_submenu_page_for_run` still reads index `[1]`; leave it.
4. Append before the final `}`:

```php
    public function test_register_adds_settings_after_run_import(): void
    {
        $settings = new SettingsPageController();
        (new MenuRegistrar(
            new MainPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            $settings,
        ))->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][2];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Settings', $submenu['page_title']);
        self::assertSame('Settings', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-settings', $submenu['menu_slug']);
        self::assertSame([$settings, 'render'], $submenu['callback']);
    }

    public function test_settings_stays_visible_when_edit_is_hidden(): void
    {
        $registrar = new MenuRegistrar(
            new MainPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        );
        $registrar->register();
        $registrar->hideEditFromMenu();

        $removed = array_column($GLOBALS['wp_test_calls']['remove_submenu_page'], 'submenu_slug');
        self::assertNotContains('flux-importer-settings', $removed);
    }
```

Run: `composer test -- --filter MenuRegistrarTest`
Expected: errors — the constructor takes four arguments.

- [ ] **Step 4: Update `MenuRegistrar`**

In `src/Admin/MenuRegistrar.php`:

Constructor:

```php
    public function __construct(
        private readonly MainPageController $mainController,
        private readonly CreateImportPageController $createController,
        private readonly RunImportPageController $runController,
        private readonly EditImportPageController $editController,
        private readonly SettingsPageController $settingsController
    ) {
    }
```

Directly after the Run Import `add_submenu_page(...)` call and before the Edit comment block:

```php
        add_submenu_page(
            'flux-importer',
            __('Settings', 'flux-importer'),
            __('Settings', 'flux-importer'),
            'manage_options',
            'flux-importer-settings',
            [$this->settingsController, 'render'],
        );
```

Run: `composer test -- --filter MenuRegistrarTest`
Expected: all pass.

- [ ] **Step 5: Write the failing enqueuer tests**

Append to `tests/Unit/Admin/AssetEnqueuerTest.php` before the final `}`:

```php
    public function test_settings_screen_loads_only_the_native_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents(
            $buildDir . 'shared.asset.php',
            "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];",
        );
        file_put_contents(
            $buildDir . 'settings.asset.php',
            "<?php return ['dependencies' => ['wp-components', 'wp-element', 'wp-i18n'], 'version' => 'set-v1'];",
        );

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(1, $scripts);
        self::assertSame('flux-importer-settings', $scripts[0]['handle']);
        self::assertSame('https://example.test/build/settings.js', $scripts[0]['src']);
        self::assertContains('wp-components', $scripts[0]['deps']);
        self::assertNotContains('flux-importer-shared', $scripts[0]['deps']);
        self::assertSame('set-v1', $scripts[0]['ver']);

        $styles = $GLOBALS['wp_test_calls']['wp_enqueue_style'];
        self::assertCount(1, $styles);
        self::assertSame('flux-importer-settings', $styles[0]['handle']);
        self::assertSame('https://example.test/build/settings.css', $styles[0]['src']);
        // Core's component styles, and not the Tailwind stylesheet, back the native controls.
        self::assertSame(['wp-components'], $styles[0]['deps']);

        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-settings', $localize[0]['handle']);
        self::assertSame('fluxImporterMain', $localize[0]['object_name']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }

    public function test_settings_screen_skips_when_its_build_file_is_missing(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);

        unlink($buildDir . 'shared.asset.php');
        rmdir($buildDir);
    }

    public function test_main_screen_does_not_load_the_settings_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'main.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'settings.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $handles = array_column($GLOBALS['wp_test_calls']['wp_enqueue_script'], 'handle');
        self::assertSame(['flux-importer-shared', 'flux-importer-main'], $handles);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'main.asset.php');
        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }
```

Run: `composer test -- --filter AssetEnqueuerTest`
Expected: the first two new tests fail (nothing enqueued for the settings screen); the third passes already.

- [ ] **Step 6: Update `AssetEnqueuer`**

In `src/Admin/AssetEnqueuer.php`, replace the `SCREENS` const and everything through the end of `enqueue()` with:

```php
    /**
     * Map of WordPress admin screen hook suffix to webpack entry name.
     *
     * @var array<string, string>
     */
    private const SCREENS = [
        'toplevel_page_flux-importer'               => 'main',
        'flux-importer_page_flux-importer-create'   => 'create-import',
        'flux-importer_page_flux-importer-run'      => 'run-import',
        // Edit reuses the wizard bundle; CreateImportPage switches on the mount point.
        'flux-importer_page_flux-importer-edit'     => 'create-import',
        'flux-importer_page_flux-importer-settings' => 'settings',
    ];

    /**
     * Entries built from native WordPress components. They do not load the shared
     * bundle: its stylesheet carries Tailwind's preflight, which is global and resets
     * the element styles the native controls rely on. They depend on core's
     * component styles instead.
     *
     * @var list<string>
     */
    private const NATIVE_ENTRIES = ['settings'];

    private const WP_COMPONENTS_STYLE = 'wp-components';

    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        $entryName = self::SCREENS[$hookSuffix] ?? null;
        if (null === $entryName) {
            return;
        }

        $entry = $this->readAsset($entryName);
        if (null === $entry) {
            return;
        }

        $scriptDeps = $entry['dependencies'];
        $styleDeps  = [self::WP_COMPONENTS_STYLE];

        if (! in_array($entryName, self::NATIVE_ENTRIES, true)) {
            $shared = $this->readAsset('shared');
            if (null === $shared) {
                return;
            }

            wp_enqueue_script(
                self::SHARED_HANDLE,
                $this->buildUrl . 'shared.js',
                $shared['dependencies'],
                $shared['version'],
                true,
            );
            wp_enqueue_style(
                self::SHARED_HANDLE,
                $this->buildUrl . 'shared.css',
                [],
                $shared['version'],
            );

            $scriptDeps = array_merge($scriptDeps, [self::SHARED_HANDLE]);
            $styleDeps  = [self::SHARED_HANDLE];
        }

        $entryHandle = 'flux-importer-' . $entryName;

        wp_enqueue_script(
            $entryHandle,
            $this->buildUrl . $entryName . '.js',
            array_values(array_unique($scriptDeps)),
            $entry['version'],
            true,
        );
        wp_enqueue_style(
            $entryHandle,
            $this->buildUrl . $entryName . '.css',
            $styleDeps,
            $entry['version'],
        );

        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url('wp/v2/fluximporter/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
        ]);
    }
```

Keep `readAsset()` as it is.

Run: `composer test -- --filter AssetEnqueuerTest`
Expected: all pass, including the eight pre-existing tests.

- [ ] **Step 7: Wire the container and test it**

Append to `tests/Unit/PluginTest.php` before the final `}`:

```php
    public function test_container_provides_the_settings_page_controller(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Admin\SettingsPageController::class,
            $c->get(\FluxImporter\Admin\SettingsPageController::class),
        );
        self::assertInstanceOf(
            \FluxImporter\Admin\MenuRegistrar::class,
            $c->get(\FluxImporter\Admin\MenuRegistrar::class),
        );
    }
```

In `src/Plugin.php`, add next to the other page-controller entries:

```php
        $this->container->set(
            \FluxImporter\Admin\SettingsPageController::class,
            static fn (): \FluxImporter\Admin\SettingsPageController =>
                new \FluxImporter\Admin\SettingsPageController(),
        );
```

and in the `MenuRegistrar` entry add a fifth constructor argument after the `EditImportPageController` one:

```php
                    $c->get(\FluxImporter\Admin\SettingsPageController::class),
```

- [ ] **Step 8: Run the gates**

Run: `composer style:fix && composer style:check && composer phpstan && composer test`
Expected: all green.

- [ ] **Step 9: Commit**

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): Settings menu entry, page mount point and native enqueue

Registers flux-importer-settings after Run Import with a controller that
echoes the native wrap and heading and no Tailwind scope class. The
enqueuer treats settings as a native entry: it loads the entry's script
and stylesheet with core's wp-components styles as the dependency and
does not load the shared bundle, whose stylesheet carries Tailwind's
global preflight. Every other screen enqueues exactly as before.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add src/Admin src/Plugin.php tests/Unit/Admin tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 7: `buildPatch`, `errorMessages` and the stylesheet

**Files:**
- Create: `assets/admin/js/settings/buildPatch.js`
- Create: `assets/admin/js/settings/errorMessages.js`
- Create: `assets/admin/css/settings.css`
- Test: `assets/admin/js/__tests__/buildPatch.test.js`
- Test: `assets/admin/js/__tests__/errorMessages.test.js`

**Interfaces:**
- Produces:
  - `buildPatch( values, draft, locked = [] )` → nested partial object with only changed, non-locked keys; a secret present in `draft` as a string is always included; `{}` when nothing changed.
  - `messageForError( code )` → translated string for `range`, `invalid`, `locked`, `unknown`; echoes any other code.
  - CSS classes `flux-importer-settings`, `flux-importer-settings__loading`, `flux-importer-settings__actions`, `flux-importer-settings__dialog-actions`.

- [ ] **Step 1: Write the failing `buildPatch` test**

`assets/admin/js/__tests__/buildPatch.test.js`:

```js
import { buildPatch } from '../settings/buildPatch.js';

const VALUES = {
	general: { chunk_size: 50 },
	reconciliation: { enabled: true },
	queue: { redis_host: '', redis_port: 6379 },
};

describe( 'buildPatch', () => {
	it( 'is empty when the draft equals the values', () => {
		expect( buildPatch( VALUES, { ...VALUES } ) ).toEqual( {} );
	} );

	it( 'sends only the keys that changed', () => {
		const draft = { ...VALUES, general: { chunk_size: '2' } };

		expect( buildPatch( VALUES, draft ) ).toEqual( {
			general: { chunk_size: '2' },
		} );
	} );

	it( 'sends a changed boolean', () => {
		const draft = { ...VALUES, reconciliation: { enabled: false } };

		expect( buildPatch( VALUES, draft ) ).toEqual( {
			reconciliation: { enabled: false },
		} );
	} );

	it( 'never sends a locked key', () => {
		const draft = {
			...VALUES,
			queue: { redis_host: 'other', redis_port: 6380 },
		};

		expect( buildPatch( VALUES, draft, [ 'queue.redis_host' ] ) ).toEqual(
			{ queue: { redis_port: 6380 } }
		);
	} );

	it( 'sends a secret the draft holds, including an empty string to clear it', () => {
		const set = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: 'pw' },
		};
		const clear = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: '' },
		};

		expect( buildPatch( VALUES, set ) ).toEqual( {
			queue: { redis_password: 'pw' },
		} );
		expect( buildPatch( VALUES, clear ) ).toEqual( {
			queue: { redis_password: '' },
		} );
	} );

	it( 'skips a secret the draft never touched', () => {
		const draft = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: undefined },
		};

		expect( buildPatch( VALUES, draft ) ).toEqual( {} );
	} );

	it( 'tolerates missing arguments', () => {
		expect( buildPatch( undefined, undefined ) ).toEqual( {} );
		expect( buildPatch( VALUES, null ) ).toEqual( {} );
		expect( buildPatch( null, VALUES ) ).toEqual( VALUES );
	} );
} );
```

Run: `source ~/.nvm/nvm.sh && nvm use 20 && npx wp-scripts test-unit-js assets/admin/js/__tests__/buildPatch.test.js`
Expected: FAIL — cannot find module `../settings/buildPatch.js`.

- [ ] **Step 2: Write `buildPatch.js`**

`assets/admin/js/settings/buildPatch.js`:

```js
/**
 * Builds the partial document `PATCH settings` expects.
 *
 * Only keys whose draft value differs from the loaded value are sent, and locked
 * keys are never sent, so a draft that merely round-trips the server's own values
 * produces an empty patch. Secrets never come back from the server, so any string
 * the draft holds for one is a change: a value replaces it, an empty string clears
 * it, and a draft that never touched it (undefined) sends nothing.
 *
 * @param {Object}   values Effective values from GET settings, nested by section.
 * @param {Object}   draft  Edited values in the same nested shape.
 * @param {string[]} locked Dotted keys defined by wp-config constants.
 * @return {Object} Nested partial document; `{}` when nothing changed.
 */
export function buildPatch( values, draft, locked = [] ) {
	const patch = {};
	Object.entries( draft || {} ).forEach( ( [ section, fields ] ) => {
		Object.entries( fields || {} ).forEach( ( [ name, value ] ) => {
			const key = `${ section }.${ name }`;
			if ( undefined === value || locked.includes( key ) ) {
				return;
			}
			const current = values?.[ section ]?.[ name ];
			if ( current === value ) {
				return;
			}
			patch[ section ] = patch[ section ] || {};
			patch[ section ][ name ] = value;
		} );
	} );
	return patch;
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/buildPatch.test.js`
Expected: 7 pass.

- [ ] **Step 3: Write the failing `errorMessages` test**

`assets/admin/js/__tests__/errorMessages.test.js`:

```js
import { messageForError } from '../settings/errorMessages.js';

describe( 'messageForError', () => {
	it( 'maps every server code to a sentence', () => {
		expect( messageForError( 'range' ) ).toMatch( /out of range/i );
		expect( messageForError( 'invalid' ) ).toMatch( /valid value/i );
		expect( messageForError( 'locked' ) ).toMatch( /wp-config\.php/ );
		expect( messageForError( 'unknown' ) ).toMatch( /not recognised/i );
	} );

	it( 'echoes a code it does not know', () => {
		expect( messageForError( 'weird' ) ).toBe( 'weird' );
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/errorMessages.test.js`
Expected: FAIL — cannot find module.

- [ ] **Step 4: Write `errorMessages.js`**

`assets/admin/js/settings/errorMessages.js`:

```js
import { __ } from '@wordpress/i18n';

/**
 * Turns a validation code from `PATCH settings` into a sentence for the field.
 *
 * @param {string} code One of the server's codes: range, invalid, locked, unknown.
 * @return {string} Translated message; an unknown code is echoed as-is.
 */
export function messageForError( code ) {
	switch ( code ) {
		case 'range':
			return __( 'This value is out of range.', 'flux-importer' );
		case 'invalid':
			return __( 'Enter a valid value.', 'flux-importer' );
		case 'locked':
			return __(
				'This value is defined in wp-config.php and cannot be changed here.',
				'flux-importer'
			);
		case 'unknown':
			return __( 'This setting is not recognised.', 'flux-importer' );
		default:
			return String( code );
	}
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/errorMessages.test.js`
Expected: 2 pass.

- [ ] **Step 5: Write the stylesheet**

`assets/admin/css/settings.css` (plain CSS — no `@tailwind` directives; this file must not pull preflight in):

```css
.flux-importer-settings {
	max-width: 760px;
}

.flux-importer-settings .components-panel {
	margin-top: 16px;
}

.flux-importer-settings .components-notice {
	margin: 12px 0 0;
}

.flux-importer-settings__loading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 16px;
}

.flux-importer-settings__actions {
	margin-top: 16px;
}

.flux-importer-settings__dialog-actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	margin-top: 16px;
}
```

Run: `npm run lint:css`
Expected: clean.

- [ ] **Step 6: Lint and commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test`
Expected: clean; every suite green.

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): patch builder, error messages and the page stylesheet

buildPatch() is the piece most likely to be wrong and it has no DOM:
only changed, unlocked keys are sent, and a secret the draft holds is
always sent because the server never returns one — a value replaces,
an empty string clears, untouched sends nothing. The stylesheet is
plain CSS so it cannot pull Tailwind's preflight onto a native page.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/settings assets/admin/css/settings.css assets/admin/js/__tests__/buildPatch.test.js assets/admin/js/__tests__/errorMessages.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 8: `useSettings`

**Files:**
- Create: `assets/admin/js/settings/hooks/useSettings.js`
- Test: `assets/admin/js/__tests__/useSettings.test.js`

**Interfaces:**
- Consumes: `restClient.get / patch / post` from `assets/admin/js/shared/restClient.js` (each resolves with the unwrapped `data`, rejects with `{ code, message, status, data }`).
- Produces:
  - `SETTINGS_PHASES = { LOADING: 'loading', READY: 'ready', ERROR: 'error' }`
  - `normalizeEnvelope( payload )` → `{ values, locked, secrets }` always fully shaped
  - `useSettings()` → `{ phase, values, locked, secrets, error, save( patch ), reset(), reload() }`; `save` and `reset` resolve with the new envelope and reject with the restClient error.

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useSettings.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
		patch: jest.fn(),
		post: jest.fn(),
	},
} ) );

import { act, renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import {
	SETTINGS_PHASES,
	normalizeEnvelope,
	useSettings,
} from '../settings/hooks/useSettings.js';

const ENVELOPE = {
	values: {
		general: { chunk_size: 50 },
		reconciliation: { enabled: true },
		queue: { redis_host: '', redis_port: 6379 },
	},
	locked: [],
	secrets: { 'queue.redis_password': false },
};

describe( 'normalizeEnvelope', () => {
	it( 'fills every part in', () => {
		expect( normalizeEnvelope( undefined ) ).toEqual( {
			values: {},
			locked: [],
			secrets: {},
		} );
		expect( normalizeEnvelope( { values: { a: {} }, locked: 'x' } ) ).toEqual(
			{ values: { a: {} }, locked: [], secrets: {} }
		);
	} );
} );

describe( 'useSettings', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'loads the envelope and becomes ready', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const { result } = renderHook( () => useSettings() );

		expect( result.current.phase ).toBe( SETTINGS_PHASES.LOADING );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);
		expect( restClient.get ).toHaveBeenCalledWith( 'settings' );
		expect( result.current.values ).toEqual( ENVELOPE.values );
		expect( result.current.locked ).toEqual( [] );
		expect( result.current.secrets ).toEqual( ENVELOPE.secrets );
		expect( result.current.error ).toBeNull();
	} );

	it( 'reports a failed load and can reload', async () => {
		restClient.get.mockRejectedValueOnce( {
			code: 'network_error',
			message: 'boom',
			status: 0,
		} );
		restClient.get.mockResolvedValueOnce( ENVELOPE );
		const { result } = renderHook( () => useSettings() );

		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.ERROR )
		);
		expect( result.current.error.message ).toBe( 'boom' );

		act( () => result.current.reload() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);
		expect( restClient.get ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'save patches and adopts the response', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const next = {
			...ENVELOPE,
			values: { ...ENVELOPE.values, general: { chunk_size: 2 } },
		};
		restClient.patch.mockResolvedValue( next );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		let returned;
		await act( async () => {
			returned = await result.current.save( {
				general: { chunk_size: '2' },
			} );
		} );

		expect( restClient.patch ).toHaveBeenCalledWith( 'settings', {
			general: { chunk_size: '2' },
		} );
		expect( returned.values.general.chunk_size ).toBe( 2 );
		expect( result.current.values.general.chunk_size ).toBe( 2 );
	} );

	it( 'save rejects with the server error untouched', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const failure = {
			code: 'validation_failed',
			message: 'Settings are not valid',
			status: 422,
			data: { errors: { 'general.chunk_size': 'range' } },
		};
		restClient.patch.mockRejectedValue( failure );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		await expect( result.current.save( { general: {} } ) ).rejects.toBe(
			failure
		);
		expect( result.current.values ).toEqual( ENVELOPE.values );
	} );

	it( 'reset posts and adopts the defaults', async () => {
		restClient.get.mockResolvedValue( {
			...ENVELOPE,
			values: { ...ENVELOPE.values, general: { chunk_size: 2 } },
		} );
		restClient.post.mockResolvedValue( ENVELOPE );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		await act( async () => {
			await result.current.reset();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'settings/reset' );
		expect( result.current.values.general.chunk_size ).toBe( 50 );
	} );

	it( 'does not adopt a response after unmount', async () => {
		let resolveGet;
		restClient.get.mockReturnValue(
			new Promise( ( resolve ) => {
				resolveGet = resolve;
			} )
		);
		const { unmount } = renderHook( () => useSettings() );

		unmount();
		await act( async () => {
			resolveGet( ENVELOPE );
		} );
		// Reaching here without a React warning is the assertion: jest-console
		// fails the test if setState ran on an unmounted hook.
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/useSettings.test.js`
Expected: FAIL — cannot find module.

- [ ] **Step 2: Write the hook**

`assets/admin/js/settings/hooks/useSettings.js`:

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

export const SETTINGS_PHASES = {
	LOADING: 'loading',
	READY: 'ready',
	ERROR: 'error',
};

const EMPTY = { values: {}, locked: [], secrets: {} };

/**
 * Normalises a settings envelope from the REST API so every part is present.
 *
 * @param {Object} payload Raw `data` from GET/PATCH settings or POST settings/reset.
 * @return {Object} `{ values, locked, secrets }`.
 */
export function normalizeEnvelope( payload ) {
	const source = payload && 'object' === typeof payload ? payload : {};
	return {
		values:
			source.values && 'object' === typeof source.values
				? source.values
				: {},
		locked: Array.isArray( source.locked ) ? source.locked : [],
		secrets:
			source.secrets && 'object' === typeof source.secrets
				? source.secrets
				: {},
	};
}

/**
 * Loads the plugin settings and exposes save and reset.
 *
 * Phases run loading → ready | error. save() and reset() resolve with the new
 * envelope and reject with the normalised restClient error, so the page decides
 * how to show a 422 versus anything else.
 *
 * @return {Object} `{ phase, values, locked, secrets, error, save, reset, reload }`.
 */
export function useSettings() {
	const [ phase, setPhase ] = useState( SETTINGS_PHASES.LOADING );
	const [ data, setData ] = useState( EMPTY );
	const [ error, setError ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	// Blocks every setState once the caller is gone: a request already in flight
	// would otherwise resolve into an unmounted hook.
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	useEffect( () => {
		setPhase( SETTINGS_PHASES.LOADING );
		setError( null );
		restClient
			.get( 'settings' )
			.then( ( payload ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setData( normalizeEnvelope( payload ) );
				setPhase( SETTINGS_PHASES.READY );
			} )
			.catch( ( err ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setError( err );
				setPhase( SETTINGS_PHASES.ERROR );
			} );
	}, [ attempt ] );

	const adopt = useCallback( ( payload ) => {
		const next = normalizeEnvelope( payload );
		if ( ! unmountedRef.current ) {
			setData( next );
		}
		return next;
	}, [] );

	const save = useCallback(
		( patch ) => restClient.patch( 'settings', patch ).then( adopt ),
		[ adopt ]
	);

	const reset = useCallback(
		() => restClient.post( 'settings/reset' ).then( adopt ),
		[ adopt ]
	);

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	return {
		phase,
		values: data.values,
		locked: data.locked,
		secrets: data.secrets,
		error,
		save,
		reset,
		reload,
	};
}
```

- [ ] **Step 3: Run, lint, commit**

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/useSettings.test.js`
Expected: 7 pass.

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test`
Expected: clean and green.

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): useSettings loads, saves and resets the settings envelope

Phases run loading, ready, error, with the same unmounted-ref guard the
other hooks use. save() and reset() resolve with the adopted envelope
and reject with the restClient error untouched, so the page can tell a
422 field map from any other failure.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/settings/hooks/useSettings.js assets/admin/js/__tests__/useSettings.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 9: Tab components, secret field and reset dialog

**Files:**
- Create: `assets/admin/js/settings/components/FieldError.jsx`
- Create: `assets/admin/js/settings/components/SecretField.jsx`
- Create: `assets/admin/js/settings/components/GeneralTab.jsx`
- Create: `assets/admin/js/settings/components/AdvancedTab.jsx`
- Create: `assets/admin/js/settings/components/ResetDialog.jsx`
- Test: `assets/admin/js/__tests__/SecretField.test.jsx`
- Test: `assets/admin/js/__tests__/GeneralTab.test.jsx`
- Test: `assets/admin/js/__tests__/AdvancedTab.test.jsx`
- Test: `assets/admin/js/__tests__/ResetDialog.test.jsx`

**Interfaces:**
- Consumes: `messageForError( code )` from `../errorMessages.js`; `@wordpress/components` `Panel`, `PanelBody`, `PanelRow`, `TextControl`, `ToggleControl`, `Button`, `Notice`, `Modal`.
- Produces:
  - `FieldError( { code } )` → an error `Notice` or null.
  - `SecretField( { label, value, isSet, disabled, lockedHelp, onChange } )`.
  - `GeneralTab( { draft, fieldErrors, onChange } )` where `onChange( section, name, value )`.
  - `AdvancedTab( { draft, locked, secrets, fieldErrors, onChange, onResetRequest } )`.
  - `ResetDialog( { onConfirm, onCancel } )`.
  - Accessible names used by tests and the browser walk: `Chunk size`, `Reconcile removed records`, `Redis host`, `Redis port`, `Redis password`, buttons `Clear saved password`, `Reset to defaults`, `Cancel`; dialog title `Reset settings?`.

- [ ] **Step 1: `FieldError`**

`assets/admin/js/settings/components/FieldError.jsx`:

```jsx
import { Notice } from '@wordpress/components';
import { messageForError } from '../errorMessages.js';

/**
 * Inline validation message rendered directly under the field it names.
 *
 * @param {Object} props      Props.
 * @param {string} props.code Server error code, or undefined for no error.
 */
export function FieldError( { code } ) {
	if ( ! code ) {
		return null;
	}
	return (
		<Notice status="error" isDismissible={ false }>
			{ messageForError( code ) }
		</Notice>
	);
}
```

- [ ] **Step 2: Write the failing `SecretField` test**

`assets/admin/js/__tests__/SecretField.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { SecretField } from '../settings/components/SecretField.jsx';

describe( 'SecretField', () => {
	it( 'starts empty and says whether a value is saved', () => {
		const { rerender } = render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet={ false }
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No password saved.' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Clear saved password' } )
		).not.toBeInTheDocument();

		rerender(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect( screen.getByText( 'A password is saved.' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Clear saved password' } )
		).toBeInTheDocument();
	} );

	it( 'reports typing and clearing', () => {
		const onChange = jest.fn();
		render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				onChange={ onChange }
			/>
		);

		fireEvent.change( screen.getByLabelText( 'Redis password' ), {
			target: { value: 'new-pw' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'new-pw' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Clear saved password' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( '' );
	} );

	it( 'explains a pending clear', () => {
		render(
			<SecretField
				label="Redis password"
				value=""
				isSet
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getByText( 'The saved password will be removed when you save.' )
		).toBeInTheDocument();
	} );

	it( 'is disabled with the locked help when locked', () => {
		render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				disabled
				lockedHelp="Defined in wp-config.php."
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toBeDisabled();
		expect( screen.getByText( 'Defined in wp-config.php.' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Clear saved password' } )
		).not.toBeInTheDocument();
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/SecretField.test.jsx`
Expected: FAIL — cannot find module.

- [ ] **Step 3: Write `SecretField`**

`assets/admin/js/settings/components/SecretField.jsx`:

```jsx
import { Button, PanelRow, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * A password input that never shows what is stored.
 *
 * The field starts empty whatever the server holds; the caption says whether a
 * value is saved. Typing sends the new value, "Clear saved password" sends an
 * empty string, and an untouched field (value undefined) sends nothing.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.label      Field label.
 * @param {string}   props.value      Draft value: undefined until touched.
 * @param {boolean}  props.isSet      Whether the server holds a non-empty value.
 * @param {boolean}  props.disabled   Whether the field is locked by a constant.
 * @param {string}   props.lockedHelp Help text shown instead of the caption when locked.
 * @param {Function} props.onChange   Receives the new draft value.
 */
export function SecretField( {
	label,
	value,
	isSet,
	disabled = false,
	lockedHelp = '',
	onChange,
} ) {
	const pendingClear = isSet && '' === value;
	let caption = __( 'No password saved.', 'flux-importer' );
	if ( pendingClear ) {
		caption = __(
			'The saved password will be removed when you save.',
			'flux-importer'
		);
	} else if ( isSet ) {
		caption = __( 'A password is saved.', 'flux-importer' );
	}

	return (
		<>
			<PanelRow>
				<TextControl
					label={ label }
					type="password"
					autoComplete="new-password"
					value={ value ?? '' }
					disabled={ disabled }
					help={ disabled ? lockedHelp : caption }
					placeholder={
						isSet && ! disabled
							? __(
									'Enter a new password to replace the saved one',
									'flux-importer'
							  )
							: undefined
					}
					onChange={ onChange }
				/>
			</PanelRow>
			{ isSet && ! disabled && ! pendingClear && (
				<PanelRow>
					<Button
						variant="link"
						isDestructive
						onClick={ () => onChange( '' ) }
					>
						{ __( 'Clear saved password', 'flux-importer' ) }
					</Button>
				</PanelRow>
			) }
		</>
	);
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/SecretField.test.jsx`
Expected: 4 pass. (Prettier may re-indent the placeholder ternary; run the lint fix and keep whatever it produces.)

- [ ] **Step 4: Write the failing `GeneralTab` test**

`assets/admin/js/__tests__/GeneralTab.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { GeneralTab } from '../settings/components/GeneralTab.jsx';

const DRAFT = {
	general: { chunk_size: 50 },
	reconciliation: { enabled: true },
};

describe( 'GeneralTab', () => {
	it( 'renders both controls from the draft', () => {
		render(
			<GeneralTab draft={ DRAFT } fieldErrors={ {} } onChange={ () => {} } />
		);
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( 50 );
		expect(
			screen.getByRole( 'checkbox', { name: 'Reconcile removed records' } )
		).toBeChecked();
	} );

	it( 'reports changes with section and name', () => {
		const onChange = jest.fn();
		render(
			<GeneralTab draft={ DRAFT } fieldErrors={ {} } onChange={ onChange } />
		);

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'general', 'chunk_size', '2' );

		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Reconcile removed records' } )
		);
		expect( onChange ).toHaveBeenCalledWith(
			'reconciliation',
			'enabled',
			false
		);
	} );

	it( 'shows an inline error under the field it names', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ { 'general.chunk_size': 'range' } }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'renders an empty draft without crashing', () => {
		render( <GeneralTab draft={ {} } fieldErrors={ {} } onChange={ () => {} } /> );
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( null );
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/GeneralTab.test.jsx`
Expected: FAIL — cannot find module.

- [ ] **Step 5: Write `GeneralTab`**

`assets/admin/js/settings/components/GeneralTab.jsx`:

```jsx
import {
	Panel,
	PanelBody,
	PanelRow,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * General tab: chunk size and the reconciliation switch.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function GeneralTab( { draft, fieldErrors, onChange } ) {
	const chunkSize = draft?.general?.chunk_size;
	const reconcile = draft?.reconciliation?.enabled;

	return (
		<Panel>
			<PanelBody title={ __( 'Import runs', 'flux-importer' ) } initialOpen>
				<PanelRow>
					<TextControl
						label={ __( 'Chunk size', 'flux-importer' ) }
						type="number"
						min={ 1 }
						max={ 1000 }
						value={ undefined === chunkSize ? '' : String( chunkSize ) }
						help={ __(
							'Records processed per request. Lower it if runs pause for time or memory.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'general', 'chunk_size', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'general.chunk_size' ] } />
			</PanelBody>
			<PanelBody
				title={ __( 'Reconciliation', 'flux-importer' ) }
				initialOpen
			>
				<PanelRow>
					<ToggleControl
						label={ __( 'Reconcile removed records', 'flux-importer' ) }
						checked={ Boolean( reconcile ) }
						help={ __(
							'When on, posts that disappear from the source are marked Removed and restored when they reappear. Turn it off for partial feeds that do not carry every record.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'reconciliation', 'enabled', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'reconciliation.enabled' ] } />
			</PanelBody>
		</Panel>
	);
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/GeneralTab.test.jsx`
Expected: 4 pass.

- [ ] **Step 6: Write the failing `AdvancedTab` test**

`assets/admin/js/__tests__/AdvancedTab.test.jsx`:

```jsx
import { fireEvent, render, screen } from '@testing-library/react';
import { AdvancedTab } from '../settings/components/AdvancedTab.jsx';

const DRAFT = {
	queue: { redis_host: 'redis.local', redis_port: 6379 },
};

function renderTab( overrides = {} ) {
	const props = {
		draft: DRAFT,
		locked: [],
		secrets: { 'queue.redis_password': false },
		fieldErrors: {},
		onChange: jest.fn(),
		onResetRequest: jest.fn(),
		...overrides,
	};
	render( <AdvancedTab { ...props } /> );
	return props;
}

describe( 'AdvancedTab', () => {
	it( 'renders the Redis fields from the draft', () => {
		renderTab();
		expect( screen.getByLabelText( 'Redis host' ) ).toHaveValue( 'redis.local' );
		expect( screen.getByLabelText( 'Redis port' ) ).toHaveValue( 6379 );
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No password saved.' ) ).toBeInTheDocument();
	} );

	it( 'reports changes with section and name', () => {
		const { onChange } = renderTab();

		fireEvent.change( screen.getByLabelText( 'Redis host' ), {
			target: { value: 'other' },
		} );
		fireEvent.change( screen.getByLabelText( 'Redis port' ), {
			target: { value: '6380' },
		} );
		fireEvent.change( screen.getByLabelText( 'Redis password' ), {
			target: { value: 'pw' },
		} );

		expect( onChange ).toHaveBeenCalledWith( 'queue', 'redis_host', 'other' );
		expect( onChange ).toHaveBeenCalledWith( 'queue', 'redis_port', '6380' );
		expect( onChange ).toHaveBeenCalledWith( 'queue', 'redis_password', 'pw' );
	} );

	it( 'disables a locked field and says why', () => {
		renderTab( { locked: [ 'queue.redis_host' ] } );
		expect( screen.getByLabelText( 'Redis host' ) ).toBeDisabled();
		expect( screen.getByLabelText( 'Redis port' ) ).not.toBeDisabled();
		expect(
			screen.getAllByText( 'Defined in wp-config.php.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'shows inline errors under the fields they name', () => {
		renderTab( {
			fieldErrors: {
				'queue.redis_port': 'range',
				'queue.redis_host': 'invalid',
			},
		} );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( 'Enter a valid value.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'asks the page to open the reset dialog', () => {
		const { onResetRequest } = renderTab();
		fireEvent.click( screen.getByRole( 'button', { name: 'Reset to defaults' } ) );
		expect( onResetRequest ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/AdvancedTab.test.jsx`
Expected: FAIL — cannot find module.

- [ ] **Step 7: Write `AdvancedTab`**

`assets/admin/js/settings/components/AdvancedTab.jsx`:

```jsx
import {
	Button,
	Panel,
	PanelBody,
	PanelRow,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';
import { SecretField } from './SecretField.jsx';

/**
 * Advanced tab: the Redis queue connection and the reset section.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.draft          Draft values nested by section.
 * @param {string[]} props.locked         Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets        Dotted secret key => whether a value is saved.
 * @param {Object}   props.fieldErrors    Dotted key => server error code.
 * @param {Function} props.onChange       `( section, name, value )`.
 * @param {Function} props.onResetRequest Called when the user asks to reset.
 */
export function AdvancedTab( {
	draft,
	locked,
	secrets,
	fieldErrors,
	onChange,
	onResetRequest,
} ) {
	const queue = draft?.queue || {};
	const isLocked = ( key ) => locked.includes( key );
	const lockedHelp = __( 'Defined in wp-config.php.', 'flux-importer' );
	const port = queue.redis_port;

	return (
		<Panel>
			<PanelBody title={ __( 'Redis queue', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'Optional. When a host is set and reachable, import chunks are queued in Redis instead of transients.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<TextControl
						label={ __( 'Redis host', 'flux-importer' ) }
						value={ queue.redis_host ?? '' }
						disabled={ isLocked( 'queue.redis_host' ) }
						help={
							isLocked( 'queue.redis_host' ) ? lockedHelp : undefined
						}
						onChange={ ( value ) =>
							onChange( 'queue', 'redis_host', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'queue.redis_host' ] } />
				<PanelRow>
					<TextControl
						label={ __( 'Redis port', 'flux-importer' ) }
						type="number"
						min={ 1 }
						max={ 65535 }
						value={ undefined === port ? '' : String( port ) }
						disabled={ isLocked( 'queue.redis_port' ) }
						help={
							isLocked( 'queue.redis_port' ) ? lockedHelp : undefined
						}
						onChange={ ( value ) =>
							onChange( 'queue', 'redis_port', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'queue.redis_port' ] } />
				<SecretField
					label={ __( 'Redis password', 'flux-importer' ) }
					value={ queue.redis_password }
					isSet={ Boolean( secrets[ 'queue.redis_password' ] ) }
					disabled={ isLocked( 'queue.redis_password' ) }
					lockedHelp={ lockedHelp }
					onChange={ ( value ) =>
						onChange( 'queue', 'redis_password', value )
					}
				/>
				<FieldError code={ fieldErrors[ 'queue.redis_password' ] } />
			</PanelBody>
			<PanelBody title={ __( 'Reset', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'Restore every setting on this page to its default. Saved Redis credentials are removed.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<Button
						variant="secondary"
						isDestructive
						onClick={ onResetRequest }
					>
						{ __( 'Reset to defaults', 'flux-importer' ) }
					</Button>
				</PanelRow>
			</PanelBody>
		</Panel>
	);
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/AdvancedTab.test.jsx`
Expected: 5 pass.

- [ ] **Step 8: Write the failing `ResetDialog` test**

`assets/admin/js/__tests__/ResetDialog.test.jsx`:

```jsx
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { ResetDialog } from '../settings/components/ResetDialog.jsx';

describe( 'ResetDialog', () => {
	it( 'renders a named dialog with both actions wired', async () => {
		const onConfirm = jest.fn();
		const onCancel = jest.fn();
		await act( async () => {
			render( <ResetDialog onConfirm={ onConfirm } onCancel={ onCancel } /> );
		} );

		const dialog = screen.getByRole( 'dialog', { name: 'Reset settings?' } );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Reset to defaults' } )
		);
		expect( onConfirm ).toHaveBeenCalledTimes( 1 );

		fireEvent.click( within( dialog ).getByRole( 'button', { name: 'Cancel' } ) );
		expect( onCancel ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/ResetDialog.test.jsx`
Expected: FAIL — cannot find module.

- [ ] **Step 9: Write `ResetDialog`**

`assets/admin/js/settings/components/ResetDialog.jsx`:

```jsx
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Confirmation before every setting is put back to its default.
 *
 * Uses the stable Modal: the components package's ConfirmDialog is still
 * exported as __experimentalConfirmDialog and is off limits.
 *
 * @param {Object}   props           Props.
 * @param {Function} props.onConfirm Invoked when the user confirms.
 * @param {Function} props.onCancel  Invoked when the dialog is dismissed.
 */
export function ResetDialog( { onConfirm, onCancel } ) {
	return (
		<Modal
			title={ __( 'Reset settings?', 'flux-importer' ) }
			onRequestClose={ onCancel }
		>
			<p>
				{ __(
					'Every setting goes back to its default and saved Redis credentials are removed. Importers and logs are not affected.',
					'flux-importer'
				) }
			</p>
			<div className="flux-importer-settings__dialog-actions">
				<Button variant="secondary" onClick={ onCancel }>
					{ __( 'Cancel', 'flux-importer' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ onConfirm }>
					{ __( 'Reset to defaults', 'flux-importer' ) }
				</Button>
			</div>
		</Modal>
	);
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/ResetDialog.test.jsx`
Expected: 1 pass. If the Modal's own close button (accessible name "Close") confuses a query, the test already scopes to the dialog and names the buttons exactly.

- [ ] **Step 10: Lint and commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm test`
Expected: clean and green.

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): General and Advanced tab components

Native @wordpress/components throughout. The secret field never shows
what is stored: it starts empty, a caption says whether a password is
saved, typing replaces, "Clear saved password" clears, untouched sends
nothing. Locked fields render disabled with the wp-config note, and
each server error lands in a notice under the field it names. Reset
confirms through the stable Modal rather than the experimental
ConfirmDialog.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/settings/components assets/admin/js/__tests__/SecretField.test.jsx \
  assets/admin/js/__tests__/GeneralTab.test.jsx assets/admin/js/__tests__/AdvancedTab.test.jsx \
  assets/admin/js/__tests__/ResetDialog.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 10: `SettingsPage`, the entry point and the build

**Files:**
- Create: `assets/admin/js/settings/SettingsPage.jsx`
- Create: `assets/admin/js/settings/index.js`
- Modify: `webpack.config.js` (add the `settings` entry)
- Test: `assets/admin/js/__tests__/SettingsPage.test.jsx`

**Interfaces:**
- Consumes: `useSettings`, `SETTINGS_PHASES`, `buildPatch`, `GeneralTab`, `AdvancedTab`, `ResetDialog`; `TabPanel`, `Button`, `Notice`, `Spinner`.
- Produces: `SettingsPage()` mounted on `#flux-importer-settings`; the built bundle `build/settings.js`, `build/settings.css`, `build/settings.asset.php`. Accessible names: tabs `General` and `Advanced`; button `Save settings`; notices `Settings saved.` and `Settings reset to defaults.`; loading text `Loading settings…`; button `Retry`.

- [ ] **Step 1: Write the failing page test**

`assets/admin/js/__tests__/SettingsPage.test.jsx`:

```jsx
jest.mock( '../settings/hooks/useSettings.js', () => {
	const actual = jest.requireActual( '../settings/hooks/useSettings.js' );
	return {
		__esModule: true,
		SETTINGS_PHASES: actual.SETTINGS_PHASES,
		normalizeEnvelope: actual.normalizeEnvelope,
		useSettings: jest.fn(),
	};
} );

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { SettingsPage } from '../settings/SettingsPage.jsx';
import { SETTINGS_PHASES, useSettings } from '../settings/hooks/useSettings.js';

const VALUES = {
	general: { chunk_size: 50 },
	reconciliation: { enabled: true },
	queue: { redis_host: '', redis_port: 6379 },
};

function mockHook( overrides = {} ) {
	const hook = {
		phase: SETTINGS_PHASES.READY,
		values: VALUES,
		locked: [],
		secrets: { 'queue.redis_password': false },
		error: null,
		save: jest.fn().mockResolvedValue( {} ),
		reset: jest.fn().mockResolvedValue( {} ),
		reload: jest.fn(),
		...overrides,
	};
	useSettings.mockReturnValue( hook );
	return hook;
}

async function renderPage() {
	await act( async () => {
		render( <SettingsPage /> );
	} );
}

async function openAdvanced() {
	await act( async () => {
		fireEvent.click( screen.getByRole( 'tab', { name: 'Advanced' } ) );
	} );
	await waitFor( () =>
		expect( screen.getByLabelText( 'Redis host' ) ).toBeInTheDocument()
	);
}

describe( 'SettingsPage', () => {
	beforeEach( () => useSettings.mockReset() );

	it( 'shows a loading state', async () => {
		mockHook( { phase: SETTINGS_PHASES.LOADING, values: {} } );
		await renderPage();
		expect( screen.getByText( 'Loading settings…' ) ).toBeInTheDocument();
	} );

	it( 'shows a failed load with a retry', async () => {
		const hook = mockHook( {
			phase: SETTINGS_PHASES.ERROR,
			values: {},
			error: { message: 'boom' },
		} );
		await renderPage();
		// Notice also speaks its text into an a11y live region, so query for all.
		expect( screen.getAllByText( 'boom' ).length ).toBeGreaterThan( 0 );
		fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		expect( hook.reload ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'renders both tabs and disables Save until something changes', async () => {
		mockHook();
		await renderPage();

		expect( screen.getByRole( 'tab', { name: 'General' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'tab', { name: 'Advanced' } ) ).toBeInTheDocument();
		const save = screen.getByRole( 'button', { name: 'Save settings' } );
		expect( save ).toBeDisabled();

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		expect( save ).not.toBeDisabled();
	} );

	it( 'saves only what changed and confirms', async () => {
		const hook = mockHook();
		await renderPage();

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( hook.save ).toHaveBeenCalledWith( { general: { chunk_size: '2' } } );
		expect( screen.getAllByText( 'Settings saved.' ).length ).toBeGreaterThan( 0 );
	} );

	it( 'puts a 422 under the field it names and shows no page error', async () => {
		const hook = mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'validation_failed',
				message: 'Settings are not valid',
				status: 422,
				data: { errors: { 'general.chunk_size': 'range' } },
			} ),
		} );
		await renderPage();

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '0' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( hook.save ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
		expect( screen.queryAllByText( 'Settings are not valid' ) ).toHaveLength( 0 );
	} );

	it( 'shows any other save failure as a page notice', async () => {
		mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'network_error',
				message: 'offline',
				status: 0,
			} ),
		} );
		await renderPage();

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( screen.getAllByText( 'offline' ).length ).toBeGreaterThan( 0 );
	} );

	it( 'resyncs the draft when the hook adopts new values', async () => {
		const hook = mockHook();
		await renderPage();
		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );

		// Simulate the hook adopting the server's response after a save.
		mockHook( { values: { ...VALUES, general: { chunk_size: 2 } } } );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( hook.save ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( 2 );
		expect( screen.getByRole( 'button', { name: 'Save settings' } ) ).toBeDisabled();
	} );

	it( 'clears a saved password through the Advanced tab', async () => {
		const hook = mockHook( { secrets: { 'queue.redis_password': true } } );
		await renderPage();
		await openAdvanced();

		fireEvent.click( screen.getByRole( 'button', { name: 'Clear saved password' } ) );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( hook.save ).toHaveBeenCalledWith( { queue: { redis_password: '' } } );
	} );

	it( 'never sends a locked key', async () => {
		const hook = mockHook( {
			locked: [ 'queue.redis_host' ],
			values: { ...VALUES, queue: { redis_host: 'wpconfig.local', redis_port: 6379 } },
		} );
		await renderPage();
		await openAdvanced();

		expect( screen.getByLabelText( 'Redis host' ) ).toBeDisabled();
		fireEvent.change( screen.getByLabelText( 'Redis port' ), {
			target: { value: '6380' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save settings' } ) );
		} );

		expect( hook.save ).toHaveBeenCalledWith( { queue: { redis_port: '6380' } } );
	} );

	it( 'asks before resetting, then resets and confirms', async () => {
		const hook = mockHook();
		await renderPage();
		await openAdvanced();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Reset to defaults' } ) );
		} );
		expect( hook.reset ).not.toHaveBeenCalled();

		const dialog = await screen.findByRole( 'dialog', { name: 'Reset settings?' } );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Reset to defaults' } )
			);
		} );

		expect( hook.reset ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getAllByText( 'Settings reset to defaults.' ).length
		).toBeGreaterThan( 0 );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'cancelling the dialog resets nothing', async () => {
		const hook = mockHook();
		await renderPage();
		await openAdvanced();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Reset to defaults' } ) );
		} );
		const dialog = await screen.findByRole( 'dialog', { name: 'Reset settings?' } );
		await act( async () => {
			fireEvent.click( within( dialog ).getByRole( 'button', { name: 'Cancel' } ) );
		} );

		expect( hook.reset ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/SettingsPage.test.jsx`
Expected: FAIL — cannot find module.

- [ ] **Step 2: Write `SettingsPage`**

`assets/admin/js/settings/SettingsPage.jsx`:

```jsx
import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { buildPatch } from './buildPatch.js';
import { AdvancedTab } from './components/AdvancedTab.jsx';
import { GeneralTab } from './components/GeneralTab.jsx';
import { ResetDialog } from './components/ResetDialog.jsx';
import { SETTINGS_PHASES, useSettings } from './hooks/useSettings.js';

const TABS = [
	{ name: 'general', title: __( 'General', 'flux-importer' ) },
	{ name: 'advanced', title: __( 'Advanced', 'flux-importer' ) },
];

/**
 * The form once the envelope has loaded. Owns the draft, dirtiness, the pending
 * request, the field errors and the page notice.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.values  Effective values from the server.
 * @param {string[]} props.locked  Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets Dotted secret key => whether a value is saved.
 * @param {Function} props.onSave  `( patch ) => Promise` from useSettings.
 * @param {Function} props.onReset `() => Promise` from useSettings.
 */
function SettingsForm( { values, locked, secrets, onSave, onReset } ) {
	const [ draft, setDraft ] = useState( values );
	const [ busy, setBusy ] = useState( false );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ notice, setNotice ] = useState( null );
	const [ confirmingReset, setConfirmingReset ] = useState( false );

	// The hook adopts the server's envelope after every save or reset; the draft
	// follows it so the form shows what is stored and Save goes quiet again.
	useEffect( () => {
		setDraft( values );
	}, [ values ] );

	const patch = buildPatch( values, draft, locked );
	const dirty = Object.keys( patch ).length > 0;

	const setField = ( section, name, value ) =>
		setDraft( ( current ) => ( {
			...current,
			[ section ]: { ...( current?.[ section ] || {} ), [ name ]: value },
		} ) );

	const handleSave = async () => {
		setBusy( true );
		setFieldErrors( {} );
		setNotice( null );
		try {
			await onSave( patch );
			setNotice( {
				status: 'success',
				message: __( 'Settings saved.', 'flux-importer' ),
			} );
		} catch ( err ) {
			const errors = err?.data?.errors;
			if ( 422 === err?.status && errors && 'object' === typeof errors ) {
				setFieldErrors( errors );
			} else {
				setNotice( {
					status: 'error',
					message: err?.message || __( 'Could not save settings.', 'flux-importer' ),
				} );
			}
		} finally {
			setBusy( false );
		}
	};

	const handleReset = async () => {
		setConfirmingReset( false );
		setBusy( true );
		setFieldErrors( {} );
		setNotice( null );
		try {
			await onReset();
			setNotice( {
				status: 'success',
				message: __( 'Settings reset to defaults.', 'flux-importer' ),
			} );
		} catch ( err ) {
			setNotice( {
				status: 'error',
				message: err?.message || __( 'Could not reset settings.', 'flux-importer' ),
			} );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="flux-importer-settings">
			{ notice && (
				<Notice status={ notice.status } onDismiss={ () => setNotice( null ) }>
					{ notice.message }
				</Notice>
			) }
			<TabPanel tabs={ TABS }>
				{ ( tab ) =>
					'advanced' === tab.name ? (
						<AdvancedTab
							draft={ draft }
							locked={ locked }
							secrets={ secrets }
							fieldErrors={ fieldErrors }
							onChange={ setField }
							onResetRequest={ () => setConfirmingReset( true ) }
						/>
					) : (
						<GeneralTab
							draft={ draft }
							fieldErrors={ fieldErrors }
							onChange={ setField }
						/>
					)
				}
			</TabPanel>
			<div className="flux-importer-settings__actions">
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ ! dirty || busy }
					onClick={ handleSave }
				>
					{ __( 'Save settings', 'flux-importer' ) }
				</Button>
			</div>
			{ confirmingReset && (
				<ResetDialog
					onConfirm={ handleReset }
					onCancel={ () => setConfirmingReset( false ) }
				/>
			) }
		</div>
	);
}

/**
 * Settings page: loads the envelope and renders the form, a loading state, or
 * a failed load with a retry.
 */
export function SettingsPage() {
	const { phase, values, locked, secrets, error, save, reset, reload } =
		useSettings();

	if ( SETTINGS_PHASES.LOADING === phase ) {
		return (
			<div className="flux-importer-settings__loading" aria-busy="true">
				<Spinner />
				<span>{ __( 'Loading settings…', 'flux-importer' ) }</span>
			</div>
		);
	}

	if ( SETTINGS_PHASES.ERROR === phase ) {
		return (
			<div className="flux-importer-settings">
				<Notice status="error" isDismissible={ false }>
					{ error?.message ||
						__( 'Could not load settings.', 'flux-importer' ) }
				</Notice>
				<div className="flux-importer-settings__actions">
					<Button variant="secondary" onClick={ reload }>
						{ __( 'Retry', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		);
	}

	return (
		<SettingsForm
			values={ values }
			locked={ locked }
			secrets={ secrets }
			onSave={ save }
			onReset={ reset }
		/>
	);
}
```

Run: `npx wp-scripts test-unit-js assets/admin/js/__tests__/SettingsPage.test.jsx`
Expected: 11 pass. If a test fails on the `act()` warning, the offending interaction needs the `await act( async () => { … } )` wrapper — every tab click and every click that triggers a request already has one.

- [ ] **Step 3: Entry point and webpack**

`assets/admin/js/settings/index.js`:

```js
import { createRoot } from '@wordpress/element';
import { SettingsPage } from './SettingsPage.jsx';
import '../../css/settings.css';

const root = document.getElementById( 'flux-importer-settings' );
if ( root ) {
	createRoot( root ).render( <SettingsPage /> );
}
```

In `webpack.config.js`, add to `entry` after the `'run-import'` entry:

```js
		settings: path.resolve( __dirname, 'assets/admin/js/settings/index.js' ),
```

- [ ] **Step 4: Build and check the artefacts**

Run: `npm run build 2>&1 | tail -15 && ls build/settings.* && cat build/settings.asset.php`
Expected: `build/settings.js`, `build/settings.css`, `build/settings.asset.php` exist; the asset file's dependencies include `wp-components`, `wp-element`, `wp-i18n`, `wp-api-fetch` and NOT `react-dom` bundled twice. `grep -c "console\." build/settings.js` should be `0`... it may match minified library code; the rule that matters is `grep -rn "console\." assets/admin/js/settings` → nothing.

- [ ] **Step 5: Lint everything and commit**

Run: `npx wp-scripts lint-js assets/admin/js --fix && npm run lint:css && npm test`
Expected: clean and green.

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
feat(settings): the Settings page and its webpack entry

TabPanel with General and Advanced, one Save button that stays disabled
until the draft differs from what is stored, and a draft that follows
the hook's envelope after every save or reset. A 422 lands under the
field it names and never as a page error; anything else is a page
notice with the server's message. Reset asks first.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add assets/admin/js/settings/SettingsPage.jsx assets/admin/js/settings/index.js webpack.config.js \
  assets/admin/js/__tests__/SettingsPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 11: Browser walk steps and teardown

**Files:**
- Modify: `tests/e2e/run.mjs` (a new `settingsApp` locator; four steps before the term walk; the `term-run` step; one step after `stale-id-does-not-dead-end`)
- Modify: `.claude/skills/importer-e2e/SKILL.md` (teardown)

**Interfaces:**
- Consumes: accessible names from Tasks 9–10; the run page's `POST import/prepare/{id}` response (`data.total_chunks`).
- Produces: steps `settings-page-renders`, `settings-rejects-out-of-range`, `settings-save-chunk-size-2`, `settings-persist-after-reload`, `settings-reset-to-defaults`; `term-run` also asserts three chunks.

This task edits the script only. The controller runs the walk (Task 12) — it needs the built bundle, the symlinked plugin and the `e2ebot` user described in the skill.

- [ ] **Step 1: Add the locator**

In `tests/e2e/run.mjs`, after `const runApp = () => page.locator( '#flux-importer-run' );` add:

```js
const settingsApp = () => page.locator( '#flux-importer-settings' );
```

- [ ] **Step 2: Add the settings steps before the term walk**

Directly before the line `await step( page, 'term-create-and-upload', async () => {` insert:

```js
// ------------------------------------------------------------------ settings
// Chunk size drops to 2 here so the five-product term run below has to split
// into three chunks; that is the proof the setting reaches the engine.
await step( page, 'settings-page-renders', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, {
		waitUntil: 'networkidle',
	} );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await shot( page, 'settings-general' );
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	const body = await page.locator( 'body' ).innerText();
	if ( ! /Settings/.test( body ) ) {
		throw new Error( 'no Settings heading' );
	}
	return `chunk size shows ${ value }`;
} );

await step( page, 'settings-rejects-out-of-range', async () => {
	await settingsApp().getByLabel( 'Chunk size' ).fill( '0' );
	await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForTimeout( 2500 );
	await shot( page, 'settings-range-error' );
	const t = await settingsApp().innerText();
	if ( ! /out of range/i.test( t ) ) {
		throw new Error( 'no inline range error: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'inline error shown';
} );

await step( page, 'settings-save-chunk-size-2', async () => {
	await settingsApp().getByLabel( 'Chunk size' ).fill( '2' );
	await settingsApp().getByRole( 'button', { name: 'Save settings' } ).click();
	await page.waitForTimeout( 2500 );
	await shot( page, 'settings-saved' );
	const t = await settingsApp().innerText();
	if ( ! /Settings saved/i.test( t ) ) {
		throw new Error( 'no success notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	if ( /out of range/i.test( t ) ) {
		throw new Error( 'the range error did not clear after a good save' );
	}
	return 'saved';
} );

await step( page, 'settings-persist-after-reload', async () => {
	await page.reload( { waitUntil: 'networkidle' } );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	if ( value !== '2' ) {
		throw new Error( `chunk size did not persist: got "${ value }"` );
	}
	await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
	await page.waitForTimeout( 800 );
	await shot( page, 'settings-advanced' );
	const t = await settingsApp().innerText();
	if ( ! /Redis host/i.test( t ) || ! /No password saved/i.test( t ) ) {
		throw new Error( 'advanced tab incomplete: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	return 'chunk size 2 persisted; Advanced tab renders';
} );
```

- [ ] **Step 3: Make the term run assert three chunks**

Replace the `term-run` step with:

```js
await step( page, 'term-run', async () => {
	// The prepare response is the authoritative chunk count: with chunk size 2 the
	// five fixture products must split into three.
	const prepared = page.waitForResponse(
		( r ) => r.url().includes( '/import/prepare/' ) && r.request().method() === 'POST'
	);
	await runApp().getByRole( 'button', { name: 'Run import' } ).click();
	const prepareBody = await ( await prepared ).json();
	const totalChunks = prepareBody?.data?.total_chunks;
	for ( let i = 0; i < 40; i++ ) {
		if ( /complete|finished/i.test( await runApp().innerText() ) ) break;
		await page.waitForTimeout( 1000 );
	}
	await page.waitForTimeout( 1500 );
	await shot( page, 'term-completion' );
	const t = ( await runApp().innerText() ).replace( /\n+/g, ' | ' );
	const failed = ( t.match( /FAILED \| (\d+)/ ) || [] )[ 1 ];
	const created = ( t.match( /CREATED \| (\d+)/ ) || [] )[ 1 ];
	if ( failed !== '0' || ! created || created === '0' ) {
		throw new Error( `term run: CREATED ${ created } FAILED ${ failed } :: ${ t.slice( 0, 300 ) }` );
	}
	if ( totalChunks !== 3 ) {
		throw new Error( `expected 3 chunks at chunk size 2, prepare reported ${ totalChunks }` );
	}
	return `CREATED ${ created } FAILED ${ failed } in ${ totalChunks } chunks`;
} );
```

- [ ] **Step 4: Add the reset step**

Directly after the `stale-id-does-not-dead-end` step (before the `// ------- verify imported` comment) insert:

```js
// ------------------------------------------------------------ settings reset
await step( page, 'settings-reset-to-defaults', async () => {
	await page.goto( `${ ADMIN }/admin.php?page=flux-importer-settings`, {
		waitUntil: 'networkidle',
	} );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await settingsApp().getByRole( 'tab', { name: 'Advanced' } ).click();
	await page.waitForTimeout( 800 );
	await settingsApp().getByRole( 'button', { name: 'Reset to defaults' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Reset settings?' } );
	await dialog.waitFor( { timeout: 5000 } );
	await shot( page, 'settings-reset-dialog' );
	await dialog.getByRole( 'button', { name: 'Reset to defaults' } ).click();
	await page.waitForTimeout( 2500 );
	// Match the notice, not the "Reset to defaults" button that is still on screen.
	const t = await settingsApp().innerText();
	if ( ! /Settings reset to defaults/.test( t ) ) {
		throw new Error( 'no reset notice: ' + t.replace( /\n+/g, ' | ' ).slice( 0, 240 ) );
	}
	await page.reload( { waitUntil: 'networkidle' } );
	await settingsApp().waitFor( { timeout: 20000 } );
	await page.waitForTimeout( 2000 );
	await shot( page, 'settings-after-reset' );
	const value = await settingsApp().getByLabel( 'Chunk size' ).inputValue();
	if ( value !== '50' ) {
		throw new Error( `chunk size after reset: got "${ value }", expected 50` );
	}
	return 'defaults restored';
} );
```

- [ ] **Step 5: Teardown documentation**

In `.claude/skills/importer-e2e/SKILL.md`, in the second teardown code block (the one that starts `wp post delete <ids> --force`), add as the last line:

```bash
wp option delete flux_importer_settings
```

and after that block add one sentence: "The settings walk writes `flux_importer_settings` and resets it at the end; deleting the option covers a walk that failed part-way."

- [ ] **Step 6: Lint the script and commit**

Run: `npx eslint tests/e2e/run.mjs --no-eslintrc --parser-options=ecmaVersion:2022,sourceType:module --env node,es2022 2>&1 | tail -5`
Expected: no syntax errors (the file is outside `assets/admin/js`, so the project lint does not cover it; this is a parse check). Also `node --check tests/e2e/run.mjs` must print nothing.

Write `/tmp/flux-commit-msg.txt` with the Write tool:

```
test(e2e): settings walk — save, persist, reject, drive chunking, reset

Sets chunk size to 2 before the five-product term run and asserts from
the prepare response that the run split into three chunks: that is the
proof the setting reaches the engine, not just the page. Also proves an
out-of-range value is refused inline, the value survives a reload, the
Advanced tab renders, and reset restores 50. Teardown now deletes the
option in case a walk fails part-way.
```

```bash
grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt
git add tests/e2e/run.mjs .claude/skills/importer-e2e/SKILL.md
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
git log -1 --format=%B | grep -ciE "co-authored|generated with"
```

---

### Task 12: Browser walk, review, PR (controller)

Run by the controller, not a subagent:

- [ ] `npm run build`, then the `importer-e2e` skill end to end: symlink `flux-importer-dev`, swap the predecessor plugin, create `e2ebot`, run `tests/e2e/run.mjs`, read `report.json` and the screenshots, tear down and verify against the snapshot, including `wp option delete flux_importer_settings`.
- [ ] Expected: every step `PASS`, including the five `settings-*` steps and `term-run` reporting three chunks; zero page errors; the only failing `wp-json` requests are the deliberate stale-id probe and the deliberate `422` from `settings-rejects-out-of-range`.
- [ ] Whole-branch adversarial review by a fresh subagent (spec compliance, then code quality), fixes, re-run all gates.
- [ ] PR with `--body-file` written by the Write tool; no attribution footer.
