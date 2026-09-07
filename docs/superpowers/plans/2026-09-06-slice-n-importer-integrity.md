# Slice N — Importer Integrity Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make User and Term importers publishable, stop dropping `description`, and stop failing every record when a unique field is not also a same-named meta rule.

**Architecture:** Three independent PHP fixes to the importer record's lifecycle — the publish gate (`ImporterValidator`), the schema and write path (`Migrator`, `ImportersEndpoint`, `ImporterRepository`), and identity composition (`MappingPreviewer`, `ImportEngine`) — plus a browser walk that proves a term importer publishes *and* runs. No JS changes.

**Tech Stack:** PHP 8.1, PHPUnit 10.5, PHPStan level 8, Itineris PHPCS; Playwright for Task 6.

**Spec:** `docs/superpowers/specs/2026-09-06-slice-n-importer-integrity-design.md`

---

## Conventions for every task

- **TDD.** Write the failing test, run it, see it fail for the stated reason, then implement.
- **Commit message file:** write `/tmp/flux-commit-msg.txt` with the **Write tool** — never a heredoc, `cat >`, `echo >`, or `$(cat <<EOF)` substitution. This environment injects `cat -n` line-number prefixes into all of them. Verify with `grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt` → `0` before committing and `git log -1 --format=%B | grep -cE '^ *[0-9]+\t'` → `0` after.
- **Commit with:** `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`
- **No AI attribution** in commits or PR bodies. Verify: `git log -1 --format=%B | grep -ci "co-authored-by\|generated with"` → `0`.
- **Gates before each commit:** `./vendor/bin/phpunit`, `./vendor/bin/phpstan analyse`, `./vendor/bin/phpcs`.
- Yoda conditions, 120-char lines, `final class`, match the surrounding file exactly.

---

## Task 1: validate what each destination actually needs

**Files:**
- Modify: `src/Core/ImporterValidator.php` (the `post_type` block, currently before `entity_type` is read)
- Test: `tests/Unit/Core/ImporterValidatorTest.php`

The file's `validRow()` helper (line 181) passes `post_type: 'post'`, which is why `test_accepts_entity_type_user` and `test_accepts_entity_type_term` never caught this. The new tests override it to `''` — what the wizard sends.

- [ ] **Step 1: Write the failing tests**

Add after `test_missing_entity_type_defaults_to_post` (line 189):

```php
    public function test_user_importer_does_not_need_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'user',
            'post_type'   => '',
        ]));

        self::assertSame([], $errors);
    }

    public function test_term_importer_does_not_need_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'term',
            'post_type'   => '',
            'settings'    => ['taxonomy' => 'category'],
        ]));

        self::assertSame([], $errors);
    }

    public function test_term_importer_needs_a_taxonomy(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'term',
            'post_type'   => '',
            'settings'    => [],
        ]));

        self::assertSame('required', $errors['taxonomy']);
        self::assertArrayNotHasKey('post_type', $errors);
    }

    public function test_post_importer_still_needs_a_post_type(): void
    {
        $errors = $this->validator->validateForPublish($this->validRow([
            'entity_type' => 'post',
            'post_type'   => '',
        ]));

        self::assertSame('required', $errors['post_type']);
    }
```

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter 'does_not_need_a_post_type|needs_a_taxonomy|still_needs_a_post_type'`
Expected: the two `does_not_need` tests fail with `post_type => required` in the array; `needs_a_taxonomy` fails on the undefined `taxonomy` key; `still_needs` passes.

- [ ] **Step 3: Implement**

Replace the unconditional block:

```php
        if ('' === (string) ($row['post_type'] ?? '')) {
            $errors['post_type'] = 'required';
        }
```

with an entity-aware one, and move the `$entityType` read above it (delete the later duplicate read, keeping its `unknown` check):

```php
        $entityType = (string) ($row['entity_type'] ?? 'post');
        if (! in_array($entityType, ['post', 'user', 'term'], true)) {
            $errors['entity_type'] = 'unknown';
        }

        // Each destination has one thing it cannot run without. The Destination step only
        // renders a post-type selector for posts and a taxonomy selector for terms, so
        // demanding post_type of a user or term importer names a field the user never saw.
        if ('post' === $entityType && '' === (string) ($row['post_type'] ?? '')) {
            $errors['post_type'] = 'required';
        }
        if ('term' === $entityType) {
            $settings = is_array($row['settings'] ?? null) ? $row['settings'] : [];
            if ('' === (string) ($settings['taxonomy'] ?? '')) {
                $errors['taxonomy'] = 'required';
            }
        }
```

The existing identity block stays where it is, between these.

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit --filter ImporterValidatorTest` → all pass, including the pre-existing `test_validate_reports_missing_post_type_and_unique_field` (its row has no `entity_type`, so it defaults to `post` and still requires one).

- [ ] **Step 5: Commit**

Message: `fix(publish): validate what each destination actually needs`

---

## Task 2: the `description` column

**Files:**
- Modify: `src/Storage/Database/Migrator.php` (importers `CREATE TABLE`, line 31)
- Modify: `fluximporter.php:21` and `src/Plugin.php:75` — version `4` → `5`
- Test: `tests/Unit/Storage/Database/MigratorTest.php`

`MigratorTest` hard-codes `4` at lines 43, 48 and 62 and constructs `new Migrator(currentVersion: 4)` throughout. All become `5`.

- [ ] **Step 1: Write the failing test**

Model on `test_importers_table_includes_entity_type_column` (line 65):

```php
    public function test_importers_table_includes_description_column(): void
    {
        (new Migrator(currentVersion: 5))->run();

        $queries = $GLOBALS['wp_test_calls']['dbDelta'][0]['queries'];
        $joined = implode("\n", $queries);
        self::assertStringContainsString('description text', $joined);
    }
```

Then change every `4` that means the schema version in this file to `5` (the three assertions and every `currentVersion: 4`).

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter MigratorTest`
Expected: the new test fails (`description text` not found); the version assertions fail with `Failed asserting that 4 is identical to 5` until Step 3.

Wait — the version assertions read what the migrator *wrote*, and the migrator writes whatever `currentVersion` it was constructed with, so those pass as soon as the constructor argument changes. Only the column assertion is genuinely red. Confirm that is what you see.

- [ ] **Step 3: Implement**

In `Migrator.php`, after `name varchar(255) NOT NULL,`:

```php
            description text,
```

In `fluximporter.php` line 21: `define('FLUX_IMPORTER_DB_VERSION', 5);`
In `src/Plugin.php` line 75: the fallback literal `4` → `5`.

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit` → all green (`PluginTest` resolves the migrator through the container and must still pass).

- [ ] **Step 5: Commit**

Message: `feat(schema): add the description column the UI already sends`

---

## Task 3: accept and store `description`

**Files:**
- Modify: `src/Api/Endpoints/ImportersEndpoint.php` (`WRITABLE`, line 20)
- Modify: `src/Storage/Repositories/ImporterRepository.php` (`create()` defaults, line 26)
- Test: `tests/Unit/Api/Endpoints/ImportersEndpointTest.php`

- [ ] **Step 1: Write the failing tests**

Append after `test_create_persists_entity_type_when_provided` (line 142):

```php
    public function test_create_persists_description(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Products');
        $req->set_param('description', 'Pulls products from the legacy API');
        $resp = $this->endpoint->create($req);

        self::assertSame(
            'Pulls products from the legacy API',
            $resp->get_data()['data']['description'],
        );
    }

    public function test_update_persists_description(): void
    {
        $this->repo->create(['id' => 'u9', 'name' => 'X']);
        $req = new WP_REST_Request('PATCH', '');
        $req->set_param('id', 'u9');
        $req->set_param('description', 'now with a note');
        $resp = $this->endpoint->update($req);

        self::assertSame('now with a note', $resp->get_data()['data']['description']);
    }

    public function test_description_defaults_to_empty_string(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Products');
        $resp = $this->endpoint->create($req);

        self::assertSame('', $resp->get_data()['data']['description']);
    }
```

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter 'persists_description|description_defaults'`
Expected: `Undefined array key "description"` on all three — `pickWritable()` strips it and the repository never sets it.

- [ ] **Step 3: Implement**

`ImportersEndpoint.php`:

```php
    private const WRITABLE = [
        'name', 'description', 'source_type', 'source_config', 'field_mapping',
        'entity_type', 'post_type', 'unique_field', 'status', 'settings',
    ];
```

`ImporterRepository.php`, in the `create()` defaults after `'name' => ''`:

```php
                'description'   => '',
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit` → all green.

- [ ] **Step 5: Commit**

Message: `fix(importers): stop dropping description on create and update`

---

## Task 4: expose path resolution on `MappingPreviewer`

**Files:**
- Modify: `src/Importer/MappingPreviewer.php` (`getValue()`, line 184)
- Test: `tests/Unit/Importer/MappingPreviewerTest.php`

The file's `previewer()` helper (line 18) builds `new MappingPreviewer(new MappingTransforms())`.

- [ ] **Step 1: Write the failing tests**

```php
    public function test_value_at_resolves_a_top_level_key(): void
    {
        self::assertSame('SKU-1', $this->previewer()->valueAt(['sku' => 'SKU-1'], 'sku'));
    }

    public function test_value_at_resolves_a_dotted_path(): void
    {
        $record = ['ids' => ['sku' => 'SKU-2']];
        self::assertSame('SKU-2', $this->previewer()->valueAt($record, 'ids.sku'));
    }

    public function test_value_at_returns_null_when_missing(): void
    {
        self::assertNull($this->previewer()->valueAt(['sku' => 'SKU-1'], 'missing'));
        self::assertNull($this->previewer()->valueAt(['sku' => 'SKU-1'], ''));
    }
```

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter value_at`
Expected: `Call to undefined method ...::valueAt()`

- [ ] **Step 3: Implement**

Rename `private function getValue` to `public function valueAt`, update the two internal call sites (`grep -n getValue src/Importer/MappingPreviewer.php`), and give it a docblock:

```php
    /**
     * Resolves a dotted path against a source record. Returns null when any segment is
     * missing. Public so ImportEngine can compose identity from the record the same way
     * mapping rules read it.
     */
    public function valueAt(array $record, string $path): mixed
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit` → all green; `./vendor/bin/phpstan analyse` → `[OK]`.

- [ ] **Step 5: Commit**

Message: `refactor(mapping): expose valueAt on MappingPreviewer`

---

## Task 5: resolve identity from the record when meta cannot

**Files:**
- Modify: `src/Importer/ImportEngine.php` (`composeIdentity()`, line 131; its call at line 50)
- Test: `tests/Unit/Importer/ImportEngineTest.php`

`ImportEngineTest::setUp` builds the engine with `new ImportEngine(new MappingTransforms(), new DestinationFactory(...))` and resets the post/meta globals. `import()` takes `($record, $mapping, $importerId, $entityType, $entityHint, $uniqueFields, $legacyUniqueField)`. Identity is stored at `$GLOBALS['wp_test_postmeta'][$postId]['_flux_unique_value']`.

- [ ] **Step 1: Write the failing tests**

Append after `test_factory_invoked_with_entity_type` (line 416):

```php
    public function test_identity_resolves_from_the_record_when_the_field_is_not_mapped(): void
    {
        // The unique-field picker offers source fields; this one has no mapping rule.
        $result = $this->engine->import(
            ['name' => 'hi', 'sku' => 'SKU-9'],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('created', $result->status);
        self::assertSame('sku=SKU-9', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_identity_prefers_the_mapped_meta_value_over_the_record(): void
    {
        // A rule may transform the value; existing importers keyed on the transformed
        // value must keep resolving to the same identity.
        $result = $this->engine->import(
            ['name' => 'hi', 'sku' => '  sku-9  '],
            ['title_source' => 'name', 'sku' => ['field' => 'meta_sku', 'transform' => 'trim']],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('sku=sku-9', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_identity_resolves_a_dotted_record_path(): void
    {
        $result = $this->engine->import(
            ['name' => 'hi', 'ids' => ['sku' => 'SKU-7']],
            ['title_source' => 'name'],
            'imp-1',
            'post',
            'post',
            ['ids.sku'],
        );

        self::assertSame('ids.sku=SKU-7', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }
```

`trim` is registered in `MappingTransforms` (line 15). The point of the second test is that meta wins when it differs from the raw record.

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter 'identity_resolves|identity_prefers'`
Expected: the first and third fail with `Expected: 'created' Actual: 'failed'` (error `identity_unresolved`); the second passes already — it pins current behaviour and must keep passing.

- [ ] **Step 3: Implement**

`composeIdentity` gains the record and falls back to it:

```php
    /**
     * @param  list<string>         $fields
     * @param  array<string, mixed> $meta
     * @param  array<string, mixed> $record
     */
    private function composeIdentity(array $fields, array $meta, array $record): ?string
    {
        $parts = [];
        foreach ($fields as $field) {
            // The picker offers source fields, but the meta bucket is keyed by destination
            // meta key, so the two only coincide when a rule maps sku to meta_sku. Meta stays
            // first: a rule may transform the value, and importers keyed on the transformed
            // value must keep resolving to the same identity.
            $value = $meta[$field] ?? $this->previewer->valueAt($record, $field);
            if (null === $value || '' === $value) {
                return null;
            }
            $parts[] = $field . '=' . (string) $value;
        }

        return implode("\x1f", $parts);
    }
```

and the call at line 50 becomes `$this->composeIdentity($identityFields, $buckets['meta'], $record);`.

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit` → all green (the pre-existing `test_missing_identity_value_returns_failed` still fails identity because its record has no `a` either). `./vendor/bin/phpstan analyse` → `[OK]`.

- [ ] **Step 5: Commit**

Message: `fix(engine): resolve identity from the source record when it is not mapped`

---

## Task 6: browser proof — a term importer publishes and runs

**Files:**
- Modify: `tests/e2e/run.mjs`
- Reference: `.claude/skills/importer-e2e/SKILL.md` for environment setup and teardown

- [ ] **Step 1: Change the existing post walk**

In `step5-map-sku-to-meta`, map `sku` to meta key `product_sku` instead of `sku`, so the unique field (`sku`) no longer matches the meta key. Before Task 5 this fails every record with `identity_unresolved`; after it, `CREATED n · FAILED 0`.

- [ ] **Step 2: Add a term walk**

After the post walk's run step, create a second importer: same fixture, Destination **Term** with taxonomy `category`, Title source `name`, unique field `sku` (unmapped). Save, publish — this is the step that returned `post_type: required` before Task 1 — run, and assert the completion summary shows `FAILED 0`. Then assert the terms exist: `wp-admin/edit-tags.php?taxonomy=category&s=Terracotta` and check `#the-list tr`.

Scope every locator to the app root, as the skill says.

- [ ] **Step 3: Run, then tear down and clean up per the skill**

Both walks green, environment restored, counts zero, pre-existing importers intact.

- [ ] **Step 4: Commit**

Message: `test(e2e): prove a term importer publishes and runs, and an unmapped unique field resolves`

---

## Final review

- [ ] `composer test` green; 40-seed random-order sweep 0 failures
- [ ] `composer phpstan` `[OK]`; `composer style:check` clean
- [ ] `npm test` unchanged (no JS edits) — run it anyway
- [ ] No `cat -n` prefixes: `git log main..HEAD --format=%B | grep -cE '^ *[0-9]+\t'` → `0`
- [ ] No attribution: `git log main..HEAD --format=%B | grep -ci "co-authored-by\|generated with"` → `0`
- [ ] Dispatch a whole-branch reviewer before opening the PR
