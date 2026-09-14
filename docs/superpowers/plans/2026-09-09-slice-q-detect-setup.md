# Slice Q — Detect setup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A "Detect setup" button on wizard Step 2 that asks the model to read a sample of the configured source and propose the destination, the record path and the unique fields, applying nothing until the user accepts it.

**Architecture:** One new REST route, `POST ai/detect-setup`, takes the source descriptor the wizard already holds, fetches a bounded sample server-side through the same `SourceFactory` path `preview-records` uses, and hands it to a new `SetupDetector`. The detector mirrors `FieldMappingSuggester` exactly: a prompt built from a server-owned vocabulary, one structured ask, then a post-filter that drops anything outside that vocabulary and reports why. On the client a button on Step 2 renders the answer as a proposal card; only Apply writes to wizard state.

**Tech Stack:** PHP 8.1, PHPUnit 10, PHPStan level 8, Itineris PHPCS; React via `@wordpress/scripts`, Jest + Testing Library, Tailwind; Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-09-09-slice-q-detect-setup-design.md`

## Global Constraints

- PHP: `declare(strict_types=1)`, `final class`, Yoda conditions, 120-character lines, PHPStan level 8 clean, Itineris PHPCS clean over `src/`, `fluximporter.php`, `uninstall.php`. Tests are not PHPCS-scoped.
- JS: Prettier via `wp-scripts`, named exports, every user-facing string through `__`/`_n`/`sprintf` with the `flux-importer` text domain, no `console.*` under `assets/`, no `__experimental*` components, no nested ternaries, ellipsis character `…`.
- Jest: `@wordpress/jest-console` fails a test on any console output. `Modal` and `TabPanel` renders and tab clicks need `await act( async … )`.
- The AI API key must never appear in a response, an exception message or a log.
- **The source config must never reach prompt text.** Only records do. This is the security rule of this slice.
- No live provider call in any automated test or in the browser walk. The walk's must-use stub at `tests/e2e/mu-plugins/flux-e2e-ai-stub.php` answers both provider hosts locally.
- No AI attribution in any commit message: no `Co-Authored-By`, no `Claude-Session`, no "Generated with" line. Write commit messages with the Write tool to `/tmp/flux-commit-msg.txt`, verify `grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt` prints 0, then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Before any npm or npx command: `source ~/.nvm/nvm.sh && nvm use 20`.

## File Structure

| File | Responsibility |
|---|---|
| `src/Importer/SourceFieldPaths.php` | Flattens sample records to the dot paths `MappingPreviewer::valueAt` can resolve. New. |
| `src/Destination/DestinationFields.php` | Gains `postTypes()` and `taxonomies()`, becoming the single authority for both. Modified. |
| `src/Api/Endpoints/DestinationEndpoint.php` | Refactored onto those two methods. Modified. |
| `src/Ai/SetupDetector.php` | Prompt, one structured ask, post-filter. New. |
| `src/Api/Endpoints/AiEndpoint.php` | The `ai/detect-setup` route. Modified. |
| `src/Plugin.php` | Container wiring. Modified. |
| `assets/admin/js/shared/useDetectSetup.js` | POSTs the route, holds result and error. New. |
| `assets/admin/js/create-import/components/DetectSetupButton.jsx` | The trigger and its disabled reasons. New. |
| `assets/admin/js/create-import/components/SetupProposal.jsx` | Renders the answer in words with Apply and Dismiss. New. |
| `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` | Hosts the button, the proposal, the apply and the confirm gate. Modified. |
| `tests/e2e/run.mjs` | Disabled-state and rejection steps. Modified. |

---

### Task 1: Source field paths

**Files:**
- Create: `src/Importer/SourceFieldPaths.php`
- Test: `tests/Unit/Importer/SourceFieldPathsTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: `SourceFieldPaths::collect(array $records): array` returning `list<string>`, sorted and unique. Task 2 uses it.

- [ ] **Step 1: Write the failing test**

`tests/Unit/Importer/SourceFieldPathsTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\SourceFieldPaths;
use PHPUnit\Framework\TestCase;

final class SourceFieldPathsTest extends TestCase
{
    private SourceFieldPaths $paths;

    protected function setUp(): void
    {
        $this->paths = new SourceFieldPaths();
    }

    public function test_top_level_scalars_become_paths(): void
    {
        $out = $this->paths->collect([['sku' => 'A1', 'price' => 9.5]]);

        self::assertSame(['price', 'sku'], $out);
    }

    public function test_nested_objects_flatten_to_dot_paths(): void
    {
        $out = $this->paths->collect([['meta' => ['brand' => 'Acme', 'size' => 'L']]]);

        self::assertSame(['meta.brand', 'meta.size'], $out);
    }

    public function test_a_list_is_a_leaf_not_a_bracket_path(): void
    {
        $out = $this->paths->collect([['tags' => ['a', 'b'], 'items' => [['name' => 'x']]]]);

        self::assertSame(['items', 'tags'], $out);
        self::assertNotContains('items[].name', $out);
    }

    public function test_paths_are_unique_and_sorted_across_records(): void
    {
        $out = $this->paths->collect([
            ['sku' => 'A1'],
            ['sku' => 'A2', 'name' => 'Lamp'],
        ]);

        self::assertSame(['name', 'sku'], $out);
    }

    public function test_every_emitted_path_resolves_through_value_at(): void
    {
        $record   = ['sku' => 'A1', 'meta' => ['brand' => 'Acme'], 'tags' => ['x']];
        $previewer = new MappingPreviewer(new MappingTransforms());

        foreach ($this->paths->collect([$record]) as $path) {
            self::assertNotNull($previewer->valueAt($record, $path), "valueAt could not resolve {$path}");
        }
    }

    public function test_empty_input_yields_no_paths(): void
    {
        self::assertSame([], $this->paths->collect([]));
    }

    public function test_a_null_value_still_produces_its_path(): void
    {
        self::assertSame(['note'], $this->paths->collect([['note' => null]]));
    }
}
```

- [ ] **Step 2: Run it and watch it fail**

Run: `vendor/bin/phpunit --filter SourceFieldPathsTest`
Expected: FAIL — `Class "FluxImporter\Importer\SourceFieldPaths" not found`.

- [ ] **Step 3: Implement**

`src/Importer/SourceFieldPaths.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * The dot paths a sample of source records offers.
 *
 * This is the inverse of MappingPreviewer::valueAt and must stay in step with it:
 * it emits only paths valueAt can resolve, so it descends associative arrays and
 * stops at scalars and lists. The wizard's own collector emits "items[].name" for a
 * list of objects; valueAt cannot read that, so this one never proposes it.
 */
final class SourceFieldPaths
{
    /**
     * @param  list<array<array-key, mixed>> $records
     * @return list<string>                  Unique paths, sorted.
     */
    public function collect(array $records): array
    {
        $out = [];
        foreach ($records as $record) {
            if (is_array($record)) {
                $this->walk($record, '', $out);
            }
        }
        $paths = array_keys($out);
        sort($paths);

        return array_values(array_map('strval', $paths));
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, true>     $out
     */
    private function walk(array $node, string $prefix, array &$out): void
    {
        if (array_is_list($node)) {
            if ('' !== $prefix) {
                $out[$prefix] = true;
            }
            return;
        }
        foreach ($node as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix . '.' . (string) $key;
            if (is_array($value)) {
                $this->walk($value, $path, $out);
                continue;
            }
            $out[$path] = true;
        }
    }
}
```

- [ ] **Step 4: Run the test and the gates**

Run: `vendor/bin/phpunit --filter SourceFieldPathsTest` — expect PASS.
Then `composer phpstan && composer style:check` — both clean.

- [ ] **Step 5: Commit**

Subject: `feat(importer): collect the source paths the mapping engine can resolve`.

---

### Task 2: One authority for post types and taxonomies

**Files:**
- Modify: `src/Destination/DestinationFields.php`
- Modify: `src/Api/Endpoints/DestinationEndpoint.php`
- Test: `tests/Unit/Destination/DestinationFieldsTest.php`, `tests/Unit/Api/Endpoints/DestinationEndpointTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces: `DestinationFields::postTypes(): array` returning `list<array{slug: string, label: string, hierarchical: bool}>`, and `DestinationFields::taxonomies(): array` returning `list<array{slug: string, label: string, hierarchical: bool, post_types: list<string>}>`. Task 3 uses both.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Unit/Destination/DestinationFieldsTest.php`. Seed the same globals the existing tests in this file use (`$GLOBALS['wp_test_post_types']`, `$GLOBALS['wp_test_taxonomies']`); read the file's `setUp()` first and follow it.

```php
    public function test_post_types_returns_public_types_as_rows(): void
    {
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'label' => 'Posts', 'public' => true, 'hierarchical' => false],
            ['name' => 'product', 'label' => 'Products', 'public' => true, 'hierarchical' => false],
            ['name' => 'secret', 'label' => 'Secrets', 'public' => false, 'hierarchical' => false],
        ];

        $rows = (new DestinationFields())->postTypes();

        self::assertSame(
            [
                ['slug' => 'post', 'label' => 'Posts', 'hierarchical' => false],
                ['slug' => 'product', 'label' => 'Products', 'hierarchical' => false],
            ],
            $rows,
        );
    }

    public function test_taxonomies_returns_public_taxonomies_with_their_post_types(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [
            [
                'name'         => 'category',
                'label'        => 'Categories',
                'public'       => true,
                'hierarchical' => true,
                'object_type'  => ['post'],
            ],
            [
                'name'         => 'hidden',
                'label'        => 'Hidden',
                'public'       => false,
                'hierarchical' => false,
                'object_type'  => ['post'],
            ],
        ];

        $rows = (new DestinationFields())->taxonomies();

        self::assertSame(
            [
                [
                    'slug'         => 'category',
                    'label'        => 'Categories',
                    'hierarchical' => true,
                    'post_types'   => ['post'],
                ],
            ],
            $rows,
        );
    }
```

- [ ] **Step 2: Run them and watch them fail**

Run: `vendor/bin/phpunit --filter DestinationFieldsTest`
Expected: FAIL — `Call to undefined method … ::postTypes()`.

- [ ] **Step 3: Implement the two methods**

Add to `src/Destination/DestinationFields.php`:

```php
    /**
     * Every public post type, as the wizard and the AI vocabulary both need it.
     *
     * @return list<array{slug: string, label: string, hierarchical: bool}>
     */
    public function postTypes(): array
    {
        $rows = [];
        foreach (get_post_types(['public' => true], 'objects') as $slug => $object) {
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) ($object->label ?? $slug),
                'hierarchical' => (bool) ($object->hierarchical ?? false),
            ];
        }

        return $rows;
    }

    /**
     * Every public taxonomy with the post types it applies to.
     *
     * @return list<array{slug: string, label: string, hierarchical: bool, post_types: list<string>}>
     */
    public function taxonomies(): array
    {
        $rows = [];
        foreach (get_taxonomies(['public' => true], 'objects') as $slug => $object) {
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) ($object->label ?? $slug),
                'hierarchical' => (bool) ($object->hierarchical ?? false),
                'post_types'   => array_values(array_map('strval', (array) ($object->object_type ?? []))),
            ];
        }

        return $rows;
    }
```

- [ ] **Step 4: Refactor the endpoint onto them**

`DestinationEndpoint` takes `DestinationFields` as a second constructor argument and both handlers become pass-throughs:

```php
    public function postTypes(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->fields->postTypes());
    }

    public function taxonomies(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        return $this->success($this->fields->taxonomies());
    }
```

Update the container entry in `src/Plugin.php` to pass `$c->get(DestinationFields::class)`, and update every construction of `DestinationEndpoint` in `tests/`. The endpoint's existing tests must pass unchanged — the response shape does not move.

- [ ] **Step 5: Run the suite and the gates**

Run: `vendor/bin/phpunit --filter 'DestinationFieldsTest|DestinationEndpointTest|PluginTest'` — expect PASS.
Then `composer test && composer phpstan && composer style:check`.

- [ ] **Step 6: Commit**

Subject: `refactor(destination): make DestinationFields the authority for post types and taxonomies`.

---

### Task 3: The setup detector

**Files:**
- Create: `src/Ai/SetupDetector.php`
- Test: `tests/Unit/Ai/SetupDetectorTest.php`

**Interfaces:**
- Consumes: `SourceFieldPaths::collect()` (Task 1), `DestinationFields::postTypes()` and `::taxonomies()` (Task 2), `StructuredCompletion::ask()`, `AiClientInterface`.
- Produces:

```php
public function detect(
    AiClientInterface $client,
    array $records,
    array $sourceFields,
    string $instructions
): array
```

returning

```php
array{
    entity_type: string,
    post_type: string,
    taxonomy: string,
    record_path: string,
    unique_fields: list<string>,
    confidence: float,
    reasoning: string,
    dropped: list<array{field: string, value: string, reason: string}>
}
```

and throwing `AiBadResponseException` when `entity_type` is not one of `post`, `user`, `term`. Task 4 calls it.

- [ ] **Step 1: Write the failing tests**

`tests/Unit/Ai/SetupDetectorTest.php`. Follow `tests/Unit/Ai/FieldMappingSuggesterTest.php` for structure and for how it seeds the taxonomy globals.

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\SetupDetector;
use FluxImporter\Destination\DestinationFields;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class SetupDetectorTest extends TestCase
{
    private FakeAiClient $client;
    private SetupDetector $detector;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'label' => 'Posts', 'public' => true, 'hierarchical' => false],
            ['name' => 'product', 'label' => 'Products', 'public' => true, 'hierarchical' => false],
        ];
        $GLOBALS['wp_test_taxonomies'] = [
            [
                'name'         => 'category',
                'label'        => 'Categories',
                'public'       => true,
                'hierarchical' => true,
                'object_type'  => ['post'],
            ],
        ];
        $this->client   = new FakeAiClient();
        $this->detector = new SetupDetector(new DestinationFields());
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function answer(array $answer): void
    {
        $this->client->answers = [(string) json_encode($answer)];
    }

    private function detect(): array
    {
        return $this->detector->detect(
            $this->client,
            [['sku' => 'A1', 'name' => 'Lamp']],
            ['name', 'sku'],
            '',
        );
    }

    public function test_a_clean_answer_survives_whole(): void
    {
        $this->answer([
            'entity_type'   => 'post',
            'post_type'     => 'product',
            'taxonomy'      => '',
            'record_path'   => 'products',
            'unique_fields' => ['sku'],
            'confidence'    => 0.8,
            'reasoning'     => 'Each record has a sku.',
        ]);

        $out = $this->detect();

        self::assertSame('post', $out['entity_type']);
        self::assertSame('product', $out['post_type']);
        self::assertSame(['sku'], $out['unique_fields']);
        self::assertSame('products', $out['record_path']);
        self::assertSame([], $out['dropped']);
    }

    public function test_the_prompt_names_every_public_post_type_and_taxonomy(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detect();

        $system = $this->client->calls[0]['system'];
        self::assertStringContainsString('product', $system);
        self::assertStringContainsString('Products', $system);
        self::assertStringContainsString('category', $system);
    }

    public function test_the_prompt_carries_the_records_but_never_the_source_config(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect(
            $this->client,
            [['sku' => 'A1']],
            ['sku'],
            '',
        );

        $prompt = $this->client->calls[0]['system'] . "\n" . $this->client->calls[0]['user'];
        self::assertStringContainsString('A1', $prompt);
        self::assertStringNotContainsString('Authorization', $prompt);
        self::assertStringNotContainsString('Bearer', $prompt);
    }

    public function test_an_unknown_post_type_is_dropped_with_a_reason(): void
    {
        $this->answer(['entity_type' => 'post', 'post_type' => 'attachment']);

        $out = $this->detect();

        self::assertSame('', $out['post_type']);
        self::assertSame(
            [['field' => 'post_type', 'value' => 'attachment', 'reason' => 'unknown_post_type']],
            $out['dropped'],
        );
    }

    public function test_a_post_type_alongside_a_term_entity_is_dropped(): void
    {
        $this->answer(['entity_type' => 'term', 'post_type' => 'product', 'taxonomy' => 'category']);

        $out = $this->detect();

        self::assertSame('', $out['post_type']);
        self::assertSame('category', $out['taxonomy']);
        self::assertContains('post_type', array_column($out['dropped'], 'field'));
    }

    public function test_an_unknown_taxonomy_is_dropped(): void
    {
        $this->answer(['entity_type' => 'term', 'taxonomy' => 'nope']);

        $out = $this->detect();

        self::assertSame('', $out['taxonomy']);
        self::assertContains('unknown_taxonomy', array_column($out['dropped'], 'reason'));
    }

    public function test_a_unique_field_outside_the_sample_is_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'unique_fields' => ['sku', 'invented']]);

        $out = $this->detect();

        self::assertSame(['sku'], $out['unique_fields']);
        self::assertContains('unknown_source', array_column($out['dropped'], 'reason'));
    }

    public function test_an_unknown_entity_type_voids_the_answer(): void
    {
        $this->answer(['entity_type' => 'widget', 'post_type' => 'product']);

        $this->expectException(AiBadResponseException::class);
        $this->detect();
    }

    public function test_a_non_string_record_path_is_dropped(): void
    {
        $this->answer(['entity_type' => 'post', 'record_path' => ['nope']]);

        $out = $this->detect();

        self::assertSame('', $out['record_path']);
        self::assertContains('invalid_record_path', array_column($out['dropped'], 'reason'));
    }

    public function test_confidence_is_clamped(): void
    {
        $this->answer(['entity_type' => 'post', 'confidence' => 4.2]);

        self::assertSame(1.0, $this->detect()['confidence']);
    }

    public function test_the_sample_is_capped_and_stays_valid_utf8(): void
    {
        $wide = [];
        for ($i = 0; $i < 400; $i++) {
            $wide['field_' . $i] = str_repeat('é', 150);
        }
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [$wide], array_keys($wide), '');

        $user = $this->client->calls[0]['user'];
        self::assertLessThanOrEqual(SetupDetector::MAX_SAMPLE_CHARS + 200, strlen($user));
        self::assertTrue(mb_check_encoding($user, 'UTF-8'));
    }

    public function test_owner_instructions_are_appended_last(): void
    {
        $this->answer(['entity_type' => 'post']);

        $this->detector->detect($this->client, [['sku' => 'A1']], ['sku'], 'Prefer the product type.');

        self::assertStringContainsString('Prefer the product type.', $this->client->calls[0]['system']);
    }
}
```

- [ ] **Step 2: Run them and watch them fail**

Run: `vendor/bin/phpunit --filter SetupDetectorTest`
Expected: FAIL — `Class "FluxImporter\Ai\SetupDetector" not found`.

- [ ] **Step 3: Implement**

`src/Ai/SetupDetector.php`. Mirror `FieldMappingSuggester`'s shape: constants, `detect()`, `systemPrompt()`, `userPrompt()`, `truncate()`, `filter()`. Reuse `FieldMappingSuggester`'s `userPrompt`/`truncate` logic verbatim except for the cap, which is `MAX_SAMPLE_CHARS = 3000` here per the spec, and use `mb_strcut` for the hard cut.

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Destination\DestinationFields;

/**
 * Asks the model what this source should import into, and keeps only what exists.
 *
 * The prompt carries the site's real post types and taxonomies and the source paths
 * found in the sample; the answer is filtered against those same lists, so a
 * destination the model invents is reported in "dropped", never applied.
 */
final class SetupDetector
{
    public const MAX_RECORDS      = 10;
    public const MAX_VALUE_LENGTH = 200;
    public const MAX_SAMPLE_CHARS = 3000;

    /** @var list<string> */
    private const ENTITY_TYPES = ['post', 'user', 'term'];

    public function __construct(private readonly DestinationFields $destinations)
    {
    }

    /**
     * @param  AiClientInterface          $client       Provider to ask.
     * @param  list<array<array-key, mixed>> $records   Sample records fetched from the source.
     * @param  list<string>               $sourceFields Dot paths found in the sample.
     * @param  string                     $instructions Free-text guidance from the site owner, or "".
     * @return array{entity_type: string, post_type: string, taxonomy: string, record_path: string,
     *               unique_fields: list<string>, confidence: float, reasoning: string,
     *               dropped: list<array{field: string, value: string, reason: string}>}
     * @throws AiBadResponseException When the answer names no usable entity type.
     */
    public function detect(
        AiClientInterface $client,
        array $records,
        array $sourceFields,
        string $instructions
    ): array {
        $answer = (new StructuredCompletion($client))->ask(
            $this->systemPrompt($instructions),
            $this->userPrompt($records, $sourceFields),
        );

        return $this->filter($answer, $sourceFields);
    }
```

`systemPrompt()` builds these lines, in order: a sentence naming the job; the three entity types; every post type as `slug (Label)`; every taxonomy as `slug (Label), on: post,page`; the rule that `post_type` is only for `post` and `taxonomy` only for `term`; the rule that `unique_fields` must come from the listed source fields, most stable first; that `record_path` is where the records live inside the payload, or an empty string; that `confidence` is 0 to 1 and `reasoning` is one sentence; then the exact answer shape

```
{"entity_type": "", "post_type": "", "taxonomy": "", "record_path": "", "unique_fields": [], "confidence": 0.0, "reasoning": ""}
```

and finally, only when non-empty after `trim()`, the owner's instructions under the heading `Additional instructions from the site owner:`.

`filter()` implements the spec's table. Read `entity_type` first; if it is not in `ENTITY_TYPES`, throw `AiBadResponseException` naming what came back. Then each of `post_type`, `taxonomy`, `record_path` and `unique_fields[]` is kept or pushed onto `dropped` as `['field' => …, 'value' => …, 'reason' => …]`. Clamp confidence with `max(0.0, min(1.0, $confidence))`.

- [ ] **Step 4: Run the tests and the gates**

Run: `vendor/bin/phpunit --filter SetupDetectorTest` — expect PASS.
Then `composer test && composer phpstan && composer style:check`.

- [ ] **Step 5: Commit**

Subject: `feat(ai): detect the destination and unique fields from a source sample`.

---

### Task 4: The detect-setup endpoint

**Files:**
- Modify: `src/Api/Endpoints/AiEndpoint.php`
- Modify: `src/Plugin.php`
- Test: `tests/Unit/Api/Endpoints/AiEndpointTest.php`

**Interfaces:**
- Consumes: `SetupDetector::detect()` (Task 3), `SourceFieldPaths::collect()` (Task 1), `SourceFactory::create()`, `FileResolver::resolve()`.
- Produces: `POST ai/detect-setup`. Task 5 calls it.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Unit/Api/Endpoints/AiEndpointTest.php`, following how the existing `suggestMappings` tests build the endpoint and a `WP_REST_Request`. Cover:

- a configured provider and a source with records returns 200 with the detector's shape;
- a missing `type` returns 400 `invalid_request`;
- an unknown source type returns 400 `invalid_request`;
- a source that yields no records returns 400 `invalid_request` **and never calls the client** — assert `$fake->calls` is empty;
- no provider configured returns 409 `ai_not_configured`;
- a provider failure returns 502 `ai_request_failed`;
- a bad answer returns 502 `ai_bad_response`;
- the route's permission callback is the `manage_options` gate, asserted the same way the existing route test does.

- [ ] **Step 2: Run them and watch them fail**

Run: `vendor/bin/phpunit --filter AiEndpointTest`
Expected: FAIL — no route registered for `ai/detect-setup`.

- [ ] **Step 3: Implement**

Register the route beside the others:

```php
        $this->registerRoute('ai/detect-setup', ['methods' => 'POST', 'callback' => [$this, 'detectSetup']]);
```

Add `SetupDetector`, `SourceFactory`, `FileResolver` and `SourceFieldPaths` to the constructor, then:

```php
    public function detectSetup(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->jsonBody($request);
        $type = is_string($body['type'] ?? null) ? $body['type'] : '';
        if ('' === $type) {
            return $this->error('invalid_request', 'Choose a source type first.', 400);
        }

        try {
            $config  = $this->resolver->resolve(is_array($body['config'] ?? null) ? $body['config'] : []);
            $source  = $this->factory->create($type, $config);
            $records = array_slice($source->fetch(), 0, SetupDetector::MAX_RECORDS);
        } catch (FileResolverException | SourceFactoryException $e) {
            return $this->error('invalid_request', $e->getMessage(), 400);
        }

        if ([] === $records) {
            return $this->error('invalid_request', 'That source returned no records to read.', 400);
        }

        try {
            $client = $this->factory2->create();
        } catch (AiNotConfiguredException $e) {
            return $this->error('ai_not_configured', $e->getMessage(), 409);
        }

        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a provider call can outlast the host's default
            set_time_limit(self::TIME_LIMIT);
        }

        try {
            $result = $this->detector->detect(
                $client,
                $records,
                $this->paths->collect($records),
                $this->settings->ai()['instructions'],
            );
        } catch (AiBadResponseException $e) {
            return $this->error('ai_bad_response', $e->getMessage(), 502);
        } catch (AiRequestException $e) {
            return $this->error('ai_request_failed', $e->getMessage(), 502);
        }

        return $this->success($result);
    }
```

Name the two factories clearly rather than `factory2` — the AI client factory is already `$this->factory`, so give the source factory its own property name such as `$sources`. Wire every new dependency in `src/Plugin.php` and update the `AiEndpoint` constructions in the tests.

- [ ] **Step 4: Run the tests and the gates**

Run: `vendor/bin/phpunit --filter 'AiEndpointTest|PluginTest'` — expect PASS.
Then `composer test && composer phpstan && composer style:check`.

- [ ] **Step 5: Commit**

Subject: `feat(api): add the ai/detect-setup route`.

---

### Task 5: The hook, the button and the proposal

**Files:**
- Create: `assets/admin/js/shared/useDetectSetup.js`
- Create: `assets/admin/js/create-import/components/DetectSetupButton.jsx`
- Create: `assets/admin/js/create-import/components/SetupProposal.jsx`
- Test: `assets/admin/js/__tests__/useDetectSetup.test.js`, `DetectSetupButton.test.jsx`, `SetupProposal.test.jsx`

**Interfaces:**
- Consumes: `restClient.post`, `ai/detect-setup` (Task 4).
- Produces: `useDetectSetup()` returning `{ detect, isLoading, result, error, reset }` where `detect( { type, config } )` resolves with the server data or `null`; `<DetectSetupButton aiConfigured isLoading isReady onClick />`; `<SetupProposal result currentPath onApply onDismiss />`. Task 6 mounts all three.

- [ ] **Step 1: Write the failing tests**

`useDetectSetup` mirrors `useSuggestMappings` exactly, so mirror `assets/admin/js/__tests__/useSuggestMappings.test.js` too: it posts to `ai/detect-setup`, resolves with data, resolves `null` and stores the error on failure, and `reset()` clears both.

`DetectSetupButton`:

- renders enabled when `aiConfigured` and `isReady` are both true;
- disabled with the Settings hint and the "Open Settings → AI" link when `aiConfigured` is false, matching `SuggestMappingsButton`'s copy;
- disabled with "Configure the source first." when `isReady` is false;
- shows "Detecting…" while `isLoading`.

`SetupProposal`:

- renders nothing for a null result;
- names the destination in words: `Post → Products` for `{entity_type:'post', post_type:'product'}` given a label, `Term → Categories` for a taxonomy, plain `User` for a user;
- lists each unique field;
- shows the record-path row when `result.record_path` differs from `currentPath`, and omits it when they are equal;
- renders the confidence chip and the reasoning, reusing the thresholds in `SuggestionSummary` (High ≥ 0.75, Medium ≥ 0.4);
- reports the dropped count with `_n`;
- calls `onApply` and `onDismiss` from its two buttons.

- [ ] **Step 2: Run them and watch them fail**

Run: `source ~/.nvm/nvm.sh && nvm use 20 && npx wp-scripts test-unit-js -t "useDetectSetup"` and the same for the two components.
Expected: FAIL — module not found.

- [ ] **Step 3: Implement the three modules**

`useDetectSetup.js` is `useSuggestMappings.js` with the path changed to `ai/detect-setup` and the JSDoc rewritten for this feature.

`DetectSetupButton.jsx` follows `SuggestMappingsButton.jsx`, adding the `isReady` reason. Keep the two disabled reasons as separate strings so a screen reader gets the specific one.

`SetupProposal.jsx` renders a bordered card. Resolve the destination label from the `post_type`/`taxonomy` slug against the row lists the component receives as props, falling back to the slug when no label is known. Every row is plain text; nothing from the model is rendered as HTML.

- [ ] **Step 4: Run the tests and the gates**

Run: `npx wp-scripts test-unit-js` — expect all green, output pristine.
Then `npm run lint:js && npm run lint:css`.

- [ ] **Step 5: Commit**

Subject: `feat(wizard): the Detect setup hook, trigger and proposal card`.

---

### Task 6: Step 2 integration

**Files:**
- Modify: `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx`
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx` (pass the new props through `propsForStep`)
- Test: `assets/admin/js/__tests__/ConfigureSourceStep.test.jsx`

**Interfaces:**
- Consumes: everything from Task 5, plus `readAiConfigured()`, `ConfirmDialog`, and the wizard updaters `setDestinationType`, `setPostType`, `setTaxonomy`, `updateSourceConfig`, `updateMapping`.
- Produces: nothing downstream.

- [ ] **Step 1: Write the failing tests**

In `ConfigureSourceStep.test.jsx`, mocking `useDetectSetup` and `readAiConfigured` the way `MappingStep.test.jsx` mocks its hooks:

- the button renders above the type-specific component for both `api` and `file`;
- it is disabled when `readAiConfigured()` is false;
- it is disabled for a file source with no `file_id` and for an API source with no `url`;
- clicking it calls `detect` with `{ type, config }` taken from `sourceConfig`;
- a successful result renders the proposal and applies **nothing** until Apply is clicked;
- Apply calls `setDestinationType`, `setPostType`, `updateSourceConfig` with the right path key, and `updateMapping` with the existing mapping preserved and `unique_fields` set;
- Apply on an XML file source writes `element_path`; on a JSON file source it writes `data_path`;
- when a destination is already set, Apply opens the confirm dialog first and applies only after confirming;
- Dismiss clears the proposal without writing;
- a 409 error renders the "Connect a provider" message with the Settings link;
- editing the source config clears a standing proposal.

- [ ] **Step 2: Run them and watch them fail**

Run: `npx wp-scripts test-unit-js -t "ConfigureSourceStep"` — expect failures for every new case.

- [ ] **Step 3: Implement**

Add the button and the proposal to `ConfigureSourceStep`, above the branch that picks the config component so both source types get it. Readiness is `Boolean( sourceConfig.file_id )` for a file source and `Boolean( sourceConfig.url )` for an API source.

Apply writes through the updaters. `updateMapping` replaces the whole object, so spread first:

```js
	const applyProposal = () => {
		const proposal = detect.result;
		setDestinationType( proposal.entity_type );
		setPostType( 'post' === proposal.entity_type ? proposal.post_type : '' );
		setTaxonomy( 'term' === proposal.entity_type ? proposal.taxonomy : '' );
		if ( proposal.record_path ) {
			updateSourceConfig( {
				[ 'xml' === sourceConfig.file_type ? 'element_path' : 'data_path' ]:
					proposal.record_path,
			} );
		}
		if ( proposal.unique_fields.length > 0 ) {
			updateMapping( { ...mapping, unique_fields: proposal.unique_fields } );
		}
		detect.reset();
	};
```

Gate it: when `destinationType`, `postType`, `taxonomy` or an existing `mapping.unique_fields` already holds a value, set `confirming` instead of applying, and let `ConfirmDialog` call `applyProposal` on confirm. Reuse the copy pattern from Step 5's dialog.

Clear a standing proposal whenever the user edits the source by hand, the same way Step 5 resets its summary.

`CreateImportPage`'s `propsForStep` must pass the extra wizard members Step 2 now needs. Keep the existing two props and add only what the list above requires.

- [ ] **Step 4: Run everything**

Run: `npx wp-scripts test-unit-js` — all green.
Then `npm run lint:js && npm run lint:css && npm run build`, and `composer test && composer phpstan && composer style:check`.

- [ ] **Step 5: Commit**

Subject: `feat(wizard): propose a setup from the source on Step 2`.

---

### Task 7: Browser walk

**Files:**
- Modify: `tests/e2e/run.mjs`
- Modify: `.claude/skills/importer-e2e/SKILL.md`

**Interfaces:** none.

- [ ] **Step 1: Add the disabled-state assertion**

The post walk already sets the provider to None in `settings-ai-off` before Step 1. In `step2-upload-file`, after the upload settles, assert the Detect setup button exists and is disabled, and that the step names Settings. Fail with a clear message if it is enabled.

- [ ] **Step 2: Add the rejection assertion**

The term walk runs after `settings-ai-bad-key`, which saves an invalid key. In `term-create-and-upload`, after the file attaches, click Detect setup, poll up to 75 iterations of 1 second for an alert, and assert the message matches the client's 401 text and contains `***`, and never the raw key. Take a screenshot named `term-detect-setup-rejected`. Follow exactly what the Suggest mappings step in the term walk already does, including the stub-hint failure message.

- [ ] **Step 3: Run the walk**

Stage the site per `.claude/skills/importer-e2e/SKILL.md`, including the required option snapshot and the AI stub mu-plugin, then:

```bash
FLUX_E2E_ACK_SETTINGS_RESET=1 LD_LIBRARY_PATH=<scratch>/lib \
CHROME_PATH=/home/dan/.cache/ms-playwright/chromium_headless_shell-1234/chrome-headless-shell-linux64/chrome-headless-shell \
node tests/e2e/run.mjs
```

Expected: every step PASS, page errors 0, and failed wp-json exactly the four deliberate ones plus the new 502 from `ai/detect-setup`.

- [ ] **Step 4: Update the skill doc**

Bump the step count and name the new steps. Leave the setup and teardown procedure otherwise untouched.

- [ ] **Step 5: Commit**

Subject: `test(e2e): prove Detect setup is gated and surfaces a rejection`.

---

## Self-Review

**Spec coverage.** §3.1 endpoint shape → Task 4. §3.1.1 record-path defaulting → Tasks 5 and 6. §3.2 post-filter → Task 3. §3.2.1 path collector → Task 1. §3.3 one vocabulary authority → Task 2. §3.4 button, proposal, apply, confirm gate → Tasks 5 and 6. §3.5 security → the config-never-in-prompt test in Task 3 and the no-leak assertion in Task 7. §5 testing → every task's own tests. No spec section is unimplemented.

**Placeholders.** None. Every code step carries the code or, where a file is a near-copy of an existing one, names that file and states exactly what changes.

**Type consistency.** `collect()` returns `list<string>` in Task 1 and is consumed as `list<string>` in Tasks 3 and 4. `postTypes()`/`taxonomies()` return row lists in Task 2 and are consumed as row lists in Tasks 3 and 5. `detect()`'s return shape in Task 3 matches what `SetupProposal` reads in Task 5 and what Task 6 applies. The drop entry is `{field, value, reason}` everywhere.
