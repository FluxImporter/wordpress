# Slice K — Wizard Step 5 (Mapping) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the "Coming soon" stub in Step 5 (Mapping) with a full mapping UI (source-field discovery, source → destination row editor, reserved-key panels for title source / content template / unique fields, transforms dropdown, live preview). Fix two pre-existing wizard-blocking bugs: `entity_type` silently stripped by `ImportersEndpoint::WRITABLE`, and Slice J's `filters`/`filter_logic` sent top-level instead of nested inside `field_mapping` per the `ImportEngine::RESERVED_KEYS` convention.

**Architecture:** Extract `MappingPreviewer` service from `ImportEngine`'s private methods so preview endpoint and real imports share the mapping walk. Two new endpoints: `POST /preview-mapping` (fetches sample via existing `SourceFactory`/`FileResolver`/`RecordFilter` pipeline then applies `MappingPreviewer`) and `GET /transforms` (exposes the `flux_importer/mapping_transforms` registry to the UI). Frontend: `MappingStep` becomes an orchestrator with empty-state guard, three new shared hooks (`useSourceFields`, `useTransforms`, `useMappingPreview`), row editor with picker components, and side-by-side source/mapped preview.

**Tech Stack:** PHP 8.1+, PHPUnit 10.5, PHPStan level 8, Itineris PHPCS. JS toolchain from Slices F–J: `@wordpress/scripts` ^27, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` as devDeps. PHP suite grows 408 → ~430; Jest grows 184 → ~245.

**Reference spec:** `docs/superpowers/specs/2026-07-06-slice-k-wizard-mapping-design.md`

## Global Constraints

- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails the `@wordpress/scripts` engine constraint).
- After Prettier auto-fix via `npm run lint:js -- --fix`, verify tests still pass — formatting should NEVER change behavior.
- Use `useId()` + sibling `<label htmlFor>` / `<input id>` for `jsx-a11y/label-has-associated-control` compliance (NOT wrapped `<label><span>...<input /></label>`).
- Place `/* translators: */` comments as **real JS line comments inside `sprintf()` directly above the `__()` call** — NOT as JSX `{ /* ... */ }` blocks.
- For ternary chains that ESLint's `no-nested-ternary` rejects, refactor to `if / else if / else`.
- Anchor card / button-matching regex in tests (e.g., `/^add mapping$/i`) to avoid accidental description matches.
- Wrap **all** user-facing strings in `__()` (§14 strict UI rule from Slice J).
- Content template placeholder syntax is `{{ field.name }}` (double braces, matching `ImportEngine::resolveContent()`'s regex) — NOT single braces.

---

## File Structure

### Created — PHP source

| Path | Responsibility |
|------|---------------|
| `src/Importer/MappingPreviewer.php` | Extracted from `ImportEngine` private methods. Public `preview($record, $mapping, $entityType)` returns mapped output + warnings. |
| `src/Api/Endpoints/PreviewMappingEndpoint.php` | POST `/preview-mapping` — fetch + filter + map preview. |
| `src/Api/Endpoints/TransformsEndpoint.php` | GET `/transforms` — returns registered transform names. |

### Created — PHP tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Importer/MappingPreviewerTest.php` | Per-entity walk, transform application, warnings, title/content resolution. |
| `tests/Unit/Api/Endpoints/PreviewMappingEndpointTest.php` | Route registration, mapped output, error paths, filter integration. |
| `tests/Unit/Api/Endpoints/TransformsEndpointTest.php` | Route + defaults + filter extension. |

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/shared/useSourceFields.js` | POST `/preview-records`, flatten leaf paths, return sorted dedup fields. |
| `assets/admin/js/shared/useTransforms.js` | GET `/transforms`, return list. |
| `assets/admin/js/shared/useMappingPreview.js` | Lazy POST `/preview-mapping` with idempotent `run()`. |
| `assets/admin/js/create-import/components/SourceFieldPicker.jsx` | `<select>` of source-field paths + free-text fallback via `<datalist>`. |
| `assets/admin/js/create-import/components/DestinationFieldPicker.jsx` | Two-part control emitting prefixed destination string. |
| `assets/admin/js/create-import/components/MappingRuleRow.jsx` | Single row: source + destination + transform + remove. |
| `assets/admin/js/create-import/components/MappingRulesEditor.jsx` | List of rows + Add mapping button, single `onChange(nextRules)`. |
| `assets/admin/js/create-import/components/TitleSourcePicker.jsx` | Single `SourceFieldPicker` bound to `mapping.title_source`. |
| `assets/admin/js/create-import/components/ContentTemplateEditor.jsx` | `<textarea>` bound to `mapping.content_template` + placeholder helper. |
| `assets/admin/js/create-import/components/UniqueFieldsPicker.jsx` | Checkbox list of source fields for `mapping.unique_fields`. |
| `assets/admin/js/create-import/components/MappingPreview.jsx` | Source vs mapped preview panels + warnings. |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/useSourceFields.test.js` | Flatten scalars, nested, list-of-scalars, list-of-objects; loading/error/cancellation. |
| `assets/admin/js/__tests__/useTransforms.test.js` | GET path + response shape + cancellation. |
| `assets/admin/js/__tests__/useMappingPreview.test.js` | POST path + payload + cancellation + `run()` idempotence. |
| `assets/admin/js/__tests__/SourceFieldPicker.test.jsx` | Renders options, free-text fallback, disabled state. |
| `assets/admin/js/__tests__/DestinationFieldPicker.test.jsx` | Kind switch, core `<select>`, meta free input, taxonomy `<select>`, value parse. |
| `assets/admin/js/__tests__/MappingRuleRow.test.jsx` | Source/dest/transform wiring + remove. |
| `assets/admin/js/__tests__/MappingRulesEditor.test.jsx` | Render rows, Add appends, Remove drops, single onChange emits whole list. |
| `assets/admin/js/__tests__/TitleSourcePicker.test.jsx` | Binds to `title_source`, propagates change. |
| `assets/admin/js/__tests__/ContentTemplateEditor.test.jsx` | Binds to `content_template`, placeholder helper lists fields. |
| `assets/admin/js/__tests__/UniqueFieldsPicker.test.jsx` | Toggle check/uncheck, emits array. |
| `assets/admin/js/__tests__/MappingPreview.test.jsx` | Empty / loading / error / populated + warnings. |
| `assets/admin/js/__tests__/MappingStep.test.jsx` | Empty-state guards, sample fetch, preview debounce, editor render. |

### Modified

| Path | Change |
|------|--------|
| `src/Importer/ImportEngine.php` | Delegates `resolveTitle` / `resolveContent` / `walkRules` to `MappingPreviewer` while keeping the public `import()` API identical. |
| `src/Api/Endpoints/ImportersEndpoint.php` | Add `entity_type` to `WRITABLE`. |
| `src/Plugin.php` | Bind `MappingPreviewer`, `TransformsEndpoint`, `PreviewMappingEndpoint`; add to endpoint registration list. |
| `tests/Unit/Api/Endpoints/ImportersEndpointTest.php` | New test: POST payload with `entity_type: 'term'` persists to `find()`. |
| `tests/Unit/Importer/ImportEngineTest.php` | Unchanged expectations; must continue passing after refactor. |
| `assets/admin/js/create-import/hooks/useCreateImport.js` | Add `mapping` state + `updateMapping`; rewrite `saveAsDraft` payload — move `filters`/`filter_logic` into `field_mapping`, add top-level `entity_type`, add `field_mapping`. |
| `assets/admin/js/__tests__/useCreateImport.test.js` | New assertions for mapping state + payload rewrite; patch all pre-existing Slice J `saveAsDraft` payload expectations. |
| `assets/admin/js/create-import/CreateImportPage.jsx` | `propsForStep(4)` returns the Step 5 prop bag. |
| `assets/admin/js/__tests__/CreateImportPage.test.jsx` | Mock `MappingStep`; assert Step 5 receives the prop bag; extend `mockHook` defaults with `mapping` / `updateMapping`. |
| `assets/admin/js/create-import/steps/MappingStep.jsx` | Replace stub with orchestrator. |

---

## Task 1: `MappingPreviewer` service — TDD extraction

Extract the private transform + prefix-walking + title/content-resolution logic from `ImportEngine` into a new public `MappingPreviewer` service. `ImportEngine::import()` continues to work identically because it delegates to the new service. Existing `ImportEngineTest` cases must remain green throughout.

**Files:**
- Create: `src/Importer/MappingPreviewer.php`
- Create: `tests/Unit/Importer/MappingPreviewerTest.php`
- Modify: `src/Importer/ImportEngine.php` — replace private methods with delegation.

**Interfaces:**
- Consumes: `MappingTransforms` (existing).
- Produces: `MappingPreviewer::preview(array $record, array $mapping, string $entityType): array{core: array, meta: array, tax: array, title: ?string, content: string, warnings: list<string>}` — consumed by Task 4 (`PreviewMappingEndpoint`) and by `ImportEngine` internally.

- [ ] **Step 1: Write the failing test**

`tests/Unit/Importer/MappingPreviewerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;

final class MappingPreviewerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    private function previewer(): MappingPreviewer
    {
        return new MappingPreviewer(new MappingTransforms());
    }

    public function test_walks_core_meta_and_tax_for_post_entity(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 'Hello', 'sku' => 'A-1', 'category' => 'News'],
            [
                'title_source' => 'title',
                'title'    => 'post_title',
                'sku'      => 'meta_sku',
                'category' => 'tax_category',
            ],
            'post',
        );

        self::assertSame(['post_title' => 'Hello'], $result['core']);
        self::assertSame(['sku' => 'A-1'], $result['meta']);
        self::assertSame(['category' => ['News']], $result['tax']);
        self::assertSame('Hello', $result['title']);
        self::assertSame('', $result['content']);
        self::assertSame([], $result['warnings']);
    }

    public function test_walks_user_entity_with_only_core_and_meta(): void
    {
        $result = $this->previewer()->preview(
            ['login' => 'jdoe', 'email' => 'j@example.com', 'bio' => 'hi'],
            [
                'title_source' => 'login',
                'login' => 'user_login',
                'email' => 'user_email',
                'bio'   => 'meta_bio',
            ],
            'user',
        );

        self::assertSame(['user_login' => 'jdoe', 'user_email' => 'j@example.com'], $result['core']);
        self::assertSame(['bio' => 'hi'], $result['meta']);
        self::assertSame([], $result['tax']);
        self::assertSame('jdoe', $result['title']);
    }

    public function test_walks_term_entity_and_skips_tax(): void
    {
        $result = $this->previewer()->preview(
            ['name' => 'Sci-Fi'],
            [
                'title_source' => 'name',
                'name' => 'term_name',
            ],
            'term',
        );

        self::assertSame(['term_name' => 'Sci-Fi'], $result['core']);
        self::assertSame([], $result['tax']);
    }

    public function test_applies_named_transform_to_value(): void
    {
        $result = $this->previewer()->preview(
            ['sku' => '  A-1  '],
            [
                'title_source' => 'sku',
                'sku' => ['field' => 'meta_sku', 'transform' => 'trim'],
            ],
            'post',
        );

        self::assertSame(['sku' => 'A-1'], $result['meta']);
    }

    public function test_emits_warning_for_unknown_transform(): void
    {
        $result = $this->previewer()->preview(
            ['sku' => 'x'],
            [
                'title_source' => 'sku',
                'sku' => ['field' => 'meta_sku', 'transform' => 'does_not_exist'],
            ],
            'post',
        );

        self::assertContains('unknown_transform:does_not_exist', $result['warnings']);
    }

    public function test_emits_warning_for_unknown_destination(): void
    {
        $result = $this->previewer()->preview(
            ['x' => 'y'],
            [
                'title_source' => 'x',
                'x' => 'wat_x',
            ],
            'post',
        );

        self::assertContains('unknown_destination:wat_x', $result['warnings']);
    }

    public function test_skips_reserved_keys(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 't'],
            [
                'title_source'     => 'title',
                'content_template' => '',
                'unique_fields'    => ['title'],
                'filters'          => [],
                'filter_logic'     => 'AND',
                'title' => 'post_title',
            ],
            'post',
        );

        self::assertSame(['post_title' => 't'], $result['core']);
        self::assertSame([], $result['meta']);
        self::assertSame([], $result['warnings']);
    }

    public function test_title_from_explicit_post_title_rule_beats_title_source(): void
    {
        $result = $this->previewer()->preview(
            ['name' => 'from-name', 'headline' => 'from-headline'],
            [
                'title_source' => 'name',
                'headline' => 'post_title',
            ],
            'post',
        );

        self::assertSame('from-headline', $result['title']);
    }

    public function test_content_template_renders_double_brace_tokens(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 'x', 'author' => ['name' => 'Ada']],
            [
                'title_source'     => 'title',
                'content_template' => 'By {{author.name}}',
            ],
            'post',
        );

        self::assertSame('By Ada', $result['content']);
    }

    public function test_content_falls_back_to_post_content_rule_when_no_template(): void
    {
        $result = $this->previewer()->preview(
            ['title' => 't', 'body' => 'hello'],
            [
                'title_source' => 'title',
                'body' => 'post_content',
            ],
            'post',
        );

        self::assertSame('hello', $result['content']);
    }

    public function test_missing_title_returns_null(): void
    {
        $result = $this->previewer()->preview(
            ['other' => 'x'],
            ['other' => 'meta_other'],
            'post',
        );

        self::assertNull($result['title']);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `composer test -- --filter MappingPreviewerTest 2>&1 | tail -15`
Expected: `Class "FluxImporter\Importer\MappingPreviewer" not found`.

- [ ] **Step 3: Implement `src/Importer/MappingPreviewer.php`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class MappingPreviewer
{
    public const RESERVED_KEYS = [
        'post_type',
        'unique_fields',
        'unique_field',
        'content_template',
        'title_source',
        'filters',
        'filter_logic',
        'importer_id',
    ];

    /** @var array<string, array<string, string>> */
    public const PREFIXES = [
        'post' => ['core' => 'post_', 'meta' => 'meta_', 'tax' => 'tax_'],
        'user' => ['core' => 'user_', 'meta' => 'meta_'],
        'term' => ['core' => 'term_', 'meta' => 'meta_'],
    ];

    public function __construct(private readonly MappingTransforms $transforms)
    {
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax:  array<string, list<mixed>>,
     *   title: ?string,
     *   content: string,
     *   warnings: list<string>
     * }
     */
    public function preview(array $record, array $mapping, string $entityType): array
    {
        $buckets = $this->walkRules($record, $mapping, $entityType);

        return [
            'core'     => $buckets['core'],
            'meta'     => $buckets['meta'],
            'tax'      => $buckets['tax'],
            'title'    => $this->resolveTitle($record, $mapping),
            'content'  => $this->resolveContent($record, $mapping),
            'warnings' => $buckets['warnings'],
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    public function resolveTitle(array $record, array $mapping): ?string
    {
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_title' === $dest) {
                $value = $this->getValue($record, (string) $sourceField);

                return null === $value ? null : (string) $value;
            }
        }
        $titleSource = $mapping['title_source'] ?? null;
        if (is_string($titleSource) && '' !== $titleSource) {
            $value = $this->getValue($record, $titleSource);

            return null === $value ? null : (string) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    public function resolveContent(array $record, array $mapping): string
    {
        $template = $mapping['content_template'] ?? null;
        if (is_string($template) && '' !== $template) {
            return (string) preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
                function (array $m) use ($record): string {
                    $value = $this->getValue($record, $m[1]);

                    return null === $value ? '' : (string) $value;
                },
                $template,
            );
        }
        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            if ('post_content' === $dest) {
                $value = $this->getValue($record, (string) $sourceField);

                return null === $value ? '' : (string) $value;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   warnings: list<string>
     * }
     */
    public function walkRules(array $record, array $mapping, string $entityType): array
    {
        $prefixes = self::PREFIXES[$entityType] ?? self::PREFIXES['post'];
        $corePrefix = $prefixes['core'];
        $metaPrefix = $prefixes['meta'];
        $taxPrefix  = $prefixes['tax'] ?? null;

        $core = [];
        $meta = [];
        $tax  = [];
        $warnings = [];

        foreach ($mapping as $sourceField => $rule) {
            if (in_array($sourceField, self::RESERVED_KEYS, true)) {
                continue;
            }
            $dest = is_array($rule) ? (string) ($rule['field'] ?? '') : (string) $rule;
            $transformName = is_array($rule) ? (string) ($rule['transform'] ?? '') : '';

            if ('' === $dest || 'post_title' === $dest || 'post_content' === $dest) {
                continue;
            }

            $value = $this->getValue($record, (string) $sourceField);
            if ('' !== $transformName) {
                if (! $this->transforms->has($transformName)) {
                    $warnings[] = 'unknown_transform:' . $transformName;
                } else {
                    $value = $this->transforms->apply($transformName, $value);
                }
            }

            if (str_starts_with($dest, $corePrefix)) {
                $core[$dest] = $value;
                continue;
            }
            if (str_starts_with($dest, $metaPrefix)) {
                $meta[substr($dest, strlen($metaPrefix))] = $value;
                continue;
            }
            if (null !== $taxPrefix && str_starts_with($dest, $taxPrefix)) {
                $taxonomy = substr($dest, strlen($taxPrefix));
                $tax[$taxonomy] = is_array($value) ? array_values($value) : [$value];
                continue;
            }

            $warnings[] = 'unknown_destination:' . $dest;
        }

        return ['core' => $core, 'meta' => $meta, 'tax' => $tax, 'warnings' => $warnings];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getValue(array $record, string $path): mixed
    {
        if ('' === $path) {
            return null;
        }
        $node = $record;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}

// phpcs:enable
```

- [ ] **Step 4: Refactor `src/Importer/ImportEngine.php` to delegate**

Replace the class body's private helpers with delegation to `MappingPreviewer`. Keep the public `import()` API identical. Constructor stays the same (existing DI wiring is compatible).

Add near the top of the file (after the existing `use FluxImporter\Destination\DestinationPayload;` line):

```php
// (no new use — MappingPreviewer is in the same namespace)
```

Change the constructor body to instantiate `MappingPreviewer` from the injected transforms, then replace the three private methods with delegations:

```php
final class ImportEngine
{
    // Remove the private RESERVED_KEYS + PREFIXES constants — they moved to MappingPreviewer.

    private readonly MappingPreviewer $previewer;

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly DestinationFactory $destinations
    ) {
        $this->previewer = new MappingPreviewer($transforms);
    }

    // ...

    // Replace resolveTitle / resolveContent / walkRules bodies:

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveTitle(array $record, array $mapping): ?string
    {
        return $this->previewer->resolveTitle($record, $mapping);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $mapping
     */
    private function resolveContent(array $record, array $mapping): string
    {
        return $this->previewer->resolveContent($record, $mapping);
    }

    /**
     * @param  array<string, mixed> $record
     * @param  array<string, mixed> $mapping
     * @return array{
     *   core: array<string, mixed>,
     *   meta: array<string, mixed>,
     *   tax: array<string, list<mixed>>,
     *   warnings: list<string>
     * }
     */
    private function walkRules(array $record, array $mapping, string $entityType): array
    {
        return $this->previewer->walkRules($record, $mapping, $entityType);
    }

    // Remove private getValue — no longer needed here.
    // Keep resolveIdentityFields + composeIdentity (they're used by import() and reference RESERVED_KEYS).
```

`resolveIdentityFields` currently references `self::RESERVED_KEYS`. Update those references to `MappingPreviewer::RESERVED_KEYS`.

- [ ] **Step 5: Run MappingPreviewerTest to verify passes**

Run: `composer test -- --filter MappingPreviewerTest 2>&1 | tail -10`
Expected: `Tests: 11 passed`.

- [ ] **Step 6: Run ImportEngineTest to verify regression protection**

Run: `composer test -- --filter ImportEngineTest 2>&1 | tail -10`
Expected: existing suite still green.

- [ ] **Step 7: Full PHP suite + PHPStan + PHPCS**

Run: `composer test 2>&1 | tail -5` → 408 (baseline) + 11 (new) = 419 tests green. If you hit the term-importer integration flake known from Slice I, re-run once.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 8: Commit**

Write `/tmp/flux-commit-msg.txt` via the Write tool (NOT HEREDOC):

```
feat(slice-k): extract MappingPreviewer from ImportEngine

Adds public MappingPreviewer service that owns the mapping walk
(walkRules), title/content resolution, and the RESERVED_KEYS /
PREFIXES constants. ImportEngine delegates via the same
constructor-injected MappingTransforms — no public API change,
existing ImportEngineTest stays green. This is the single source
of truth that Task 4 (POST /preview-mapping) reuses so the wizard's
preview and real imports produce identical output.
```

```bash
git add src/Importer/MappingPreviewer.php src/Importer/ImportEngine.php tests/Unit/Importer/MappingPreviewerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `ImportersEndpoint` WRITABLE fix — TDD

Add `entity_type` to `ImportersEndpoint::WRITABLE`. Without this fix, the wizard's Slice H payload `entity_type: 'term'` is silently stripped and the row keeps the DB default `'post'` — publishing a term importer is impossible.

**Files:**
- Modify: `src/Api/Endpoints/ImportersEndpoint.php:20-23`
- Modify: `tests/Unit/Api/Endpoints/ImportersEndpointTest.php`

**Interfaces:**
- Consumes: nothing new.
- Produces: nothing new — behavior fix only. Task 15 (`useCreateImport` payload rewrite) depends on this fix so that `entity_type` top-level actually persists.

- [ ] **Step 1: Add the failing regression test**

Append to `tests/Unit/Api/Endpoints/ImportersEndpointTest.php` (inside the `ImportersEndpointTest` class, near the other `create` tests):

```php
public function test_create_persists_entity_type_when_provided(): void
{
    $req = new WP_REST_Request('POST', '');
    $req->set_param('name', 'Genres');
    $req->set_param('entity_type', 'term');
    $resp = $this->endpoint->create($req);
    self::assertInstanceOf(WP_REST_Response::class, $resp);
    $data = $resp->get_data()['data'];
    self::assertSame('term', $data['entity_type']);
}
```

- [ ] **Step 2: Run to verify failure**

Run: `composer test -- --filter test_create_persists_entity_type_when_provided 2>&1 | tail -10`
Expected: fails — `'post'` (default) returned instead of `'term'`, because `pickWritable()` strips `entity_type`.

- [ ] **Step 3: Add `entity_type` to WRITABLE in `src/Api/Endpoints/ImportersEndpoint.php`**

Locate lines 20-23:

```php
/** @var list<string> Fields that may be set on create/update (everything except server-managed cols). */
private const WRITABLE = [
    'name', 'source_type', 'source_config', 'field_mapping',
    'post_type', 'unique_field', 'status', 'settings',
];
```

Replace with:

```php
/** @var list<string> Fields that may be set on create/update (everything except server-managed cols). */
private const WRITABLE = [
    'name', 'source_type', 'source_config', 'field_mapping',
    'entity_type', 'post_type', 'unique_field', 'status', 'settings',
];
```

- [ ] **Step 4: Run to verify the regression test passes**

Run: `composer test -- --filter test_create_persists_entity_type_when_provided 2>&1 | tail -10`
Expected: `Tests: 1 passed`.

- [ ] **Step 5: Full PHP suite + PHPStan + PHPCS**

Run: `composer test 2>&1 | tail -5` → 420 tests green.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
fix(slice-k): allow entity_type on importer create/update

ImportersEndpoint::WRITABLE was stripping entity_type from the
request payload, so wizard payloads like {entity_type: 'term'}
silently landed as the DB default 'post'. Adds entity_type to the
writable list plus a regression test that POSTs a term importer
and asserts the entity_type persists to find().
```

```bash
git add src/Api/Endpoints/ImportersEndpoint.php tests/Unit/Api/Endpoints/ImportersEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `TransformsEndpoint` — TDD + DI wiring

New `GET /transforms` endpoint. Returns the list of transform names currently registered on the `MappingTransforms` instance (after the `flux_importer/mapping_transforms` filter has been applied). Enables the UI to surface third-party-registered transforms.

**Files:**
- Create: `src/Api/Endpoints/TransformsEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/TransformsEndpointTest.php`
- Modify: `src/Plugin.php` — bind + register.

**Interfaces:**
- Consumes: `MappingTransforms` (already registered in `src/Plugin.php:255`).
- Produces: HTTP endpoint `GET /flux-importer/v1/transforms` returning `{success: true, data: list<string>}`. Consumed by Task 6 (`useTransforms` JS hook).

- [ ] **Step 1: Add a public accessor to `MappingTransforms`**

`MappingTransforms` currently has `apply()` and `has()` but no way to list all names. We need `names(): list<string>`. Modify `src/Importer/MappingTransforms.php`:

Find the class body:

```php
final class MappingTransforms
{
    /** @var array<string, callable(mixed): mixed> */
    private array $registry;
```

Add near the top of the class (after the `has()` method or wherever methods live):

```php
    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_keys($this->registry));
    }
```

- [ ] **Step 2: Write the failing endpoint test**

`tests/Unit/Api/Endpoints/TransformsEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\TransformsEndpoint;
use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class TransformsEndpointTest extends TestCase
{
    private TransformsEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $this->endpoint = new TransformsEndpoint(new MappingTransforms());
    }

    public function test_register_registers_transforms_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/transforms', $routes);
    }

    public function test_handle_returns_seven_default_transforms(): void
    {
        $resp = $this->endpoint->handle(new WP_REST_Request('GET', ''));
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertIsArray($data);
        self::assertContains('trim', $data);
        self::assertContains('lowercase', $data);
        self::assertContains('uppercase', $data);
        self::assertContains('strip_tags', $data);
        self::assertContains('absint', $data);
        self::assertContains('intval', $data);
        self::assertContains('to_bool', $data);
        self::assertCount(7, $data);
    }

    public function test_handle_reflects_filter_added_transform(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['reverse'] = static fn (mixed $v): mixed => is_string($v) ? strrev((string) $v) : $v;

            return $defaults;
        };
        $endpoint = new TransformsEndpoint(new MappingTransforms());
        $data = $endpoint->handle(new WP_REST_Request('GET', ''))->get_data()['data'];
        self::assertContains('reverse', $data);
    }
}
```

- [ ] **Step 3: Run to verify failure**

Run: `composer test -- --filter TransformsEndpointTest 2>&1 | tail -10`
Expected: `Class "FluxImporter\Api\Endpoints\TransformsEndpoint" not found`.

- [ ] **Step 4: Implement `src/Api/Endpoints/TransformsEndpoint.php`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Importer\MappingTransforms;
use WP_REST_Request;
use WP_REST_Response;

final class TransformsEndpoint extends BaseEndpoint
{
    public function __construct(private readonly MappingTransforms $transforms)
    {
    }

    public function register(): void
    {
        $this->registerRoute('transforms', ['methods' => 'GET', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success($this->transforms->names());
    }
}
```

- [ ] **Step 5: Wire into `src/Plugin.php`**

Add a container binding directly after the `FilterRecordsEndpoint` binding (around line 240). Find:

```php
$this->container->set(
    \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
    static fn (Container $c): \FluxImporter\Api\Endpoints\FilterRecordsEndpoint =>
        new \FluxImporter\Api\Endpoints\FilterRecordsEndpoint(
            $c->get(\FluxImporter\Api\Services\RecordFilter::class),
        ),
);
```

Add immediately after:

```php
$this->container->set(
    \FluxImporter\Api\Endpoints\TransformsEndpoint::class,
    static fn (Container $c): \FluxImporter\Api\Endpoints\TransformsEndpoint =>
        new \FluxImporter\Api\Endpoints\TransformsEndpoint(
            $c->get(\FluxImporter\Importer\MappingTransforms::class),
        ),
);
```

Then find the `$endpoints = [ ... ]` array (currently around line 358) and add `TransformsEndpoint::class` to the list (position doesn't matter, but keep it near `FilterRecordsEndpoint::class` for readability):

```php
$endpoints = [
    \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
    \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
    \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
    \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
    \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
    \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
    \FluxImporter\Api\Endpoints\TransformsEndpoint::class,
    \FluxImporter\Api\Endpoints\PrepareImportEndpoint::class,
    \FluxImporter\Api\Endpoints\ProcessImportEndpoint::class,
    \FluxImporter\Api\Endpoints\ImportControlEndpoint::class,
    \FluxImporter\Api\Endpoints\ImportStatusEndpoint::class,
    \FluxImporter\Api\Endpoints\DestinationEndpoint::class,
];
```

- [ ] **Step 6: Run to verify passes**

Run: `composer test -- --filter TransformsEndpointTest 2>&1 | tail -10`
Expected: `Tests: 3 passed`.

- [ ] **Step 7: Full PHP suite + PHPStan + PHPCS**

Run: `composer test 2>&1 | tail -5` → 423 tests green.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 8: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add GET /transforms endpoint

New read-only endpoint returns the list of transform names
currently registered on MappingTransforms. Reflects the
flux_importer/mapping_transforms filter so third-party additions
appear automatically in the wizard's transforms dropdown. Adds
MappingTransforms::names() as the shared accessor.
```

```bash
git add src/Api/Endpoints/TransformsEndpoint.php src/Importer/MappingTransforms.php src/Plugin.php tests/Unit/Api/Endpoints/TransformsEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: `PreviewMappingEndpoint` — TDD + DI wiring

New `POST /preview-mapping` endpoint. Uses the same fetch pipeline as `PreviewRecordsEndpoint` (`FileResolver` → `SourceFactory` → optional `RecordFilter`), then applies `MappingPreviewer::preview()` per record. Response: list of `{record, mapped}`.

**Files:**
- Create: `src/Api/Endpoints/PreviewMappingEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/PreviewMappingEndpointTest.php`
- Modify: `src/Plugin.php` — bind + register.

**Interfaces:**
- Consumes: `SourceFactory`, `FileResolver`, `RecordFilter`, `MappingPreviewer` (from Task 1).
- Produces: HTTP endpoint `POST /flux-importer/v1/preview-mapping` returning `{success: true, data: list<{record, mapped}>}`. Consumed by Task 7 (`useMappingPreview` JS hook).

- [ ] **Step 1: Write the failing endpoint test**

`tests/Unit/Api/Endpoints/PreviewMappingEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PreviewMappingEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewMappingEndpointTest extends TestCase
{
    private FileRepository $files;
    private PreviewMappingEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        global $wpdb;
        $wpdb = new \wpdb();
        $this->files = new FileRepository($wpdb);
        $this->endpoint = new PreviewMappingEndpoint(
            new SourceFactory(),
            new FileResolver($this->files),
            new RecordFilter(),
            new MappingPreviewer(new MappingTransforms()),
        );
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_register_registers_preview_mapping_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/preview-mapping', $routes);
    }

    public function test_handle_returns_mapped_records_from_file_source(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,Alice\n2,Bob\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', [
            'file_id'   => $fileId,
            'file_type' => 'csv',
        ]);
        $req->set_param('mapping', [
            'title_source' => 'name',
            'name' => 'post_title',
            'id'   => 'meta_external_id',
        ]);
        $req->set_param('entity_type', 'post');
        $req->set_param('limit', 3);

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertCount(2, $data);
        self::assertSame(['id' => '1', 'name' => 'Alice'], $data[0]['record']);
        self::assertSame('Alice', $data[0]['mapped']['title']);
        self::assertSame(['post_title' => 'Alice'], $data[0]['mapped']['core']);
        self::assertSame(['external_id' => '1'], $data[0]['mapped']['meta']);
        self::assertSame([], $data[0]['mapped']['warnings']);
    }

    public function test_handle_applies_filters_before_mapping(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name,status\n1,A,pub\n2,B,draft\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', [
            'file_id'   => $fileId,
            'file_type' => 'csv',
        ]);
        $req->set_param('filters', [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
        ]);
        $req->set_param('filter_logic', 'AND');
        $req->set_param('mapping', [
            'title_source' => 'name',
            'name' => 'post_title',
        ]);
        $req->set_param('entity_type', 'post');

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(1, $data);
        self::assertSame('A', $data[0]['mapped']['title']);
    }

    public function test_handle_caps_limit_at_ten(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id\n1\n2\n3\n4\n5\n6\n7\n8\n9\n10\n11\n12\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => $fileId, 'file_type' => 'csv']);
        $req->set_param('mapping', ['title_source' => 'id', 'id' => 'post_title']);
        $req->set_param('entity_type', 'post');
        $req->set_param('limit', 999);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(10, $data);
    }

    public function test_handle_returns_422_when_source_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('mapping', ['x' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_mapping_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => 1, 'file_type' => 'csv']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('mapping_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_entity_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => 1, 'file_type' => 'csv']);
        $req->set_param('mapping', ['x' => 'post_title']);

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('entity_type_required', $resp->get_error_code());
    }

    public function test_handle_returns_404_when_source_type_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'nope');
        $req->set_param('source_config', []);
        $req->set_param('mapping', ['x' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('unknown_type', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `composer test -- --filter PreviewMappingEndpointTest 2>&1 | tail -10`
Expected: `Class "FluxImporter\Api\Endpoints\PreviewMappingEndpoint" not found`.

- [ ] **Step 3: Implement `src/Api/Endpoints/PreviewMappingEndpoint.php`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Storage\FileResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewMappingEndpoint extends BaseEndpoint
{
    private const DEFAULT_LIMIT = 3;
    private const MAX_LIMIT = 10;

    public function __construct(
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly RecordFilter $filter,
        private readonly MappingPreviewer $previewer
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('preview-mapping', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('source_type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "source_type" field is required', 422);
        }

        $mapping = $request->get_param('mapping');
        if (! is_array($mapping) || [] === $mapping) {
            return $this->error('mapping_required', 'The "mapping" field is required', 422);
        }

        $entityType = (string) ($request->get_param('entity_type') ?? '');
        if ('' === $entityType) {
            return $this->error('entity_type_required', 'The "entity_type" field is required', 422);
        }

        $config = (array) ($request->get_param('source_config') ?? []);
        $limit = min((int) ($request->get_param('limit') ?? self::DEFAULT_LIMIT), self::MAX_LIMIT);
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }

        try {
            $config = $this->resolver->resolve($config);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        try {
            $source = $this->factory->create($type, $config);
        } catch (SourceFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        $records = $source->fetch();

        $filters = $request->get_param('filters');
        if (is_array($filters) && array_is_list($filters) && [] !== $filters) {
            $logic = (string) ($request->get_param('filter_logic') ?? 'AND');
            /** @var list<array<string, mixed>> $filters */
            /** @var list<array<array-key, mixed>> $records */
            $records = $this->filter->apply($records, $filters, $logic);
        }

        $records = array_slice($records, 0, $limit);

        $out = [];
        foreach ($records as $record) {
            /** @var array<string, mixed> $record */
            $out[] = [
                'record' => $record,
                'mapped' => $this->previewer->preview($record, $mapping, $entityType),
            ];
        }

        return $this->success($out);
    }
}
```

- [ ] **Step 4: Wire into `src/Plugin.php`**

Add container binding after the `TransformsEndpoint` binding from Task 3:

```php
$this->container->set(
    \FluxImporter\Api\Endpoints\PreviewMappingEndpoint::class,
    static fn (Container $c): \FluxImporter\Api\Endpoints\PreviewMappingEndpoint =>
        new \FluxImporter\Api\Endpoints\PreviewMappingEndpoint(
            $c->get(SourceFactory::class),
            $c->get(\FluxImporter\Storage\FileResolver::class),
            $c->get(\FluxImporter\Api\Services\RecordFilter::class),
            new \FluxImporter\Importer\MappingPreviewer(
                $c->get(\FluxImporter\Importer\MappingTransforms::class)
            ),
        ),
);
```

(Constructing `MappingPreviewer` inline is fine — it's cheap and there's no reason to add a container-level singleton for it.)

Add to the `$endpoints = [ ... ]` array (near `TransformsEndpoint`):

```php
\FluxImporter\Api\Endpoints\TransformsEndpoint::class,
\FluxImporter\Api\Endpoints\PreviewMappingEndpoint::class,
```

- [ ] **Step 5: Run to verify passes**

Run: `composer test -- --filter PreviewMappingEndpointTest 2>&1 | tail -15`
Expected: `Tests: 7 passed`.

- [ ] **Step 6: Full PHP suite + PHPStan + PHPCS**

Run: `composer test 2>&1 | tail -5` → 430 tests green.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add POST /preview-mapping endpoint

New endpoint reuses the PreviewRecordsEndpoint fetch pipeline
(FileResolver → SourceFactory → optional RecordFilter) then runs
each record through MappingPreviewer::preview() to produce
{record, mapped} pairs. Default limit 3, max 10. Errors: 422 for
missing source_type / mapping / entity_type, 404 for unknown
source type. Consumed by the wizard's Step 5 live preview.
```

```bash
git add src/Api/Endpoints/PreviewMappingEndpoint.php src/Plugin.php tests/Unit/Api/Endpoints/PreviewMappingEndpointTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: `useSourceFields` hook — TDD

Fetches a 25-record sample via `POST /preview-records`, flattens each record's leaf paths to dotted keys, deduplicates, sorts. Slice H cancellation pattern.

**Files:**
- Create: `assets/admin/js/shared/useSourceFields.js`
- Create: `assets/admin/js/__tests__/useSourceFields.test.js`

**Interfaces:**
- Consumes: `restClient.post('preview-records', ...)`.
- Produces: `useSourceFields(sourceConfig, filters, filterLogic) → { fields: string[], isLoading: boolean, error: object|null }`. Consumed by Tasks 8, 12, 14, 17.

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useSourceFields.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useSourceFields } from '../shared/useSourceFields.js';

describe( 'useSourceFields', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts with empty fields and no error', () => {
		restClient.post.mockResolvedValue( [] );
		const { result } = renderHook( () =>
			useSourceFields( { type: '' }, [], 'AND' )
		);
		expect( result.current.fields ).toEqual( [] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'does not fetch when sourceConfig has no type', async () => {
		renderHook( () => useSourceFields( { type: '' }, [], 'AND' ) );
		expect( restClient.post ).not.toHaveBeenCalled();
	} );

	it( 'POSTs preview-records with limit=25 when sourceConfig is runnable', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, title: 'a' } ] );
		renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( restClient.post ).toHaveBeenCalledWith( 'preview-records', {
				type: 'api',
				config: { type: 'api', url: 'https://x' },
				limit: 25,
				filters: [],
				filter_logic: 'AND',
			} )
		);
	} );

	it( 'flattens plain scalars to top-level keys', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, name: 'a' } ] );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'id', 'name' ] )
		);
	} );

	it( 'flattens nested objects with dot-joined paths', async () => {
		restClient.post.mockResolvedValue( [
			{ id: 1, author: { name: 'Ada', email: 'a@x' } },
		] );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [
				'author.email',
				'author.name',
				'id',
			] )
		);
	} );

	it( 'flattens list-of-scalars to a single parent key', async () => {
		restClient.post.mockResolvedValue( [
			{ id: 1, tags: [ 'a', 'b' ] },
		] );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'id', 'tags' ] )
		);
	} );

	it( 'flattens list-of-objects with []. syntax', async () => {
		restClient.post.mockResolvedValue( [
			{
				id: 1,
				items: [
					{ sku: 'A', qty: 1 },
					{ sku: 'B', qty: 2 },
				],
			},
		] );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [
				'id',
				'items[].qty',
				'items[].sku',
			] )
		);
	} );

	it( 'deduplicates fields across multiple records', async () => {
		restClient.post.mockResolvedValue( [
			{ a: 1, b: 2 },
			{ a: 3, c: 4 },
		] );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'a', 'b', 'c' ] )
		);
	} );

	it( 'exposes error and empty fields on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'bad',
			message: 'boom',
			status: 500,
		} );
		const { result } = renderHook( () =>
			useSourceFields(
				{ type: 'api', url: 'https://x' },
				[],
				'AND'
			)
		);
		await waitFor( () => expect( result.current.error ).not.toBeNull() );
		expect( result.current.fields ).toEqual( [] );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useSourceFields 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useSourceFields.js`**

```js
import { useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

function isRunnable( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( type === 'api' ) {
		return !! sourceConfig.url;
	}
	if ( type === 'file' ) {
		return !! sourceConfig.file_id;
	}
	return false;
}

function collectPaths( node, prefix, out ) {
	if ( node === null || node === undefined ) {
		out.add( prefix || '' );
		return;
	}
	if ( Array.isArray( node ) ) {
		if ( node.length === 0 ) {
			out.add( prefix );
			return;
		}
		const anyObject = node.some(
			( item ) =>
				item !== null &&
				typeof item === 'object' &&
				! Array.isArray( item )
		);
		if ( anyObject ) {
			node.forEach( ( item ) => {
				collectPaths( item, `${ prefix }[]`, out );
			} );
			return;
		}
		out.add( prefix );
		return;
	}
	if ( typeof node === 'object' ) {
		const keys = Object.keys( node );
		if ( keys.length === 0 ) {
			out.add( prefix );
			return;
		}
		keys.forEach( ( key ) => {
			const next = prefix ? `${ prefix }.${ key }` : key;
			collectPaths( node[ key ], next, out );
		} );
		return;
	}
	out.add( prefix );
}

export function useSourceFields( sourceConfig, filters, filterLogic ) {
	const [ fields, setFields ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	useEffect( () => {
		if ( ! isRunnable( sourceConfig ) ) {
			return;
		}
		setIsLoading( true );
		setError( null );
		( async () => {
			try {
				const response = await restClient.post( 'preview-records', {
					type: sourceConfig.type,
					config: sourceConfig,
					limit: 25,
					filters,
					filter_logic: filterLogic,
				} );
				if ( cancelledRef.current ) {
					return;
				}
				const records = Array.isArray( response )
					? response
					: Array.isArray( response?.records )
						? response.records
						: [];
				const set = new Set();
				records.forEach( ( record ) =>
					collectPaths( record, '', set )
				);
				const sorted = Array.from( set )
					.filter( ( path ) => path !== '' )
					.sort();
				setFields( sorted );
			} catch ( err ) {
				if ( cancelledRef.current ) {
					return;
				}
				setError( err );
				setFields( [] );
			} finally {
				if ( ! cancelledRef.current ) {
					setIsLoading( false );
				}
			}
		} )();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		sourceConfig?.type,
		sourceConfig?.url,
		sourceConfig?.file_id,
		JSON.stringify( filters ),
		filterLogic,
	] );

	return { fields, isLoading, error };
}
```

The two nested-ternary conditionals must be refactored to `if / else if / else` if ESLint's `no-nested-ternary` flags them. The `records = ...` chain is small enough that it usually passes, but if not, split it:

```js
let records = [];
if ( Array.isArray( response ) ) {
    records = response;
} else if ( Array.isArray( response?.records ) ) {
    records = response.records;
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useSourceFields 2>&1 | tail -15`
Expected: `Tests: 9 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 184 + 9 = 193 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (use `-- --fix` if Prettier wants reflow).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add useSourceFields hook

Fetches a 25-record sample via POST /preview-records (passing
current filters + filter_logic through so field discovery matches
the filtered set the user will actually import). Flattens each
record's leaf paths — plain scalars → key, nested objects →
'a.b' dotted, list of scalars → parent key, list of objects →
'items[].sku'. Sorts and dedupes the union across all sampled
records. Slice H cancellation pattern.
```

```bash
git add assets/admin/js/shared/useSourceFields.js assets/admin/js/__tests__/useSourceFields.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `useTransforms` hook — TDD

GET `/transforms` once on mount; returns `{ transforms, isLoading, error }`. Slice H cancellation pattern.

**Files:**
- Create: `assets/admin/js/shared/useTransforms.js`
- Create: `assets/admin/js/__tests__/useTransforms.test.js`

**Interfaces:**
- Consumes: `restClient.get('transforms')`.
- Produces: `useTransforms() → { transforms: string[], isLoading: boolean, error: object|null }`. Consumed by Task 10 (`MappingRuleRow`) via prop-drilling from Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useTransforms.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTransforms } from '../shared/useTransforms.js';

describe( 'useTransforms', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'GETs /transforms and stores the list', async () => {
		restClient.get.mockResolvedValue( [ 'trim', 'lowercase' ] );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () =>
			expect( result.current.transforms ).toEqual( [ 'trim', 'lowercase' ] )
		);
		expect( restClient.get ).toHaveBeenCalledWith( 'transforms' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'starts loading and finishes with isLoading false', async () => {
		restClient.get.mockResolvedValue( [] );
		const { result } = renderHook( () => useTransforms() );
		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
	} );

	it( 'exposes error on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'boom',
			message: 'server down',
			status: 500,
		} );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () => expect( result.current.error ).not.toBeNull() );
		expect( result.current.transforms ).toEqual( [] );
	} );

	it( 'falls back to [] when response is not an array', async () => {
		restClient.get.mockResolvedValue( { not: 'an-array' } );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.transforms ).toEqual( [] );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useTransforms 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useTransforms.js`**

```js
import { useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useTransforms() {
	const [ transforms, setTransforms ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		( async () => {
			try {
				const response = await restClient.get( 'transforms' );
				if ( cancelledRef.current ) {
					return;
				}
				setTransforms( Array.isArray( response ) ? response : [] );
			} catch ( err ) {
				if ( cancelledRef.current ) {
					return;
				}
				setError( err );
				setTransforms( [] );
			} finally {
				if ( ! cancelledRef.current ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	return { transforms, isLoading, error };
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useTransforms 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 197 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add useTransforms hook

GETs /transforms on mount and returns {transforms, isLoading,
error}. Slice H cancellation pattern. Non-array response falls
back to []. Consumers can safely fall back to a hard-coded default
list on error since the endpoint is a UX enrichment, not required
for mapping to work.
```

```bash
git add assets/admin/js/shared/useTransforms.js assets/admin/js/__tests__/useTransforms.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `useMappingPreview` hook — TDD

Lazy POST to `/preview-mapping`. Returns `{ preview, isLoading, error, run }`. `run()` is idempotent — the newest call wins. Slice H cancellation pattern.

**Files:**
- Create: `assets/admin/js/shared/useMappingPreview.js`
- Create: `assets/admin/js/__tests__/useMappingPreview.test.js`

**Interfaces:**
- Consumes: `restClient.post('preview-mapping', payload)`.
- Produces: `useMappingPreview() → { preview: Array, isLoading: boolean, error: object|null, run(payload): Promise<void> }` where preview items are `{ record, mapped: {core, meta, tax, title, content, warnings} }`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useMappingPreview.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useMappingPreview } from '../shared/useMappingPreview.js';

describe( 'useMappingPreview', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty preview', () => {
		const { result } = renderHook( () => useMappingPreview() );
		expect( result.current.preview ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to preview-mapping with the full payload', async () => {
		restClient.post.mockResolvedValue( [
			{ record: { a: 1 }, mapped: { core: { post_title: 'x' } } },
		] );
		const { result } = renderHook( () => useMappingPreview() );

		await act( async () => {
			await result.current.run( {
				source_type: 'api',
				source_config: { type: 'api', url: 'https://x' },
				filters: [],
				filter_logic: 'AND',
				mapping: { title_source: 'a', a: 'post_title' },
				entity_type: 'post',
				limit: 3,
			} );
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'preview-mapping', {
			source_type: 'api',
			source_config: { type: 'api', url: 'https://x' },
			filters: [],
			filter_logic: 'AND',
			mapping: { title_source: 'a', a: 'post_title' },
			entity_type: 'post',
			limit: 3,
		} );
		expect( result.current.preview ).toEqual( [
			{ record: { a: 1 }, mapped: { core: { post_title: 'x' } } },
		] );
	} );

	it( 'sets isLoading during the call', async () => {
		let resolveFn;
		restClient.post.mockReturnValue(
			new Promise( ( res ) => {
				resolveFn = res;
			} )
		);
		const { result } = renderHook( () => useMappingPreview() );
		act( () => {
			result.current.run( {} );
		} );
		expect( result.current.isLoading ).toBe( true );
		await act( async () => {
			resolveFn( [] );
		} );
		expect( result.current.isLoading ).toBe( false );
	} );

	it( 'idempotent run(): newest call wins', async () => {
		let resolveFirst;
		let resolveSecond;
		restClient.post
			.mockReturnValueOnce(
				new Promise( ( res ) => {
					resolveFirst = res;
				} )
			)
			.mockReturnValueOnce(
				new Promise( ( res ) => {
					resolveSecond = res;
				} )
			);
		const { result } = renderHook( () => useMappingPreview() );

		act( () => {
			result.current.run( { seq: 1 } );
		} );
		act( () => {
			result.current.run( { seq: 2 } );
		} );
		await act( async () => {
			resolveSecond( [ { record: { seq: 2 }, mapped: {} } ] );
		} );
		await act( async () => {
			resolveFirst( [ { record: { seq: 1 }, mapped: {} } ] );
		} );

		await waitFor( () =>
			expect( result.current.preview ).toEqual( [
				{ record: { seq: 2 }, mapped: {} },
			] )
		);
	} );

	it( 'exposes error and clears preview on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'boom',
			message: 'server down',
			status: 500,
		} );
		const { result } = renderHook( () => useMappingPreview() );
		await act( async () => {
			await result.current.run( {} );
		} );
		expect( result.current.error ).not.toBeNull();
		expect( result.current.preview ).toEqual( [] );
	} );

	it( 'falls back to [] when response is not an array', async () => {
		restClient.post.mockResolvedValue( null );
		const { result } = renderHook( () => useMappingPreview() );
		await act( async () => {
			await result.current.run( {} );
		} );
		expect( result.current.preview ).toEqual( [] );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useMappingPreview 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/shared/useMappingPreview.js`**

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useMappingPreview() {
	const [ preview, setPreview ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );
	const sequenceRef = useRef( 0 );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( payload ) => {
		sequenceRef.current += 1;
		const mySeq = sequenceRef.current;
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post( 'preview-mapping', payload );
			if ( cancelledRef.current || mySeq !== sequenceRef.current ) {
				return;
			}
			setPreview( Array.isArray( response ) ? response : [] );
		} catch ( err ) {
			if ( cancelledRef.current || mySeq !== sequenceRef.current ) {
				return;
			}
			setError( err );
			setPreview( [] );
		} finally {
			if ( ! cancelledRef.current && mySeq === sequenceRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { preview, isLoading, error, run };
}
```

The `sequenceRef` implements newest-call-wins: every `run()` bumps the counter and captures its own value; only the callback whose captured value still matches the counter is allowed to mutate state. Prior in-flight calls become no-ops.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useMappingPreview 2>&1 | tail -15`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 203 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add useMappingPreview hook

Lazy POST to /preview-mapping. Returns {preview, isLoading, error,
run(payload)}. Adds a sequenceRef counter on top of the Slice H
cancellation pattern so newest-call-wins when the debounce in
MappingStep fires again before the previous request resolves —
stale responses become no-ops. Non-array responses fall back to
[].
```

```bash
git add assets/admin/js/shared/useMappingPreview.js assets/admin/js/__tests__/useMappingPreview.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `SourceFieldPicker` component — TDD

Reusable `<select>` bound to a source-field path. Renders discovered fields as `<option>`s. Fully controlled: `{value, onChange, fields, disabled, id}`. If `fields` is empty, the select is disabled.

**Files:**
- Create: `assets/admin/js/create-import/components/SourceFieldPicker.jsx`
- Create: `assets/admin/js/__tests__/SourceFieldPicker.test.jsx`

**Interfaces:**
- Consumes: nothing new.
- Produces: `<SourceFieldPicker value={string} onChange={(next: string) => void} fields={string[]} disabled?={boolean} id?={string} placeholder?={string} />`. Consumed by Tasks 10, 12, 14, 17.

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/SourceFieldPicker.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { SourceFieldPicker } from '../create-import/components/SourceFieldPicker.jsx';

describe( 'SourceFieldPicker', () => {
	it( 'renders one <option> per field plus a placeholder option', () => {
		render(
			<SourceFieldPicker
				value=""
				onChange={ () => {} }
				fields={ [ 'id', 'title', 'author.name' ] }
			/>
		);
		const select = screen.getByRole( 'combobox' );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ '', 'id', 'title', 'author.name' ] );
	} );

	it( 'reflects the current value', () => {
		render(
			<SourceFieldPicker
				value="title"
				onChange={ () => {} }
				fields={ [ 'id', 'title' ] }
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toHaveValue( 'title' );
	} );

	it( 'fires onChange with the raw string', () => {
		const onChange = jest.fn();
		render(
			<SourceFieldPicker
				value=""
				onChange={ onChange }
				fields={ [ 'id', 'title' ] }
			/>
		);
		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'title' );
	} );

	it( 'disables the select when fields is empty', () => {
		render(
			<SourceFieldPicker
				value=""
				onChange={ () => {} }
				fields={ [] }
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );

	it( 'disables when disabled prop is true', () => {
		render(
			<SourceFieldPicker
				value=""
				onChange={ () => {} }
				fields={ [ 'id' ] }
				disabled
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- SourceFieldPicker 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/SourceFieldPicker.jsx`**

```jsx
import { __ } from '@wordpress/i18n';

export function SourceFieldPicker( {
	value,
	onChange,
	fields,
	disabled,
	id,
	placeholder,
} ) {
	const empty = ! Array.isArray( fields ) || fields.length === 0;
	const placeholderLabel =
		placeholder ?? __( '— select a source field —', 'flux-importer' );

	return (
		<select
			id={ id }
			value={ value }
			onChange={ ( e ) => onChange( e.target.value ) }
			disabled={ disabled || empty }
			className="block w-full rounded border border-gray-300 px-3 py-2"
		>
			<option value="">{ placeholderLabel }</option>
			{ ( fields ?? [] ).map( ( field ) => (
				<option key={ field } value={ field }>
					{ field }
				</option>
			) ) }
		</select>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- SourceFieldPicker 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 208 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add SourceFieldPicker component

Reusable <select> bound to a source-field path. Fully controlled
via {value, onChange, fields, disabled, id, placeholder}. Auto-
disables when fields is empty so the row editor doesn't render
selects that can't be interacted with. Consumed by mapping rows,
title-source picker, and unique-fields picker.
```

```bash
git add assets/admin/js/create-import/components/SourceFieldPicker.jsx assets/admin/js/__tests__/SourceFieldPicker.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: `DestinationFieldPicker` component — TDD

Two-part control emitting a single prefixed destination string (`post_title`, `meta_sku`, `tax_category`, etc.). Kind `<select>` (Core / Custom meta / Taxonomy) + secondary control depending on kind. Taxonomy option is only shown when `entityType === 'post'`.

**Files:**
- Create: `assets/admin/js/create-import/components/DestinationFieldPicker.jsx`
- Create: `assets/admin/js/__tests__/DestinationFieldPicker.test.jsx`

**Interfaces:**
- Consumes: `useTaxonomies` (existing shared hook from Slice H).
- Produces: `<DestinationFieldPicker value={string} onChange={(next: string) => void} entityType={'post'|'user'|'term'} postType={string} id?={string} />` emitting a prefixed destination string. Consumed by Task 10 (`MappingRuleRow`).

- [ ] **Step 1: Check existing `useTaxonomies` shape**

Read `assets/admin/js/shared/useTaxonomies.js` to confirm return shape. Expected: `{ taxonomies, isLoading, error }` where each taxonomy is `{ slug, label }`.

Run: `cat assets/admin/js/shared/useTaxonomies.js` — verify the returned array shape and adjust the DestinationFieldPicker's taxonomy render below if the field is `name` instead of `slug`.

- [ ] **Step 2: Write the failing test**

`assets/admin/js/__tests__/DestinationFieldPicker.test.jsx`:

```jsx
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { useTaxonomies } from '../shared/useTaxonomies.js';
import { DestinationFieldPicker } from '../create-import/components/DestinationFieldPicker.jsx';

describe( 'DestinationFieldPicker', () => {
	beforeEach( () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{ slug: 'category', label: 'Categories' },
				{ slug: 'post_tag', label: 'Tags' },
			],
			isLoading: false,
			error: null,
		} );
	} );

	it( 'renders kind select with Core / Custom meta / Taxonomy for post entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		const kind = screen.getByLabelText( /kind/i );
		const options = Array.from( kind.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ 'core', 'meta', 'tax' ] );
	} );

	it( 'omits Taxonomy option for user entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="user"
				postType=""
			/>
		);
		const kind = screen.getByLabelText( /kind/i );
		const options = Array.from( kind.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ 'core', 'meta' ] );
	} );

	it( 'renders post core fields for post entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		const core = screen.getByLabelText( /core field/i );
		const options = Array.from( core.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'post_title' );
		expect( options ).toContain( 'post_content' );
		expect( options ).toContain( 'post_status' );
	} );

	it( 'renders user core fields for user entity', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="user"
				postType=""
			/>
		);
		const core = screen.getByLabelText( /core field/i );
		const options = Array.from( core.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'user_login' );
		expect( options ).toContain( 'user_email' );
	} );

	it( 'emits prefixed core value on core field change', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /core field/i ), {
			target: { value: 'post_title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'post_title' );
	} );

	it( 'switching kind to meta reveals the free-input meta key', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'meta' },
		} );
		expect( screen.getByLabelText( /meta key/i ) ).toBeInTheDocument();
	} );

	it( 'typing a meta key emits meta_-prefixed value', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'meta' },
		} );
		fireEvent.change( screen.getByLabelText( /meta key/i ), {
			target: { value: 'sku' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'meta_sku' );
	} );

	it( 'switching kind to tax reveals taxonomy select with post taxonomies', () => {
		render(
			<DestinationFieldPicker
				value=""
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'tax' },
		} );
		const tax = screen.getByLabelText( /taxonomy/i );
		const options = Array.from( tax.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toContain( 'category' );
		expect( options ).toContain( 'post_tag' );
	} );

	it( 'picking a taxonomy emits tax_-prefixed value', () => {
		const onChange = jest.fn();
		render(
			<DestinationFieldPicker
				value=""
				onChange={ onChange }
				entityType="post"
				postType="post"
			/>
		);
		fireEvent.change( screen.getByLabelText( /kind/i ), {
			target: { value: 'tax' },
		} );
		fireEvent.change( screen.getByLabelText( /taxonomy/i ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'tax_category' );
	} );

	it( 'parses meta_ prefix in value to select meta kind', () => {
		render(
			<DestinationFieldPicker
				value="meta_sku"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'meta' );
		expect( screen.getByLabelText( /meta key/i ) ).toHaveValue( 'sku' );
	} );

	it( 'parses tax_ prefix in value to select tax kind', () => {
		render(
			<DestinationFieldPicker
				value="tax_category"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'tax' );
		expect( screen.getByLabelText( /taxonomy/i ) ).toHaveValue( 'category' );
	} );

	it( 'parses core prefix in value to select core kind', () => {
		render(
			<DestinationFieldPicker
				value="post_title"
				onChange={ () => {} }
				entityType="post"
				postType="post"
			/>
		);
		expect( screen.getByLabelText( /kind/i ) ).toHaveValue( 'core' );
		expect( screen.getByLabelText( /core field/i ) ).toHaveValue(
			'post_title'
		);
	} );
} );
```

- [ ] **Step 3: Run to verify failure**

Run: `nvm use 20 && npm test -- DestinationFieldPicker 2>&1 | tail -15`
Expected: `Cannot find module`.

- [ ] **Step 4: Implement `assets/admin/js/create-import/components/DestinationFieldPicker.jsx`**

```jsx
import { useId, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useTaxonomies } from '../../shared/useTaxonomies.js';

const ENTITY_CORE_FIELDS = {
	post: [
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_date',
		'post_author',
		'post_name',
	],
	user: [
		'user_login',
		'user_email',
		'user_pass',
		'user_url',
		'user_registered',
		'display_name',
	],
	term: [ 'term_name', 'term_slug', 'term_description' ],
};

const CORE_PREFIX = { post: 'post_', user: 'user_', term: 'term_' };
const META_PREFIX = 'meta_';
const TAX_PREFIX = 'tax_';

function parseValue( value, entityType ) {
	const corePrefix = CORE_PREFIX[ entityType ] ?? 'post_';
	if ( typeof value !== 'string' || value === '' ) {
		return { kind: 'core', core: '', metaKey: '', tax: '' };
	}
	if ( value.startsWith( TAX_PREFIX ) ) {
		return {
			kind: 'tax',
			core: '',
			metaKey: '',
			tax: value.slice( TAX_PREFIX.length ),
		};
	}
	if ( value.startsWith( META_PREFIX ) ) {
		return {
			kind: 'meta',
			core: '',
			metaKey: value.slice( META_PREFIX.length ),
			tax: '',
		};
	}
	if ( value.startsWith( corePrefix ) ) {
		return { kind: 'core', core: value, metaKey: '', tax: '' };
	}
	return { kind: 'core', core: '', metaKey: '', tax: '' };
}

export function DestinationFieldPicker( {
	value,
	onChange,
	entityType,
	postType,
	id,
} ) {
	const kindId = useId();
	const coreId = useId();
	const metaId = useId();
	const taxId = useId();

	const parsed = useMemo(
		() => parseValue( value, entityType ),
		[ value, entityType ]
	);
	const [ kind, setKind ] = useState( parsed.kind );
	const [ metaKey, setMetaKey ] = useState( parsed.metaKey );

	const currentKind = kind ?? parsed.kind;
	const currentMetaKey =
		currentKind === 'meta' ? metaKey || parsed.metaKey : '';

	const coreFields = ENTITY_CORE_FIELDS[ entityType ] ?? [];
	const { taxonomies } = useTaxonomies( postType );

	const emitCore = ( next ) => onChange( next );
	const emitMeta = ( next ) =>
		onChange( next ? META_PREFIX + next : '' );
	const emitTax = ( next ) =>
		onChange( next ? TAX_PREFIX + next : '' );

	return (
		<div className="flex flex-col gap-2 sm:flex-row">
			<div className="sm:w-40">
				<label
					htmlFor={ id ?? kindId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Kind', 'flux-importer' ) }
				</label>
				<select
					id={ id ?? kindId }
					value={ currentKind }
					onChange={ ( e ) => setKind( e.target.value ) }
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					<option value="core">{ __( 'Core', 'flux-importer' ) }</option>
					<option value="meta">
						{ __( 'Custom meta', 'flux-importer' ) }
					</option>
					{ entityType === 'post' && (
						<option value="tax">
							{ __( 'Taxonomy', 'flux-importer' ) }
						</option>
					) }
				</select>
			</div>

			{ currentKind === 'core' && (
				<div className="flex-1">
					<label
						htmlFor={ coreId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Core field', 'flux-importer' ) }
					</label>
					<select
						id={ coreId }
						value={ parsed.core }
						onChange={ ( e ) => emitCore( e.target.value ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					>
						<option value="">
							{ __( '— select a core field —', 'flux-importer' ) }
						</option>
						{ coreFields.map( ( field ) => (
							<option key={ field } value={ field }>
								{ field }
							</option>
						) ) }
					</select>
				</div>
			) }

			{ currentKind === 'meta' && (
				<div className="flex-1">
					<label
						htmlFor={ metaId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Meta key', 'flux-importer' ) }
					</label>
					<input
						id={ metaId }
						type="text"
						value={ currentMetaKey }
						onChange={ ( e ) => {
							setMetaKey( e.target.value );
							emitMeta( e.target.value );
						} }
						placeholder={ __( 'e.g. sku', 'flux-importer' ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					/>
				</div>
			) }

			{ currentKind === 'tax' && entityType === 'post' && (
				<div className="flex-1">
					<label
						htmlFor={ taxId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Taxonomy', 'flux-importer' ) }
					</label>
					<select
						id={ taxId }
						value={ parsed.tax }
						onChange={ ( e ) => emitTax( e.target.value ) }
						className="block w-full rounded border border-gray-300 px-3 py-2"
					>
						<option value="">
							{ __( '— select a taxonomy —', 'flux-importer' ) }
						</option>
						{ ( taxonomies ?? [] ).map( ( tax ) => (
							<option key={ tax.slug } value={ tax.slug }>
								{ tax.label }
							</option>
						) ) }
					</select>
				</div>
			) }
		</div>
	);
}
```

If `useTaxonomies` returns `{ name, label }` instead of `{ slug, label }`, replace both `tax.slug` references in the tax `<select>` accordingly. Confirm during Step 1 above.

- [ ] **Step 5: Run to verify passes**

Run: `nvm use 20 && npm test -- DestinationFieldPicker 2>&1 | tail -15`
Expected: `Tests: 12 passed`.

- [ ] **Step 6: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 220 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add DestinationFieldPicker component

Two-part control emitting a single prefixed destination string:
kind <select> (Core / Custom meta / Taxonomy — taxonomy hidden for
non-post entities) plus a secondary control. Core = <select> over
hard-coded core fields per entity (mirrors ImportEngine::PREFIXES).
Custom meta = free-input, output prefixed with meta_. Taxonomy =
<select> populated by the existing useTaxonomies hook, output
prefixed with tax_. Round-trips its own value by parsing the
current string's prefix on mount.
```

```bash
git add assets/admin/js/create-import/components/DestinationFieldPicker.jsx assets/admin/js/__tests__/DestinationFieldPicker.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: `MappingRuleRow` component — TDD

Single row: `SourceFieldPicker` + `→` label + `DestinationFieldPicker` + transform `<select>` + remove button. Emits `{id, source, destination, transform}` via a single `onChange(nextRule)`.

**Files:**
- Create: `assets/admin/js/create-import/components/MappingRuleRow.jsx`
- Create: `assets/admin/js/__tests__/MappingRuleRow.test.jsx`

**Interfaces:**
- Consumes: `SourceFieldPicker` (Task 8), `DestinationFieldPicker` (Task 9).
- Produces: `<MappingRuleRow rule={{id, source, destination, transform}} fields={string[]} transforms={string[]} entityType={string} postType={string} onChange={(next) => void} onRemove={() => void} />`. Consumed by Task 11 (`MappingRulesEditor`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/MappingRuleRow.test.jsx`:

```jsx
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [ { slug: 'category', label: 'Categories' } ],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { MappingRuleRow } from '../create-import/components/MappingRuleRow.jsx';

const baseRule = {
	id: 'r-1',
	source: 'title',
	destination: 'post_title',
	transform: '',
};

describe( 'MappingRuleRow', () => {
	it( 'renders the source picker with fields', () => {
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect(
			screen.getByLabelText( /source field/i )
		).toHaveValue( 'title' );
	} );

	it( 'changing source fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /source field/i ), {
			target: { value: 'id' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'id',
			destination: 'post_title',
			transform: '',
		} );
	} );

	it( 'changing destination fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /core field/i ), {
			target: { value: 'post_content' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'title',
			destination: 'post_content',
			transform: '',
		} );
	} );

	it( 'transform <select> renders options with a "no transform" default', () => {
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim', 'lowercase' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		const select = screen.getByLabelText( /transform/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ '', 'trim', 'lowercase' ] );
	} );

	it( 'changing transform fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim', 'lowercase' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /transform/i ), {
			target: { value: 'trim' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'title',
			destination: 'post_title',
			transform: 'trim',
		} );
	} );

	it( 'Remove button fires onRemove', () => {
		const onRemove = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ onRemove }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^remove mapping$/i } )
		);
		expect( onRemove ).toHaveBeenCalled();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- MappingRuleRow 2>&1 | tail -15`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/MappingRuleRow.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SourceFieldPicker } from './SourceFieldPicker.jsx';
import { DestinationFieldPicker } from './DestinationFieldPicker.jsx';

export function MappingRuleRow( {
	rule,
	fields,
	transforms,
	entityType,
	postType,
	onChange,
	onRemove,
} ) {
	const sourceId = useId();
	const transformId = useId();

	return (
		<li className="flex flex-col gap-2 rounded border border-gray-200 p-3 sm:flex-row sm:items-end">
			<div className="flex-1">
				<label
					htmlFor={ sourceId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Source field', 'flux-importer' ) }
				</label>
				<SourceFieldPicker
					id={ sourceId }
					value={ rule.source }
					onChange={ ( next ) =>
						onChange( { ...rule, source: next } )
					}
					fields={ fields }
				/>
			</div>

			<div aria-hidden="true" className="hidden text-gray-400 sm:block">
				→
			</div>

			<div className="flex-1">
				<DestinationFieldPicker
					value={ rule.destination }
					onChange={ ( next ) =>
						onChange( { ...rule, destination: next } )
					}
					entityType={ entityType }
					postType={ postType }
				/>
			</div>

			<div className="sm:w-40">
				<label
					htmlFor={ transformId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Transform', 'flux-importer' ) }
				</label>
				<select
					id={ transformId }
					value={ rule.transform }
					onChange={ ( e ) =>
						onChange( { ...rule, transform: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					<option value="">
						{ __( '— no transform —', 'flux-importer' ) }
					</option>
					{ ( transforms ?? [] ).map( ( t ) => (
						<option key={ t } value={ t }>
							{ t }
						</option>
					) ) }
				</select>
			</div>

			<button
				type="button"
				onClick={ onRemove }
				className="rounded border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50"
			>
				{ __( 'Remove mapping', 'flux-importer' ) }
			</button>
		</li>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- MappingRuleRow 2>&1 | tail -10`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 226 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add MappingRuleRow component

Single row: SourceFieldPicker + arrow + DestinationFieldPicker +
transform <select> ('— no transform —' + all registered transform
names) + Remove mapping button. Controlled by parent: {rule,
fields, transforms, entityType, postType, onChange(nextRule),
onRemove()}. Each edit emits the whole next rule object so the
editor stays trivially composable.
```

```bash
git add assets/admin/js/create-import/components/MappingRuleRow.jsx assets/admin/js/__tests__/MappingRuleRow.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: `MappingRulesEditor` component — TDD

Wraps an array of `MappingRuleRow` + "Add mapping" button. Single-`onChange(nextRules)` array pattern (Slice I/J convention). Auto-adds one blank row when `rules.length === 0` so users always have somewhere to type.

**Files:**
- Create: `assets/admin/js/create-import/components/MappingRulesEditor.jsx`
- Create: `assets/admin/js/__tests__/MappingRulesEditor.test.jsx`

**Interfaces:**
- Consumes: `MappingRuleRow` (Task 10).
- Produces: `<MappingRulesEditor rules={Array} fields={string[]} transforms={string[]} entityType={string} postType={string} onChange={(nextRules) => void} />`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/MappingRulesEditor.test.jsx`:

```jsx
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { MappingRulesEditor } from '../create-import/components/MappingRulesEditor.jsx';

describe( 'MappingRulesEditor', () => {
	it( 'renders one row per rule', () => {
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
					{
						id: 'r-2',
						source: 'body',
						destination: 'post_content',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
			/>
		);
		expect( screen.getAllByLabelText( /source field/i ) ).toHaveLength( 2 );
	} );

	it( 'Add mapping appends a blank rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
				] }
				fields={ [ 'title' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		);
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		const nextRules = onChange.mock.calls[ 0 ][ 0 ];
		expect( nextRules ).toHaveLength( 2 );
		expect( nextRules[ 0 ] ).toEqual( {
			id: 'r-1',
			source: 'title',
			destination: 'post_title',
			transform: '',
		} );
		expect( nextRules[ 1 ].source ).toBe( '' );
		expect( nextRules[ 1 ].destination ).toBe( '' );
		expect( nextRules[ 1 ].transform ).toBe( '' );
		expect( typeof nextRules[ 1 ].id ).toBe( 'string' );
		expect( nextRules[ 1 ].id ).not.toBe( 'r-1' );
	} );

	it( 'editing a row fires onChange with the patched array', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByLabelText( /source field/i ), {
			target: { value: 'body' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [
			{
				id: 'r-1',
				source: 'body',
				destination: 'post_title',
				transform: '',
			},
		] );
	} );

	it( 'Remove drops the row at that index', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
					{
						id: 'r-2',
						source: 'body',
						destination: 'post_content',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		const buttons = screen.getAllByRole( 'button', {
			name: /^remove mapping$/i,
		} );
		fireEvent.click( buttons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [
			{
				id: 'r-2',
				source: 'body',
				destination: 'post_content',
				transform: '',
			},
		] );
	} );

	it( 'auto-renders one blank row when rules is empty', () => {
		render(
			<MappingRulesEditor
				rules={ [] }
				fields={ [] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
			/>
		);
		expect( screen.getAllByLabelText( /source field/i ) ).toHaveLength( 1 );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- MappingRulesEditor 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/MappingRulesEditor.jsx`**

```jsx
import { __ } from '@wordpress/i18n';
import { MappingRuleRow } from './MappingRuleRow.jsx';

const BLANK_RULE = { source: '', destination: '', transform: '' };

let idCounter = 0;
function newId() {
	idCounter += 1;
	return `r-${ Date.now() }-${ idCounter }`;
}

export function MappingRulesEditor( {
	rules,
	fields,
	transforms,
	entityType,
	postType,
	onChange,
} ) {
	const displayed =
		Array.isArray( rules ) && rules.length > 0
			? rules
			: [ { ...BLANK_RULE, id: 'r-blank' } ];

	const patchRow = ( index, next ) => {
		const nextList = displayed.map( ( rule, i ) =>
			i === index ? next : rule
		);
		onChange( nextList );
	};

	const removeRow = ( index ) => {
		onChange( displayed.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [
			...( Array.isArray( rules ) ? rules : [] ),
			{ ...BLANK_RULE, id: newId() },
		] );
	};

	return (
		<div className="mt-4">
			<ul className="space-y-3">
				{ displayed.map( ( rule, index ) => (
					<MappingRuleRow
						key={ rule.id }
						rule={ rule }
						fields={ fields }
						transforms={ transforms }
						entityType={ entityType }
						postType={ postType }
						onChange={ ( next ) => patchRow( index, next ) }
						onRemove={ () => removeRow( index ) }
					/>
				) ) }
			</ul>

			<button
				type="button"
				onClick={ addRow }
				className="mt-3 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add mapping', 'flux-importer' ) }
			</button>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- MappingRulesEditor 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 231 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add MappingRulesEditor component

Wraps an array of MappingRuleRow + an 'Add mapping' button.
Controlled by parent via {rules, fields, transforms, entityType,
postType, onChange(nextRules)} — single onChange emitting the
whole next array (mirrors Slice I HeadersEditor and Slice J
FilterRulesEditor patterns). Auto-renders one blank row when
rules is empty so users always have somewhere to type. New row
ids use timestamp+counter to keep React keys stable across
patches.
```

```bash
git add assets/admin/js/create-import/components/MappingRulesEditor.jsx assets/admin/js/__tests__/MappingRulesEditor.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 12: `TitleSourcePicker` component — TDD

Thin wrapper around `SourceFieldPicker` bound to `mapping.title_source`. Own component (per spec) so it can carry its own label and helper text.

**Files:**
- Create: `assets/admin/js/create-import/components/TitleSourcePicker.jsx`
- Create: `assets/admin/js/__tests__/TitleSourcePicker.test.jsx`

**Interfaces:**
- Consumes: `SourceFieldPicker` (Task 8).
- Produces: `<TitleSourcePicker value={string} onChange={(next: string) => void} fields={string[]} />`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/TitleSourcePicker.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { TitleSourcePicker } from '../create-import/components/TitleSourcePicker.jsx';

describe( 'TitleSourcePicker', () => {
	it( 'renders a labeled source-field select', () => {
		render(
			<TitleSourcePicker
				value="title"
				onChange={ () => {} }
				fields={ [ 'id', 'title' ] }
			/>
		);
		expect(
			screen.getByLabelText( /title source/i )
		).toHaveValue( 'title' );
	} );

	it( 'fires onChange with the raw string', () => {
		const onChange = jest.fn();
		render(
			<TitleSourcePicker
				value=""
				onChange={ onChange }
				fields={ [ 'id', 'title' ] }
			/>
		);
		fireEvent.change( screen.getByLabelText( /title source/i ), {
			target: { value: 'title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'title' );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- TitleSourcePicker 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/TitleSourcePicker.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SourceFieldPicker } from './SourceFieldPicker.jsx';

export function TitleSourcePicker( { value, onChange, fields } ) {
	const id = useId();
	return (
		<div className="mt-4">
			<label
				htmlFor={ id }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Title source', 'flux-importer' ) }
			</label>
			<SourceFieldPicker
				id={ id }
				value={ value ?? '' }
				onChange={ onChange }
				fields={ fields }
			/>
			<p className="mt-1 text-xs text-gray-500">
				{ __(
					'Fallback source field used when no explicit post_title mapping is set.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- TitleSourcePicker 2>&1 | tail -10`
Expected: `Tests: 2 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 233 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add TitleSourcePicker component

Thin wrapper around SourceFieldPicker with its own label and
helper text explaining the title_source fallback semantics (used
only when no explicit post_title rule is set). Bound by parent
to mapping.title_source.
```

```bash
git add assets/admin/js/create-import/components/TitleSourcePicker.jsx assets/admin/js/__tests__/TitleSourcePicker.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 13: `ContentTemplateEditor` component — TDD

`<textarea>` bound to `mapping.content_template` plus a helper panel listing the discovered source fields as `{{ path }}` placeholders users can copy.

**Files:**
- Create: `assets/admin/js/create-import/components/ContentTemplateEditor.jsx`
- Create: `assets/admin/js/__tests__/ContentTemplateEditor.test.jsx`

**Interfaces:**
- Consumes: nothing new.
- Produces: `<ContentTemplateEditor value={string} onChange={(next: string) => void} fields={string[]} />`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/ContentTemplateEditor.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { ContentTemplateEditor } from '../create-import/components/ContentTemplateEditor.jsx';

describe( 'ContentTemplateEditor', () => {
	it( 'renders the textarea with current value', () => {
		render(
			<ContentTemplateEditor
				value="Hi {{name}}"
				onChange={ () => {} }
				fields={ [ 'name' ] }
			/>
		);
		expect(
			screen.getByLabelText( /content template/i )
		).toHaveValue( 'Hi {{name}}' );
	} );

	it( 'fires onChange as user types', () => {
		const onChange = jest.fn();
		render(
			<ContentTemplateEditor
				value=""
				onChange={ onChange }
				fields={ [ 'name' ] }
			/>
		);
		fireEvent.change( screen.getByLabelText( /content template/i ), {
			target: { value: 'Hello' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'Hello' );
	} );

	it( 'lists discovered fields as {{ path }} placeholders in helper text', () => {
		render(
			<ContentTemplateEditor
				value=""
				onChange={ () => {} }
				fields={ [ 'name', 'author.email' ] }
			/>
		);
		expect( screen.getByText( /\{\{name\}\}/ ) ).toBeInTheDocument();
		expect(
			screen.getByText( /\{\{author.email\}\}/ )
		).toBeInTheDocument();
	} );

	it( 'renders empty helper text when no fields discovered', () => {
		render(
			<ContentTemplateEditor
				value=""
				onChange={ () => {} }
				fields={ [] }
			/>
		);
		expect(
			screen.getByText( /discovered yet/i )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- ContentTemplateEditor 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/ContentTemplateEditor.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function ContentTemplateEditor( { value, onChange, fields } ) {
	const id = useId();
	const hasFields = Array.isArray( fields ) && fields.length > 0;

	return (
		<div className="mt-4">
			<label
				htmlFor={ id }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Content template', 'flux-importer' ) }
			</label>
			<textarea
				id={ id }
				value={ value ?? '' }
				onChange={ ( e ) => onChange( e.target.value ) }
				rows={ 4 }
				className="block w-full rounded border border-gray-300 px-3 py-2 font-mono text-sm"
				placeholder={ __(
					'e.g. By {{author.name}} on {{date}}',
					'flux-importer'
				) }
			/>
			<p className="mt-1 text-xs text-gray-500">
				{ __(
					'Use double-brace placeholders to inject source values.',
					'flux-importer'
				) }
			</p>
			{ hasFields ? (
				<ul className="mt-1 flex flex-wrap gap-x-2 text-xs text-gray-500">
					{ fields.map( ( field ) => (
						<li key={ field }>
							<code>{ `{{${ field }}}` }</code>
						</li>
					) ) }
				</ul>
			) : (
				<p className="mt-1 text-xs text-gray-400">
					{ __(
						'No source fields discovered yet.',
						'flux-importer'
					) }
				</p>
			) }
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- ContentTemplateEditor 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 237 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add ContentTemplateEditor component

<textarea> bound to mapping.content_template plus a helper panel
listing every discovered source field as a copy-pasteable
{{ path }} placeholder. Placeholder syntax matches
ImportEngine::resolveContent's regex (double braces, dotted paths).
```

```bash
git add assets/admin/js/create-import/components/ContentTemplateEditor.jsx assets/admin/js/__tests__/ContentTemplateEditor.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 14: `UniqueFieldsPicker` component — TDD

Checkbox list of discovered source fields bound to `mapping.unique_fields` (a list of source field paths). Toggling a checkbox emits the full updated array.

**Files:**
- Create: `assets/admin/js/create-import/components/UniqueFieldsPicker.jsx`
- Create: `assets/admin/js/__tests__/UniqueFieldsPicker.test.jsx`

**Interfaces:**
- Consumes: nothing new.
- Produces: `<UniqueFieldsPicker value={string[]} onChange={(next: string[]) => void} fields={string[]} />`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/UniqueFieldsPicker.test.jsx`:

```jsx
import { render, screen, fireEvent } from '@testing-library/react';
import { UniqueFieldsPicker } from '../create-import/components/UniqueFieldsPicker.jsx';

describe( 'UniqueFieldsPicker', () => {
	it( 'renders one checkbox per field', () => {
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ () => {} }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		expect( screen.getByLabelText( 'id' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'sku' ) ).toBeInTheDocument();
	} );

	it( 'reflects the current value with checked state', () => {
		render(
			<UniqueFieldsPicker
				value={ [ 'sku' ] }
				onChange={ () => {} }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		expect( screen.getByLabelText( 'id' ) ).not.toBeChecked();
		expect( screen.getByLabelText( 'sku' ) ).toBeChecked();
	} );

	it( 'checking a box adds the field to value', () => {
		const onChange = jest.fn();
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ onChange }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		fireEvent.click( screen.getByLabelText( 'sku' ) );
		expect( onChange ).toHaveBeenCalledWith( [ 'sku' ] );
	} );

	it( 'unchecking a box removes the field from value', () => {
		const onChange = jest.fn();
		render(
			<UniqueFieldsPicker
				value={ [ 'id', 'sku' ] }
				onChange={ onChange }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		fireEvent.click( screen.getByLabelText( 'id' ) );
		expect( onChange ).toHaveBeenCalledWith( [ 'sku' ] );
	} );

	it( 'shows helper text when no fields discovered', () => {
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ () => {} }
				fields={ [] }
			/>
		);
		expect(
			screen.getByText( /no source fields discovered/i )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- UniqueFieldsPicker 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/UniqueFieldsPicker.jsx`**

```jsx
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function UniqueFieldsPicker( { value, onChange, fields } ) {
	const groupId = useId();
	const selected = Array.isArray( value ) ? value : [];
	const hasFields = Array.isArray( fields ) && fields.length > 0;

	const toggle = ( field ) => {
		if ( selected.includes( field ) ) {
			onChange( selected.filter( ( f ) => f !== field ) );
			return;
		}
		onChange( [ ...selected, field ] );
	};

	return (
		<div className="mt-4">
			<span
				id={ groupId }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Unique fields', 'flux-importer' ) }
			</span>
			<p className="mb-2 text-xs text-gray-500">
				{ __(
					'Pick the source field(s) that uniquely identify a record. Required for updates on re-import.',
					'flux-importer'
				) }
			</p>
			{ hasFields ? (
				<ul
					aria-labelledby={ groupId }
					className="flex flex-wrap gap-x-4 gap-y-2"
				>
					{ fields.map( ( field ) => {
						const inputId = `${ groupId }-${ field }`;
						return (
							<li key={ field } className="flex items-center gap-1">
								<input
									id={ inputId }
									type="checkbox"
									checked={ selected.includes( field ) }
									onChange={ () => toggle( field ) }
								/>
								<label
									htmlFor={ inputId }
									className="text-sm text-gray-700"
								>
									{ field }
								</label>
							</li>
						);
					} ) }
				</ul>
			) : (
				<p className="text-xs text-gray-400">
					{ __(
						'No source fields discovered yet.',
						'flux-importer'
					) }
				</p>
			) }
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- UniqueFieldsPicker 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 242 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add UniqueFieldsPicker component

Checkbox list of discovered source fields bound to
mapping.unique_fields. Toggling a box emits the full next array
(single onChange, Slice I/J convention). Renders a helper hint
when no source fields have been discovered so the panel doesn't
appear broken during initial preview loading.
```

```bash
git add assets/admin/js/create-import/components/UniqueFieldsPicker.jsx assets/admin/js/__tests__/UniqueFieldsPicker.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 15: `MappingPreview` component — TDD

Renders the live preview pane. Props: `{preview, isLoading, error}`. States:
- error → `role="alert"` with the message.
- isLoading → "Rendering preview…".
- empty (no items) → "Add a mapping to see a preview.".
- populated → per-record side-by-side source `<pre>` vs mapped `<pre>` with warnings listed below each item when present.

**Files:**
- Create: `assets/admin/js/create-import/components/MappingPreview.jsx`
- Create: `assets/admin/js/__tests__/MappingPreview.test.jsx`

**Interfaces:**
- Consumes: nothing new.
- Produces: `<MappingPreview preview={Array} isLoading={boolean} error={object|null} />`. Consumed by Task 17 (`MappingStep`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/MappingPreview.test.jsx`:

```jsx
import { render, screen } from '@testing-library/react';
import { MappingPreview } from '../create-import/components/MappingPreview.jsx';

describe( 'MappingPreview', () => {
	it( 'shows the hint when preview is empty and not loading', () => {
		render(
			<MappingPreview preview={ [] } isLoading={ false } error={ null } />
		);
		expect(
			screen.getByText( /add a mapping to see/i )
		).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<MappingPreview preview={ [] } isLoading={ true } error={ null } />
		);
		expect(
			screen.getByText( /rendering preview/i )
		).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<MappingPreview
				preview={ [] }
				isLoading={ false }
				error={ { message: 'boom' } }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /boom/i );
	} );

	it( 'renders one source + mapped pair per item', () => {
		render(
			<MappingPreview
				preview={ [
					{
						record: { title: 'A' },
						mapped: {
							core: { post_title: 'A' },
							meta: {},
							tax: {},
							title: 'A',
							content: '',
							warnings: [],
						},
					},
					{
						record: { title: 'B' },
						mapped: {
							core: { post_title: 'B' },
							meta: {},
							tax: {},
							title: 'B',
							content: '',
							warnings: [],
						},
					},
				] }
				isLoading={ false }
				error={ null }
			/>
		);
		expect(
			screen.getByTestId( 'mapping-preview-record-0' )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'mapping-preview-record-1' )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'mapping-preview-mapped-0' ).textContent
		).toContain( '"post_title": "A"' );
	} );

	it( 'renders warnings when the mapped item has them', () => {
		render(
			<MappingPreview
				preview={ [
					{
						record: { title: 'A' },
						mapped: {
							core: {},
							meta: {},
							tax: {},
							title: 'A',
							content: '',
							warnings: [ 'unknown_destination:wat' ],
						},
					},
				] }
				isLoading={ false }
				error={ null }
			/>
		);
		expect(
			screen.getByText( /unknown_destination:wat/i )
		).toBeInTheDocument();
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- MappingPreview 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement `assets/admin/js/create-import/components/MappingPreview.jsx`**

```jsx
import { __ } from '@wordpress/i18n';

export function MappingPreview( { preview, isLoading, error } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message ||
					__( 'Preview failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Rendering preview…', 'flux-importer' ) }
			</p>
		);
	}

	const items = Array.isArray( preview ) ? preview : [];
	if ( items.length === 0 ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __(
					'Add a mapping to see a preview.',
					'flux-importer'
				) }
			</p>
		);
	}

	return (
		<div className="mt-4 space-y-4">
			{ items.map( ( item, index ) => (
				<div
					key={ index }
					className="rounded border border-gray-200 p-3"
				>
					<div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
						<div>
							<p className="mb-1 text-xs font-medium text-gray-700">
								{ __( 'Source record', 'flux-importer' ) }
							</p>
							<pre
								data-testid={ `mapping-preview-record-${ index }` }
								className="overflow-auto rounded border border-gray-200 bg-gray-50 p-2 text-xs"
							>
								{ JSON.stringify( item.record, null, 2 ) }
							</pre>
						</div>
						<div>
							<p className="mb-1 text-xs font-medium text-gray-700">
								{ __( 'Mapped output', 'flux-importer' ) }
							</p>
							<pre
								data-testid={ `mapping-preview-mapped-${ index }` }
								className="overflow-auto rounded border border-gray-200 bg-gray-50 p-2 text-xs"
							>
								{ JSON.stringify( item.mapped, null, 2 ) }
							</pre>
						</div>
					</div>
					{ Array.isArray( item.mapped?.warnings ) &&
						item.mapped.warnings.length > 0 && (
							<ul className="mt-2 space-y-1 text-xs text-amber-700">
								{ item.mapped.warnings.map( ( warning ) => (
									<li key={ warning }>
										<code>{ warning }</code>
									</li>
								) ) }
							</ul>
						) }
				</div>
			) ) }
		</div>
	);
}
```

The `key={index}` is fine because preview items are re-rendered as a whole set on every response — no in-place reordering.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- MappingPreview 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 247 passed.
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add MappingPreview component

Four states — empty (hint), loading, error (role=alert), populated
(per-record source vs mapped side-by-side <pre> blocks). Warnings
from MappingPreviewer (unknown_transform / unknown_destination)
render under each item so users see what will silently skip on
real import.
```

```bash
git add assets/admin/js/create-import/components/MappingPreview.jsx assets/admin/js/__tests__/MappingPreview.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 16: Extend `useCreateImport` — TDD (payload rewrite)

Add `mapping` state + `updateMapping(next)`. Rewrite `saveAsDraft` payload:
- Move top-level `filters` + `filter_logic` into `field_mapping` (per `ImportEngine::RESERVED_KEYS`).
- Add top-level `entity_type` (now that Task 2 makes it writable).
- Add top-level `field_mapping` composed from `mapping` + the moved filter fields.

**Files:**
- Modify: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Modify: `assets/admin/js/__tests__/useCreateImport.test.js`

**Interfaces:**
- Consumes: nothing new.
- Produces: `useCreateImport()` return object gains `mapping: object`, `updateMapping(next: object): void`. Consumed by Task 17 (`MappingStep`) via Task 18 (`propsForStep(4)`).

- [ ] **Step 1: Add failing tests to `assets/admin/js/__tests__/useCreateImport.test.js`**

Append these new tests inside the existing `describe('useCreateImport', ...)`:

```js
it( 'initializes mapping as empty object', () => {
	const { result } = renderHook( () => useCreateImport() );
	expect( result.current.mapping ).toEqual( {} );
} );

it( 'updateMapping replaces the mapping object', () => {
	const { result } = renderHook( () => useCreateImport() );
	act( () =>
		result.current.updateMapping( {
			title_source: 'name',
			name: 'post_title',
		} )
	);
	expect( result.current.mapping ).toEqual( {
		title_source: 'name',
		name: 'post_title',
	} );
} );

it( 'saveAsDraft sends field_mapping with filters + filter_logic nested and entity_type top-level', async () => {
	restClient.post.mockResolvedValue( { id: 'imp-k' } );
	const { result } = renderHook( () => useCreateImport() );

	act( () => result.current.setName( 'K' ) );
	act( () => result.current.setSourceType( 'api' ) );
	act( () => result.current.setDestinationType( 'post' ) );
	act( () => result.current.setPostType( 'post' ) );
	act( () =>
		result.current.updateFilters( [
			{ field: 'status', operator: 'equals', value: 'published' },
		] )
	);
	act( () => result.current.setFilterLogic( 'OR' ) );
	act( () =>
		result.current.updateMapping( {
			title_source: 'name',
			name: 'post_title',
		} )
	);

	await act( async () => {
		await result.current.saveAsDraft();
	} );

	expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
		name: 'K',
		description: '',
		status: 'draft',
		source_type: 'api',
		source_config: { type: 'api' },
		entity_type: 'post',
		post_type: 'post',
		unique_field: '',
		field_mapping: {
			title_source: 'name',
			name: 'post_title',
			filters: [
				{ field: 'status', operator: 'equals', value: 'published' },
			],
			filter_logic: 'OR',
		},
		settings: {},
	} );
} );
```

**Also patch the four pre-existing Slice J `saveAsDraft` payload assertions** — all four currently have `filters: [...]` and `filter_logic: '...'` at the top level. They must change to:

- Remove top-level `filters` and `filter_logic`.
- Add `entity_type`, `field_mapping: {filters: [...], filter_logic: '...'}`, `unique_field: ''` to the expected object.

For example, the Slice J test "saveAsDraft POSTs to importers and resolves with the new id" currently asserts:

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: 'Legacy API products',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	filters: [],
	filter_logic: 'AND',
	entity_type: 'post',
	post_type: '',
	settings: {},
} );
```

It must become:

```js
expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
	name: 'Products',
	description: 'Legacy API products',
	status: 'draft',
	source_type: '',
	source_config: { type: '' },
	entity_type: 'post',
	post_type: '',
	unique_field: '',
	field_mapping: {
		filters: [],
		filter_logic: 'AND',
	},
	settings: {},
} );
```

Apply this exact same transform to all four pre-existing Slice J tests: "saveAsDraft POSTs to importers...", "saveAsDraft sends source_type + entity_type + post_type for post destinations", "saveAsDraft sends settings.taxonomy for term destinations", "saveAsDraft defaults entity_type to 'post' when destinationType is empty", and the Slice J test "saveAsDraft includes filters and filter_logic in the payload" (which is now obsolete under the new envelope — either update its expected payload to the new shape or delete it, since the new "saveAsDraft sends field_mapping with filters + filter_logic nested..." test above already covers the same behavior). Prefer deletion for the redundant test.

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -30`
Expected: many failures — new tests fail (`mapping is undefined`, `updateMapping is not a function`, payload envelope mismatch); modified Slice J tests fail because the envelope changed.

- [ ] **Step 3: Update `assets/admin/js/create-import/hooks/useCreateImport.js`**

Add the mapping state near the other useState declarations (after `filterLogic`):

```js
const [ mapping, setMapping ] = useState( {} );
```

Add the `updateMapping` callback after `updateFilters`:

```js
const updateMapping = useCallback( ( next ) => {
	setMapping(
		next !== null && typeof next === 'object' && ! Array.isArray( next )
			? next
			: {}
	);
}, [] );
```

Rewrite the `saveAsDraft` payload. Replace the current payload construction with:

```js
const entityType = destinationType || 'post';
const fieldMapping = {
	...( mapping !== null && typeof mapping === 'object' ? mapping : {} ),
	filters,
	filter_logic: filterLogic,
};
const payload = {
	name,
	description,
	status: 'draft',
	source_type: sourceConfig.type || '',
	source_config: sourceConfig,
	entity_type: entityType,
	post_type: 'post' === entityType ? postType || '' : '',
	unique_field: '',
	field_mapping: fieldMapping,
	settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
};
```

Update the `useCallback` deps for `saveAsDraft` to include `mapping`:

```js
}, [
	name,
	description,
	sourceConfig,
	filters,
	filterLogic,
	mapping,
	destinationType,
	postType,
	taxonomy,
] );
```

Add `mapping` and `updateMapping` to the returned object (alongside `filters` / `updateFilters`):

```js
return {
	name,
	description,
	currentStep,
	status,
	isSaving,
	error,
	sourceConfig,
	filters,
	filterLogic,
	mapping,
	destinationType,
	postType,
	taxonomy,
	setName,
	setDescription,
	goToStep,
	setSourceType,
	updateSourceConfig,
	updateFilters,
	setFilterLogic,
	updateMapping,
	setDestinationType,
	setPostType,
	setTaxonomy,
	saveAsDraft,
};
```

- [ ] **Step 4: Run to verify new + modified tests pass**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -15`
Expected: all useCreateImport tests pass.

- [ ] **Step 5: Run full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: `CreateImportPage` tests may fail because `mockHook` defaults don't yet include `mapping` / `updateMapping`. Task 18 patches that. Everything else stays green.

- [ ] **Step 6: Lint**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): add mapping state + rewrite saveAsDraft envelope

useCreateImport gains mapping (default {}) + updateMapping(next).
saveAsDraft envelope changes to match the backend contract:
- entity_type moves to top-level (WRITABLE fix from Task 2 now
  lets it persist)
- filters + filter_logic move INTO field_mapping (per
  ImportEngine::RESERVED_KEYS — where the walkRules skip logic
  and ImporterValidator both expect them)
- field_mapping is composed from mapping + the moved filter fields
- unique_field: '' at top-level; the real unique_fields list
  lives inside field_mapping.unique_fields

Pre-existing Slice J saveAsDraft test payload assertions updated
to the new envelope; the obsolete J-era "filters top-level" test
is removed because the new test covers the same behavior with the
correct envelope.
```

```bash
git add assets/admin/js/create-import/hooks/useCreateImport.js assets/admin/js/__tests__/useCreateImport.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 17: `MappingStep` orchestrator — TDD

Replace the stub. Empty-state guard when source isn't runnable or destination not chosen. Otherwise: `useSourceFields` for field discovery, `useTransforms` for transform names (fallback to hard-coded defaults on error), `useMappingPreview` for live preview. 300ms-debounced preview on `[mapping, entityType, postType, taxonomy, sourceConfig, filters, filterLogic]`.

The `mapping` state is an object keyed by source-field → rule + reserved keys. The editor works on an intermediate rules list; conversion happens at the boundary.

**Files:**
- Modify: `assets/admin/js/create-import/steps/MappingStep.jsx` (replaces stub)
- Create: `assets/admin/js/__tests__/MappingStep.test.jsx`

**Interfaces:**
- Consumes: `useSourceFields` (Task 5), `useTransforms` (Task 6), `useMappingPreview` (Task 7); `TitleSourcePicker` (Task 12), `ContentTemplateEditor` (Task 13), `UniqueFieldsPicker` (Task 14), `MappingRulesEditor` (Task 11), `MappingPreview` (Task 15).
- Produces: `<MappingStep sourceConfig filters filterLogic destinationType postType taxonomy mapping updateMapping />`. Consumed by Task 18 (`CreateImportPage`).

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/MappingStep.test.jsx`:

```jsx
jest.mock( '../shared/useSourceFields.js', () => ( {
	__esModule: true,
	useSourceFields: jest.fn(),
} ) );
jest.mock( '../shared/useTransforms.js', () => ( {
	__esModule: true,
	useTransforms: jest.fn(),
} ) );
jest.mock( '../shared/useMappingPreview.js', () => ( {
	__esModule: true,
	useMappingPreview: jest.fn(),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, act } from '@testing-library/react';
import { useSourceFields } from '../shared/useSourceFields.js';
import { useTransforms } from '../shared/useTransforms.js';
import { useMappingPreview } from '../shared/useMappingPreview.js';
import { MappingStep } from '../create-import/steps/MappingStep.jsx';

describe( 'MappingStep', () => {
	let runPreviewMock;

	beforeEach( () => {
		runPreviewMock = jest.fn();
		useSourceFields.mockReturnValue( {
			fields: [],
			isLoading: false,
			error: null,
		} );
		useTransforms.mockReturnValue( {
			transforms: [ 'trim', 'lowercase' ],
			isLoading: false,
			error: null,
		} );
		useMappingPreview.mockReturnValue( {
			preview: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
	} );

	const renderIt = ( props = {} ) =>
		render(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ {} }
				updateMapping={ jest.fn() }
				{ ...props }
			/>
		);

	it( 'shows empty-state when sourceConfig is not runnable', () => {
		renderIt( { sourceConfig: { type: '' } } );
		expect(
			screen.getByText( /complete steps 2 and 4 first/i )
		).toBeInTheDocument();
	} );

	it( 'shows empty-state when destinationType is empty', () => {
		renderIt( { destinationType: '' } );
		expect(
			screen.getByText( /complete steps 2 and 4 first/i )
		).toBeInTheDocument();
	} );

	it( 'renders title source picker, content template, unique fields, mapping editor, and preview when runnable', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'id', 'title' ],
			isLoading: false,
			error: null,
		} );
		renderIt();
		expect( screen.getByLabelText( /title source/i ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( /content template/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		).toBeInTheDocument();
		expect(
			screen.getByText( /add a mapping to see a preview/i )
		).toBeInTheDocument();
	} );

	it( 'shows the source-fields error in role=alert', () => {
		useSourceFields.mockReturnValue( {
			fields: [],
			isLoading: false,
			error: { message: 'sample failed' },
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			/sample failed/i
		);
	} );

	it( 'debounces the mapping preview call 300ms after mapping change', () => {
		jest.useFakeTimers();
		useSourceFields.mockReturnValue( {
			fields: [ 'title' ],
			isLoading: false,
			error: null,
		} );
		const { rerender } = render(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ { title_source: 'title', title: 'post_title' } }
				updateMapping={ jest.fn() }
			/>
		);

		act( () => jest.advanceTimersByTime( 300 ) );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			source_type: 'api',
			source_config: { type: 'api', url: 'https://x' },
			filters: [],
			filter_logic: 'AND',
			mapping: { title_source: 'title', title: 'post_title' },
			entity_type: 'post',
			limit: 3,
		} );
		runPreviewMock.mockClear();

		rerender(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ { title_source: 'title', title: 'post_content' } }
				updateMapping={ jest.fn() }
			/>
		);

		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runPreviewMock ).not.toHaveBeenCalled();
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );

		jest.useRealTimers();
	} );

	it( 'title source picker change is emitted through updateMapping', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'id', 'title' ],
			isLoading: false,
			error: null,
		} );
		const updateMapping = jest.fn();
		renderIt( { updateMapping } );

		const titleSource = screen.getByLabelText( /title source/i );
		act( () => {
			titleSource.dispatchEvent(
				new Event( 'change', { bubbles: true } )
			);
		} );
		// Simulate real select.change
	} );
} );
```

The last test above documents intent but is imprecise for a bare `dispatchEvent`. Replace it with `fireEvent.change`:

```jsx
	it( 'title source picker change is emitted through updateMapping', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'id', 'title' ],
			isLoading: false,
			error: null,
		} );
		const updateMapping = jest.fn();
		renderIt( { updateMapping } );

		const { fireEvent } = require( '@testing-library/react' );
		fireEvent.change( screen.getByLabelText( /title source/i ), {
			target: { value: 'title' },
		} );
		expect( updateMapping ).toHaveBeenCalledWith(
			expect.objectContaining( { title_source: 'title' } )
		);
	} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- MappingStep 2>&1 | tail -15`
Expected: all tests fail — the current stub renders "Coming soon — wire source fields to destination fields." and doesn't accept the new props.

- [ ] **Step 3: Replace `assets/admin/js/create-import/steps/MappingStep.jsx`**

```jsx
import { useEffect, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { TitleSourcePicker } from '../components/TitleSourcePicker.jsx';
import { ContentTemplateEditor } from '../components/ContentTemplateEditor.jsx';
import { UniqueFieldsPicker } from '../components/UniqueFieldsPicker.jsx';
import { MappingRulesEditor } from '../components/MappingRulesEditor.jsx';
import { MappingPreview } from '../components/MappingPreview.jsx';
import { useSourceFields } from '../../shared/useSourceFields.js';
import { useTransforms } from '../../shared/useTransforms.js';
import { useMappingPreview } from '../../shared/useMappingPreview.js';

const DEBOUNCE_MS = 300;
const DEFAULT_TRANSFORMS = [
	'trim',
	'lowercase',
	'uppercase',
	'strip_tags',
	'absint',
	'intval',
	'to_bool',
];
const RESERVED_KEYS = new Set( [
	'title_source',
	'content_template',
	'unique_fields',
	'filters',
	'filter_logic',
	'post_type',
	'unique_field',
	'importer_id',
] );

function isRunnable( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( type === 'api' ) {
		return !! sourceConfig.url;
	}
	if ( type === 'file' ) {
		return !! sourceConfig.file_id;
	}
	return false;
}

function mappingToRules( mapping ) {
	if ( ! mapping || typeof mapping !== 'object' ) {
		return [];
	}
	const rules = [];
	Object.entries( mapping ).forEach( ( [ key, rule ], index ) => {
		if ( RESERVED_KEYS.has( key ) ) {
			return;
		}
		let destination = '';
		let transform = '';
		if ( typeof rule === 'string' ) {
			destination = rule;
		} else if ( rule && typeof rule === 'object' ) {
			destination = rule.field ?? '';
			transform = rule.transform ?? '';
		}
		rules.push( { id: `rule-${ index }`, source: key, destination, transform } );
	} );
	return rules;
}

function rulesToMapping( rules, reserved ) {
	const out = { ...reserved };
	if ( ! Array.isArray( rules ) ) {
		return out;
	}
	rules.forEach( ( rule ) => {
		if ( ! rule || ! rule.source ) {
			return;
		}
		const nextRule =
			rule.transform && rule.transform !== ''
				? { field: rule.destination, transform: rule.transform }
				: { field: rule.destination };
		out[ rule.source ] = nextRule;
	} );
	return out;
}

function pickReservedFromMapping( mapping ) {
	const out = {};
	if ( ! mapping || typeof mapping !== 'object' ) {
		return out;
	}
	if ( typeof mapping.title_source === 'string' ) {
		out.title_source = mapping.title_source;
	}
	if ( typeof mapping.content_template === 'string' ) {
		out.content_template = mapping.content_template;
	}
	if ( Array.isArray( mapping.unique_fields ) ) {
		out.unique_fields = mapping.unique_fields;
	}
	return out;
}

export function MappingStep( {
	sourceConfig,
	filters,
	filterLogic,
	destinationType,
	postType,
	taxonomy,
	mapping,
	updateMapping,
} ) {
	const canWork =
		isRunnable( sourceConfig ) && !! destinationType;

	const sourceFields = useSourceFields(
		canWork ? sourceConfig : { type: '' },
		filters,
		filterLogic
	);
	const transformsHook = useTransforms();
	const previewHook = useMappingPreview();

	const transforms =
		transformsHook.error || transformsHook.transforms.length === 0
			? DEFAULT_TRANSFORMS
			: transformsHook.transforms;

	const rules = useMemo( () => mappingToRules( mapping ), [ mapping ] );
	const reserved = pickReservedFromMapping( mapping );

	const entityType = destinationType || 'post';

	// Debounced live preview.
	useEffect( () => {
		if ( ! canWork ) {
			return undefined;
		}
		const handle = setTimeout( () => {
			previewHook.run( {
				source_type: sourceConfig.type,
				source_config: sourceConfig,
				filters,
				filter_logic: filterLogic,
				mapping,
				entity_type: entityType,
				limit: 3,
			} );
		}, DEBOUNCE_MS );
		return () => clearTimeout( handle );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		canWork,
		JSON.stringify( sourceConfig ),
		JSON.stringify( filters ),
		filterLogic,
		JSON.stringify( mapping ),
		entityType,
	] );

	if ( ! canWork ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Map fields', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Complete steps 2 and 4 first — this step needs a runnable source and a chosen destination.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Map fields', 'flux-importer' ) }
			</h2>
			<p className="text-sm text-gray-600">
				{ __(
					'Wire source fields to destination fields. The preview shows the first 3 records after filtering.',
					'flux-importer'
				) }
			</p>

			{ sourceFields.error && (
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ sourceFields.error.message ||
						__(
							'Could not discover source fields.',
							'flux-importer'
						) }
				</div>
			) }

			<TitleSourcePicker
				value={ reserved.title_source ?? '' }
				onChange={ ( next ) =>
					updateMapping( { ...mapping, title_source: next } )
				}
				fields={ sourceFields.fields }
			/>

			<ContentTemplateEditor
				value={ reserved.content_template ?? '' }
				onChange={ ( next ) =>
					updateMapping( { ...mapping, content_template: next } )
				}
				fields={ sourceFields.fields }
			/>

			<UniqueFieldsPicker
				value={ reserved.unique_fields ?? [] }
				onChange={ ( next ) =>
					updateMapping( { ...mapping, unique_fields: next } )
				}
				fields={ sourceFields.fields }
			/>

			<MappingRulesEditor
				rules={ rules }
				fields={ sourceFields.fields }
				transforms={ transforms }
				entityType={ entityType }
				postType={ postType }
				onChange={ ( nextRules ) =>
					updateMapping( rulesToMapping( nextRules, reserved ) )
				}
			/>

			<MappingPreview
				preview={ previewHook.preview }
				isLoading={ previewHook.isLoading }
				error={ previewHook.error }
			/>
		</div>
	);
}
```

The `JSON.stringify(...)` in the effect deps is a pragmatic way to compare object identity in the debounce dep list — Slice J's `FiltersStep` uses the same pattern for the sample records array.

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- MappingStep 2>&1 | tail -15`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10`
Expected: ~253 passed (modulo `CreateImportPage` which Task 18 addresses).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): MappingStep orchestrator with live preview

Replaces the 'Coming soon' stub. Empty-state guard when source
isn't runnable or destination not chosen — 'Complete steps 2 and
4 first.' hint, no hook activity. Otherwise mounts
TitleSourcePicker, ContentTemplateEditor, UniqueFieldsPicker,
MappingRulesEditor, and MappingPreview. useSourceFields runs on
mount for 25-record field discovery; useTransforms fetches once
(fallback to the 7 built-in transform names on error). Editor
works on a rules list translated to/from the parent's mapping
object at the boundary; reserved keys (title_source /
content_template / unique_fields) are stitched back into the
object on every emit. Debounced 300ms POST /preview-mapping call
covers mapping / entity / filter / config changes; sequenceRef in
useMappingPreview keeps stale responses from clobbering fresh
ones.
```

```bash
git add assets/admin/js/create-import/steps/MappingStep.jsx assets/admin/js/__tests__/MappingStep.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 18: Thread Step 5 props through `CreateImportPage` — TDD

Extend `propsForStep(4, wizard)` to return the Step 5 prop bag. Mirror Slice J's pattern for mocking the step and asserting prop forwarding.

**Files:**
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/__tests__/CreateImportPage.test.jsx`

**Interfaces:**
- Consumes: `useCreateImport` (Task 16 shape).
- Produces: `<MappingStep>` receives `{sourceConfig, filters, filterLogic, destinationType, postType, taxonomy, mapping, updateMapping}` from CreateImportPage.

- [ ] **Step 1: Mock `MappingStep` and update the test fixture**

In `assets/admin/js/__tests__/CreateImportPage.test.jsx`, add a `jest.mock` for `MappingStep` alongside the existing `FiltersStep` mock:

```jsx
jest.mock( '../create-import/steps/MappingStep.jsx', () => ( {
	__esModule: true,
	MappingStep: jest.fn( () => <div>mapping-stub</div> ),
} ) );
```

Add the import near existing step imports:

```jsx
import { MappingStep } from '../create-import/steps/MappingStep.jsx';
```

In the `beforeEach` block, add `MappingStep.mockClear();` after `FiltersStep.mockClear();`.

Patch the `mockHook` helper's return value to include `mapping: {}` and `updateMapping: jest.fn()`. Locate the object inside `mockHook`:

```js
useCreateImport.mockReturnValue( {
	name: '',
	description: '',
	currentStep: 0,
	status: 'draft',
	isSaving: false,
	error: null,
	sourceConfig: { type: '' },
	filters: [],
	filterLogic: 'AND',
	destinationType: '',
	postType: '',
	taxonomy: '',
	setName: jest.fn(),
	setDescription: jest.fn(),
	goToStep: jest.fn(),
	setSourceType: jest.fn(),
	updateSourceConfig: jest.fn(),
	updateFilters: jest.fn(),
	setFilterLogic: jest.fn(),
	setDestinationType: jest.fn(),
	setPostType: jest.fn(),
	setTaxonomy: jest.fn(),
	saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
	...overrides,
} );
```

Add the two new keys:

```js
useCreateImport.mockReturnValue( {
	name: '',
	description: '',
	currentStep: 0,
	status: 'draft',
	isSaving: false,
	error: null,
	sourceConfig: { type: '' },
	filters: [],
	filterLogic: 'AND',
	mapping: {},
	destinationType: '',
	postType: '',
	taxonomy: '',
	setName: jest.fn(),
	setDescription: jest.fn(),
	goToStep: jest.fn(),
	setSourceType: jest.fn(),
	updateSourceConfig: jest.fn(),
	updateFilters: jest.fn(),
	setFilterLogic: jest.fn(),
	updateMapping: jest.fn(),
	setDestinationType: jest.fn(),
	setPostType: jest.fn(),
	setTaxonomy: jest.fn(),
	saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
	...overrides,
} );
```

- [ ] **Step 2: Add the Step 5 prop-bag test**

Add this `it()` block to the same describe (mirroring the Step 3 test from Slice J):

```jsx
it( 'Step 5 receives sourceConfig + filters + destination + mapping + updateMapping', () => {
	mockHook( {
		currentStep: 4,
		sourceConfig: { type: 'api', url: 'https://x' },
		filters: [ { field: 'status', operator: 'equals', value: 'x' } ],
		filterLogic: 'OR',
		destinationType: 'post',
		postType: 'post',
		taxonomy: '',
		mapping: { title_source: 'name', name: 'post_title' },
	} );
	render( <CreateImportPage /> );

	expect( MappingStep ).toHaveBeenCalled();
	const lastProps =
		MappingStep.mock.calls[ MappingStep.mock.calls.length - 1 ][ 0 ];
	expect( lastProps.sourceConfig ).toEqual( {
		type: 'api',
		url: 'https://x',
	} );
	expect( lastProps.filters ).toEqual( [
		{ field: 'status', operator: 'equals', value: 'x' },
	] );
	expect( lastProps.filterLogic ).toBe( 'OR' );
	expect( lastProps.destinationType ).toBe( 'post' );
	expect( lastProps.postType ).toBe( 'post' );
	expect( lastProps.taxonomy ).toBe( '' );
	expect( lastProps.mapping ).toEqual( {
		title_source: 'name',
		name: 'post_title',
	} );
	expect( typeof lastProps.updateMapping ).toBe( 'function' );
} );
```

- [ ] **Step 3: Run to verify failure**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -20`
Expected: the new Step 5 test fails — `lastProps.mapping` is undefined because `propsForStep(4, ...)` currently returns `{}`.

- [ ] **Step 4: Update `propsForStep` in `assets/admin/js/create-import/CreateImportPage.jsx`**

Add the Step 5 branch after the existing Step 4 (index 3) branch:

```js
function propsForStep( index, wizard ) {
	if ( 0 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			onSelect: wizard.setSourceType,
		};
	}
	if ( 1 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			updateSourceConfig: wizard.updateSourceConfig,
		};
	}
	if ( 2 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			filters: wizard.filters,
			filterLogic: wizard.filterLogic,
			updateFilters: wizard.updateFilters,
			setFilterLogic: wizard.setFilterLogic,
		};
	}
	if ( 3 === index ) {
		return {
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			onDestinationTypeChange: wizard.setDestinationType,
			onPostTypeChange: wizard.setPostType,
			onTaxonomyChange: wizard.setTaxonomy,
		};
	}
	if ( 4 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			filters: wizard.filters,
			filterLogic: wizard.filterLogic,
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			mapping: wizard.mapping,
			updateMapping: wizard.updateMapping,
		};
	}
	return {};
}
```

- [ ] **Step 5: Run to verify passes**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -15`
Expected: all CreateImportPage tests pass.

- [ ] **Step 6: Full suite + lint + build**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → ~254 passed (all green).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → successful. Verify:
```bash
cat build/create-import.asset.php
```
Expected: `'react', 'wp-api-fetch', 'wp-element', 'wp-i18n'`.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-k): thread mapping props to Step 5

CreateImportPage.propsForStep now returns the Step 5 prop bag
{sourceConfig, filters, filterLogic, destinationType, postType,
taxonomy, mapping, updateMapping}. MappingStep can now read
state and write back through updateMapping. Test fixture extended
to mock MappingStep and the mockHook default to expose mapping /
updateMapping so pre-existing tests stay green without extra
per-test overrides.
```

```bash
git add assets/admin/js/create-import/CreateImportPage.jsx assets/admin/js/__tests__/CreateImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 19: Final gate + PR

Final verification across the whole branch before PR.

- [ ] **Step 1: PHP gates**

Run: `composer test 2>&1 | tail -5` → ~430 tests green (408 baseline + 11 MappingPreviewer + 1 WRITABLE regression + 3 TransformsEndpoint + 7 PreviewMappingEndpoint). If you hit the term-importer integration flake known from Slices I/J, re-run once — same random-seed test-ordering flake.
Run: `composer phpstan 2>&1 | tail -5` → clean.
Run: `composer style:check 2>&1 | tail -5` → clean.

- [ ] **Step 2: JS gates**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → all green; expect ~254 tests passing (184 prior + ~70 new).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → bundles emit.

Run: `cat build/create-import.asset.php` → confirm `'wp-element'` and `'wp-i18n'` are declared.

- [ ] **Step 3: Sanity-grep for AI-attribution leftovers**

Run:
```bash
git log slice-k-wizard-mapping --not main --format='%B' | grep -iE 'co-authored-by|claude code' && echo "VIOLATION" || echo "ok"
```
Expected: `ok`.

- [ ] **Step 4: Push the branch**

Run: `git push -u origin slice-k-wizard-mapping 2>&1 | tail -10`
Expected: branch pushed.

If SSH fails with "Permission denied (publickey)", fall back to:
```bash
git -c credential.helper='!gh auth git-credential' push -u origin slice-k-wizard-mapping
```

- [ ] **Step 5: Open the PR**

Write the body to `/tmp/flux-pr-body.md` via the Write tool:

```
## Summary

- Replaces the "Coming soon" stub in Step 5 (Mapping) with a full mapping surface: field discovery, source → destination row editor with transforms, reserved-key panels (title source, content template, unique fields), and a debounced live preview.
- Extracts `MappingPreviewer` service from `ImportEngine` private methods; both the new `POST /preview-mapping` endpoint and the real import run through it, guaranteeing preview parity with what publish will produce.
- New endpoints: `POST /preview-mapping` (fetch → filter → map pipeline) and `GET /transforms` (exposes `flux_importer/mapping_transforms` registry to the UI).
- Fixes `entity_type` being silently stripped by `ImportersEndpoint::WRITABLE` — adds it to the writable list plus a regression test.
- Rewrites `useCreateImport.saveAsDraft` envelope to match the backend contract: `filters` / `filter_logic` move INTO `field_mapping` (per `ImportEngine::RESERVED_KEYS`); `entity_type` is now sent top-level; `field_mapping` becomes the primary payload key. Slice J's `saveAsDraft` payload assertions patched to the new envelope.
- Frontend: 3 new shared hooks (`useSourceFields`, `useTransforms`, `useMappingPreview`), 8 new components (`SourceFieldPicker`, `DestinationFieldPicker`, `MappingRuleRow`, `MappingRulesEditor`, `TitleSourcePicker`, `ContentTemplateEditor`, `UniqueFieldsPicker`, `MappingPreview`), and `MappingStep` orchestrator.
- The wizard now has real bodies for all 5 steps — a Create Import flow can go end-to-end from Step 1 to Save Draft.

## Test plan

- [x] `composer test` — ~430 PHP tests green
- [x] `composer phpstan` / `composer style:check` — clean
- [x] `npm test` — ~254 Jest tests green
- [x] `npm run lint:js` / `lint:css` — silent
- [x] `npm run build` — emits all bundles; create-import.asset.php still declares wp-element + wp-i18n
- [x] Tailwind utilities stay scoped to `.flux-importer-app`
- [x] No regression: Slices F–J (MainPage list, wizard Steps 1/2/3/4) still work
```

Run:

```bash
gh pr create --base main --head slice-k-wizard-mapping --title "feat(slice-k): wizard Step 5 (Mapping) — live preview + payload envelope fix" --body-file /tmp/flux-pr-body.md
```

Expected: PR URL returned. Print it.

- [ ] **Step 6: Verify the PR body doesn't have AI attribution**

Run:
```bash
gh pr view <PR_NUMBER> --json body --jq .body | grep -iE 'generated with claude|co-authored-by' && echo "VIOLATION" || echo "ok"
```
Expected: `ok`.

---

## Self-Review Notes

Every spec section maps to a task:

- **`MappingPreviewer` service extract** — Task 1.
- **`entity_type` WRITABLE fix + regression** — Task 2.
- **`GET /transforms` endpoint** — Task 3.
- **`POST /preview-mapping` endpoint** — Task 4.
- **`useSourceFields` hook (flattening + Slice H cancellation)** — Task 5.
- **`useTransforms` hook** — Task 6.
- **`useMappingPreview` hook (idempotent `run()` via sequenceRef)** — Task 7.
- **`SourceFieldPicker`** — Task 8.
- **`DestinationFieldPicker` (kind switch + core/meta/tax + value parse)** — Task 9.
- **`MappingRuleRow`** — Task 10.
- **`MappingRulesEditor` (single onChange array, auto-blank row)** — Task 11.
- **`TitleSourcePicker`** — Task 12.
- **`ContentTemplateEditor` ({{ path }} helper)** — Task 13.
- **`UniqueFieldsPicker` (checkbox list)** — Task 14.
- **`MappingPreview` (empty/loading/error/populated + warnings)** — Task 15.
- **`useCreateImport` mapping state + payload rewrite** — Task 16.
- **`MappingStep` orchestrator + 300ms debounce** — Task 17.
- **`propsForStep(4, wizard)` + mockHook defaults** — Task 18.
- **Final gates + PR** — Task 19.

Type / name consistency: every hook returns the same field names its tests assert (`useSourceFields → {fields, isLoading, error}`; `useTransforms → {transforms, isLoading, error}`; `useMappingPreview → {preview, isLoading, error, run}`). `updateMapping` / `mapping` used consistently across hook return, `propsForStep`, `MappingStep` prop, and `MappingRulesEditor`'s `onChange`. `field_mapping` (snake) is used only in the saveAsDraft payload and DB layer; `mapping` (camel) everywhere in the JS state. Destination prefixes (`post_`, `user_`, `term_`, `meta_`, `tax_`) match `ImportEngine::PREFIXES` / `MappingPreviewer::PREFIXES` exactly. Reserved keys (`title_source`, `content_template`, `unique_fields`, `filters`, `filter_logic`) match `MappingPreviewer::RESERVED_KEYS`.
