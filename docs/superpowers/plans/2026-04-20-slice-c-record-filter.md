# Slice C — RecordFilter + Filter Preview Endpoint Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add per-record rule evaluation (`RecordFilter`) with 14 fixed operators and dot-notation field access, expose a new `POST /filter-records` endpoint, let `PreviewRecordsEndpoint` run filters before slicing, and extend `ImporterValidator` with a structural-only check for `field_mapping.filters`.

**Architecture:** `RecordFilter` is a pure, dependency-free instance service registered in the container and injected into the two endpoints that need it. Operators live as private methods dispatched from a `const OPERATORS` map so each one is individually testable. The runtime stays lenient (unknown operator and invalid regex drop silently); the validator rejects only structural errors so typos never block publish. No schema change — `field_mapping.filters` already round-trips through the B2 JSON blob.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10.5.63, PHPStan level 8, Itineris PHPCS. Uses only `preg_match`, `array_*`, and `<=>` — no WP API calls inside the filter service.

**Reference spec:** `docs/superpowers/specs/2026-04-20-slice-c-record-filter-design.md`

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Api/Services/RecordFilter.php` | `apply(list<array> $records, list<array> $filters, string $logic = 'AND'): list<array>` — pure, no deps |
| `src/Api/Endpoints/FilterRecordsEndpoint.php` | REST: `POST /filter-records` with body `{records, filters, logic}` |

### Created — tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Api/Services/RecordFilterTest.php` | One test per operator, AND/OR, dot-paths, drops |
| `tests/Unit/Api/Endpoints/FilterRecordsEndpointTest.php` | Endpoint shape + error paths |

### Modified

| Path | Change |
|------|--------|
| `src/Api/Endpoints/PreviewRecordsEndpoint.php` | Constructor takes `RecordFilter`; optional `filters` + `filter_logic` params run filter before slice |
| `src/Core/ImporterValidator.php` | Adds structural check for `field_mapping.filters` |
| `src/Plugin.php` | Bind `RecordFilter` and `FilterRecordsEndpoint`; pass endpoint into `PreviewRecordsEndpoint` factory; append `FilterRecordsEndpoint::class` to endpoint list |
| `tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php` | Pass `RecordFilter` into constructor; add 2 tests for filters-before-slice |
| `tests/Unit/Core/ImporterValidatorTest.php` | Add 2 tests for structural rejection + unknown-operator passthrough |
| `tests/Unit/PluginTest.php` | Assert `RecordFilter` and `FilterRecordsEndpoint` resolve from the container |
| `tests/Integration/ImporterLifecycleTest.php` | Patch `field_mapping.filters` in the round-trip and assert publish still succeeds |

---

## Task 1: RecordFilter — operators and dot-path access — TDD

**Files:**
- Create: `src/Api/Services/RecordFilter.php`
- Create: `tests/Unit/Api/Services/RecordFilterTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\RecordFilter;
use PHPUnit\Framework\TestCase;

final class RecordFilterTest extends TestCase
{
    private RecordFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new RecordFilter();
    }

    public function test_empty_filters_returns_all_records(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        self::assertSame($records, $this->filter->apply($records, []));
    }

    public function test_equals_matches_exact_value(): void
    {
        $records = [['status' => 'published'], ['status' => 'draft']];
        $out = $this->filter->apply($records, [['field' => 'status', 'operator' => 'equals', 'value' => 'published']]);
        self::assertCount(1, $out);
        self::assertSame('published', $out[0]['status']);
    }

    public function test_not_equals_excludes_matches(): void
    {
        $records = [['status' => 'published'], ['status' => 'draft']];
        $out = $this->filter->apply($records, [['field' => 'status', 'operator' => 'not_equals', 'value' => 'draft']]);
        self::assertCount(1, $out);
        self::assertSame('published', $out[0]['status']);
    }

    public function test_contains_substring_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'contains', 'value' => 'lph']]);
        self::assertCount(1, $out);
    }

    public function test_not_contains_excludes_substring(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'not_contains', 'value' => 'lph']]);
        self::assertCount(1, $out);
        self::assertSame('Bravo', $out[0]['name']);
    }

    public function test_starts_with_prefix_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'starts_with', 'value' => 'Al']]);
        self::assertCount(1, $out);
        self::assertSame('Alpha', $out[0]['name']);
    }

    public function test_ends_with_suffix_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'ends_with', 'value' => 'vo']]);
        self::assertCount(1, $out);
        self::assertSame('Bravo', $out[0]['name']);
    }

    public function test_greater_than_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'greater_than', 'value' => 10]]);
        self::assertCount(1, $out);
        self::assertSame(15, $out[0]['n']);
    }

    public function test_less_than_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'less_than', 'value' => 10]]);
        self::assertCount(1, $out);
    }

    public function test_greater_or_equal_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'greater_or_equal', 'value' => 10]]);
        self::assertCount(2, $out);
    }

    public function test_less_or_equal_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'less_or_equal', 'value' => 10]]);
        self::assertCount(2, $out);
    }

    public function test_is_empty_matches_null_and_empty_string(): void
    {
        $records = [['x' => null], ['x' => ''], ['x' => 'ok']];
        $out = $this->filter->apply($records, [['field' => 'x', 'operator' => 'is_empty']]);
        self::assertCount(2, $out);
    }

    public function test_is_not_empty_excludes_empty(): void
    {
        $records = [['x' => null], ['x' => 'ok']];
        $out = $this->filter->apply($records, [['field' => 'x', 'operator' => 'is_not_empty']]);
        self::assertCount(1, $out);
        self::assertSame('ok', $out[0]['x']);
    }

    public function test_in_list_casts_values_to_string(): void
    {
        $records = [['id' => 1], ['id' => 2], ['id' => 3]];
        $out = $this->filter->apply($records, [['field' => 'id', 'operator' => 'in_list', 'value' => ['1', '3']]]);
        self::assertCount(2, $out);
    }

    public function test_not_in_list_excludes_matches(): void
    {
        $records = [['id' => 1], ['id' => 2], ['id' => 3]];
        $out = $this->filter->apply($records, [['field' => 'id', 'operator' => 'not_in_list', 'value' => ['2']]]);
        self::assertCount(2, $out);
    }

    public function test_regex_matches_pattern(): void
    {
        $records = [['code' => 'A-123'], ['code' => 'B-456'], ['code' => 'none']];
        $out = $this->filter->apply($records, [['field' => 'code', 'operator' => 'regex', 'value' => '/^[A-Z]-\d+$/']]);
        self::assertCount(2, $out);
    }

    public function test_and_logic_requires_all_rules(): void
    {
        $records = [
            ['status' => 'pub', 'n' => 5],
            ['status' => 'pub', 'n' => 15],
            ['status' => 'draft', 'n' => 15],
        ];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
                ['field' => 'n', 'operator' => 'greater_than', 'value' => 10],
            ],
            'AND'
        );
        self::assertCount(1, $out);
        self::assertSame(15, $out[0]['n']);
    }

    public function test_or_logic_requires_any_rule(): void
    {
        $records = [
            ['status' => 'pub', 'n' => 5],
            ['status' => 'draft', 'n' => 15],
            ['status' => 'draft', 'n' => 5],
        ];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
                ['field' => 'n', 'operator' => 'greater_than', 'value' => 10],
            ],
            'OR'
        );
        self::assertCount(2, $out);
    }

    public function test_dot_path_reads_nested_values(): void
    {
        $records = [
            ['meta' => ['author' => ['name' => 'Ada']]],
            ['meta' => ['author' => ['name' => 'Bob']]],
        ];
        $out = $this->filter->apply($records, [['field' => 'meta.author.name', 'operator' => 'equals', 'value' => 'Ada']]);
        self::assertCount(1, $out);
    }

    public function test_dot_path_reads_numeric_index(): void
    {
        $records = [
            ['items' => [['sku' => 'A1'], ['sku' => 'A2']]],
            ['items' => [['sku' => 'B1'], ['sku' => 'B2']]],
        ];
        $out = $this->filter->apply($records, [['field' => 'items.0.sku', 'operator' => 'equals', 'value' => 'A1']]);
        self::assertCount(1, $out);
    }

    public function test_missing_field_is_treated_as_empty(): void
    {
        $records = [['a' => 1], ['b' => 2]];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'is_empty']]);
        self::assertCount(1, $out);
        self::assertSame(2, $out[0]['b']);
    }

    public function test_unknown_operator_is_dropped(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'contians', 'value' => 1]]);
        self::assertCount(2, $out);
    }

    public function test_invalid_regex_pattern_is_dropped(): void
    {
        $records = [['a' => 'x'], ['a' => 'y']];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'regex', 'value' => '/[/']]);
        self::assertCount(2, $out);
    }

    public function test_unknown_logic_defaults_to_and(): void
    {
        $records = [['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'a', 'operator' => 'equals', 'value' => 1],
                ['field' => 'b', 'operator' => 'equals', 'value' => 2],
            ],
            'WHATEVER'
        );
        self::assertCount(1, $out);
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/RecordFilterTest.php`
Expected: error — class `FluxImporter\Api\Services\RecordFilter` not found.

- [ ] **Step 3: Implement `RecordFilter`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

final class RecordFilter
{
    /** @var array<string, string> */
    private const OPERATORS = [
        'equals'           => 'matchEquals',
        'not_equals'       => 'matchNotEquals',
        'contains'         => 'matchContains',
        'not_contains'     => 'matchNotContains',
        'starts_with'      => 'matchStartsWith',
        'ends_with'        => 'matchEndsWith',
        'greater_than'     => 'matchGreaterThan',
        'less_than'        => 'matchLessThan',
        'greater_or_equal' => 'matchGreaterOrEqual',
        'less_or_equal'    => 'matchLessOrEqual',
        'is_empty'         => 'matchIsEmpty',
        'is_not_empty'     => 'matchIsNotEmpty',
        'in_list'          => 'matchInList',
        'not_in_list'      => 'matchNotInList',
        'regex'            => 'matchRegex',
    ];

    /**
     * @param  list<array<string, mixed>>              $records
     * @param  list<array<string, mixed>>              $filters
     * @return list<array<string, mixed>>
     */
    public function apply(array $records, array $filters, string $logic = 'AND'): array
    {
        if ([] === $filters) {
            return $records;
        }

        $normalizedLogic = strtoupper($logic);
        if ('OR' !== $normalizedLogic) {
            $normalizedLogic = 'AND';
        }

        $out = [];
        foreach ($records as $record) {
            if ($this->evaluate($record, $filters, $normalizedLogic)) {
                $out[] = $record;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed>              $record
     * @param list<array<string, mixed>>        $filters
     */
    private function evaluate(array $record, array $filters, string $logic): bool
    {
        $results = [];
        foreach ($filters as $rule) {
            $operator = (string) ($rule['operator'] ?? '');
            if (! isset(self::OPERATORS[$operator])) {
                continue;
            }
            $field = (string) ($rule['field'] ?? '');
            $value = $rule['value'] ?? null;
            $recordValue = $this->getValue($record, $field);
            $result = $this->{self::OPERATORS[$operator]}($recordValue, $value);
            if (null === $result) {
                continue;
            }
            $results[] = $result;
        }

        if ([] === $results) {
            return true;
        }

        return 'OR' === $logic
            ? in_array(true, $results, true)
            : ! in_array(false, $results, true);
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

    private function matchEquals(mixed $a, mixed $b): bool
    {
        return (string) $a === (string) $b;
    }

    private function matchNotEquals(mixed $a, mixed $b): bool
    {
        return (string) $a !== (string) $b;
    }

    private function matchContains(mixed $a, mixed $b): bool
    {
        return str_contains((string) $a, (string) $b);
    }

    private function matchNotContains(mixed $a, mixed $b): bool
    {
        return ! str_contains((string) $a, (string) $b);
    }

    private function matchStartsWith(mixed $a, mixed $b): bool
    {
        return str_starts_with((string) $a, (string) $b);
    }

    private function matchEndsWith(mixed $a, mixed $b): bool
    {
        return str_ends_with((string) $a, (string) $b);
    }

    private function matchGreaterThan(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) > 0;
    }

    private function matchLessThan(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) < 0;
    }

    private function matchGreaterOrEqual(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) >= 0;
    }

    private function matchLessOrEqual(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) <= 0;
    }

    private function matchIsEmpty(mixed $a, mixed $b): bool
    {
        unset($b);
        return empty($a);
    }

    private function matchIsNotEmpty(mixed $a, mixed $b): bool
    {
        unset($b);
        return ! empty($a);
    }

    private function matchInList(mixed $a, mixed $b): bool
    {
        if (! is_array($b)) {
            return false;
        }
        $needle = (string) $a;
        foreach ($b as $item) {
            if ((string) $item === $needle) {
                return true;
            }
        }
        return false;
    }

    private function matchNotInList(mixed $a, mixed $b): bool
    {
        return ! $this->matchInList($a, $b);
    }

    /**
     * Returns `null` when the pattern is invalid so the caller can drop the rule.
     */
    private function matchRegex(mixed $a, mixed $b): ?bool
    {
        $pattern = (string) $b;
        $result = @preg_match($pattern, (string) $a);
        if (false === $result) {
            return null;
        }
        return 1 === $result;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/RecordFilterTest.php`
Expected: `OK (23 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Services/RecordFilter.php tests/Unit/Api/Services/RecordFilterTest.php
git commit -m "feat(slice-c): add RecordFilter service with 14 operators"
```

---

## Task 2: FilterRecordsEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/FilterRecordsEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/FilterRecordsEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FilterRecordsEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FilterRecordsEndpointTest extends TestCase
{
    private FilterRecordsEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->endpoint = new FilterRecordsEndpoint(new RecordFilter());
    }

    public function test_register_registers_filter_records_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/filter-records', $routes);
    }

    public function test_handle_applies_filters_to_records(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['status' => 'pub'], ['status' => 'draft']]);
        $req->set_param('filters', [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']]);
        $req->set_param('logic', 'AND');

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertCount(1, $data);
        self::assertSame('pub', $data[0]['status']);
    }

    public function test_handle_returns_all_records_when_filters_absent(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['a' => 1], ['a' => 2]]);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(2, $data);
    }

    public function test_handle_returns_400_when_records_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('records_required', $resp->get_error_code());
    }

    public function test_handle_returns_400_when_records_not_a_list(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', ['not' => 'a list']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('records_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_filters_not_a_list(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['a' => 1]]);
        $req->set_param('filters', 'not-a-list');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_filters', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FilterRecordsEndpointTest.php`
Expected: class not found.

- [ ] **Step 3: Implement `FilterRecordsEndpoint`**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FilterRecordsEndpoint extends BaseEndpoint
{
    public function __construct(private readonly RecordFilter $filter)
    {
    }

    public function register(): void
    {
        $this->registerRoute('filter-records', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $records = $request->get_param('records');
        if (! is_array($records) || ! array_is_list($records)) {
            return $this->error('records_required', 'The "records" field must be a list', 400);
        }

        $filters = $request->get_param('filters') ?? [];
        if (! is_array($filters) || ! array_is_list($filters)) {
            return $this->error('invalid_filters', 'The "filters" field must be a list', 422);
        }

        $logic = (string) ($request->get_param('logic') ?? 'AND');

        /** @var list<array<string, mixed>> $records */
        /** @var list<array<string, mixed>> $filters */
        return $this->success($this->filter->apply($records, $filters, $logic));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FilterRecordsEndpointTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/FilterRecordsEndpoint.php tests/Unit/Api/Endpoints/FilterRecordsEndpointTest.php
git commit -m "feat(slice-c): add FilterRecordsEndpoint (POST /filter-records)"
```

---

## Task 3: Extend PreviewRecordsEndpoint with optional filters — TDD

**Files:**
- Modify: `src/Api/Endpoints/PreviewRecordsEndpoint.php`
- Modify: `tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`

- [ ] **Step 1: Update test setUp and add new tests**

Change the test constructor wiring. Replace the existing `setUp` and add two new tests. Updated `setUp`:

```php
    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->files = new FileRepository($wpdb);
        $this->endpoint = new PreviewRecordsEndpoint(
            new SourceFactory(),
            new FileResolver($this->files),
            new RecordFilter()
        );
    }
```

Add the `RecordFilter` import at the top:

```php
use FluxImporter\Api\Services\RecordFilter;
```

Append two new test methods at the end of the class:

```php
    public function test_preview_applies_filters_before_slice(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ['id,status'];
        for ($i = 1; $i <= 5; $i++) {
            $lines[] = "$i,pub";
        }
        for ($i = 6; $i <= 10; $i++) {
            $lines[] = "$i,draft";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 100,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('filters', [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']]);
        $req->set_param('limit', 10);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(5, $data);
        foreach ($data as $row) {
            self::assertSame('pub', $row['status']);
        }
    }

    public function test_preview_filter_logic_or_is_passed_through(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,status\n1,pub\n2,draft\n3,archived\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 100,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('filters', [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
            ['field' => 'status', 'operator' => 'equals', 'value' => 'archived'],
        ]);
        $req->set_param('filter_logic', 'OR');

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(2, $data);
    }
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`
Expected: `ArgumentCountError` (constructor mismatch) on all tests.

- [ ] **Step 3: Update `PreviewRecordsEndpoint`**

Replace the constructor and handle method. Full file:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Storage\FileResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewRecordsEndpoint extends BaseEndpoint
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly RecordFilter $filter
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('preview-records', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "type" field is required', 422);
        }
        $config = (array) ($request->get_param('config') ?? []);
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

        return $this->success(array_slice($records, 0, $limit));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`
Expected: all preview tests pass (existing + 2 new).

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/PreviewRecordsEndpoint.php tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php
git commit -m "feat(slice-c): pipe preview through RecordFilter before slice"
```

---

## Task 4: Extend ImporterValidator with structural `filters` check — TDD

**Files:**
- Modify: `src/Core/ImporterValidator.php`
- Modify: `tests/Unit/Core/ImporterValidatorTest.php`

- [ ] **Step 1: Add failing tests**

Append two tests to `ImporterValidatorTest`:

```php
    public function test_validate_rejects_malformed_filters(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name', 'filters' => 'not-a-list'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['filters']);
    }

    public function test_validate_rejects_filter_rule_without_field(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['filters']);
    }

    public function test_validate_passes_unknown_operator_leniently(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['field' => 'status', 'operator' => 'contians', 'value' => 'x']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertArrayNotHasKey('filters', $errors);
    }

    public function test_validate_passes_well_formed_filters(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [
                'title' => 'name',
                'filters' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertArrayNotHasKey('filters', $errors);
    }
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php`
Expected: the two rejection tests fail (no `filters` key in errors).

- [ ] **Step 3: Extend `validateForPublish`**

After the `field_mapping` required check and before the `post_type` check, add a `filters` structural check. Insert between lines 48 and 50 of the existing file:

```php
        if (is_array($mapping) && array_key_exists('filters', $mapping)) {
            $filters = $mapping['filters'];
            $filtersValid = is_array($filters) && array_is_list($filters);
            if ($filtersValid) {
                foreach ($filters as $rule) {
                    if (! is_array($rule) || '' === (string) ($rule['field'] ?? '')) {
                        $filtersValid = false;
                        break;
                    }
                }
            }
            if (! $filtersValid) {
                $errors['filters'] = 'invalid';
            }
        }
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php`
Expected: all validator tests pass.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Core/ImporterValidator.php tests/Unit/Core/ImporterValidatorTest.php
git commit -m "feat(slice-c): add structural filters check to ImporterValidator"
```

---

## Task 5: Wire RecordFilter + FilterRecordsEndpoint into the container

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Add failing container assertions**

Append to `test_container_resolves_slice_b2_services` (or add a new test if you prefer):

```php
        self::assertInstanceOf(
            \FluxImporter\Api\Services\RecordFilter::class,
            $c->get(\FluxImporter\Api\Services\RecordFilter::class)
        );
        self::assertInstanceOf(
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            $c->get(\FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class)
        );
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: `ContainerException` — `RecordFilter` has no binding.

- [ ] **Step 3: Add bindings and extend the PreviewRecordsEndpoint factory**

In `src/Plugin.php::registerCoreServices`, add the `RecordFilter` binding alongside the existing service bindings (e.g. just before `ImporterValidator`):

```php
        $this->container->set(
            \FluxImporter\Api\Services\RecordFilter::class,
            static fn (): \FluxImporter\Api\Services\RecordFilter =>
                new \FluxImporter\Api\Services\RecordFilter(),
        );
```

Update the existing `PreviewRecordsEndpoint` binding to pass in the filter:

```php
        $this->container->set(
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint =>
                new \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint(
                    $c->get(SourceFactory::class),
                    $c->get(\FluxImporter\Storage\FileResolver::class),
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                ),
        );
```

Add the new endpoint binding below the existing endpoint registrations:

```php
        $this->container->set(
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
            static fn (Container $c): \FluxImporter\Api\Endpoints\FilterRecordsEndpoint =>
                new \FluxImporter\Api\Endpoints\FilterRecordsEndpoint(
                    $c->get(\FluxImporter\Api\Services\RecordFilter::class),
                ),
        );
```

Append `FilterRecordsEndpoint::class` to the `$endpoints` list passed into `RestController`:

```php
        $endpoints = [
            \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
            \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
            \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
            \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
            \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
            \FluxImporter\Api\Endpoints\FilterRecordsEndpoint::class,
        ];
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: all container tests pass.

- [ ] **Step 5: Run phpstan + style**

Run: `composer phpstan && composer style:check`
Expected: both clean.

- [ ] **Step 6: Commit**

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git commit -m "feat(slice-c): bind RecordFilter and FilterRecordsEndpoint in container"
```

---

## Task 6: Integration test — filters in importer lifecycle

**Files:**
- Modify: `tests/Integration/ImporterLifecycleTest.php`

- [ ] **Step 1: Extend the round-trip to include filters**

After the existing `$updateReq->set_param('field_mapping', ...)` line in `test_upload_detect_preview_create_publish_round_trip`, replace the `field_mapping` param to include filters. The updated lines:

```php
        $updateReq->set_param('field_mapping', [
            'title'   => 'name',
            'sku'     => 'sku',
            'filters' => [
                ['field' => 'sku', 'operator' => 'starts_with', 'value' => ''],
            ],
        ]);
```

(An empty prefix matches every record — keeps the round-trip green while exercising the new validation path.)

- [ ] **Step 2: Run integration test**

Run: `vendor/bin/phpunit tests/Integration/ImporterLifecycleTest.php`
Expected: `OK (1 test)`.

- [ ] **Step 3: Commit**

```bash
git add tests/Integration/ImporterLifecycleTest.php
git commit -m "test(slice-c): cover field_mapping.filters in lifecycle round-trip"
```

---

## Task 7: Final gate + PR

- [ ] **Step 1: Run full suite**

Run: `composer test`
Expected: `OK (~210+ tests)`.

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan`
Expected: level 8 clean.

- [ ] **Step 3: Run PHPCS**

Run: `composer style:check`
Expected: Itineris clean.

- [ ] **Step 4: If any gate fails**

Fix inline, re-run only the failing gate, then re-run `composer test` to confirm no regressions. Commit each fix as its own commit: `fix(slice-c): <what>`.

- [ ] **Step 5: Push branch and open PR**

```bash
git push -u origin slice-c-record-filter
gh pr create --base main --title "Slice C: RecordFilter + Filter Preview Endpoint" --body "$(cat <<'EOF'
## Summary
- Adds `RecordFilter` service with 14 fixed operators, AND/OR logic, and dot-notation field access.
- Adds `POST /filter-records` endpoint for arbitrary record/filter evaluation.
- Extends `PreviewRecordsEndpoint` with optional `filters` + `filter_logic` params so the wizard can preview-with-filters in one round trip.
- Extends `ImporterValidator` with a structural-only check for `field_mapping.filters` (shape enforced at publish, semantics stay lenient at runtime).
- No schema change — `field_mapping.filters` already persists in the B2 JSON blob.

## Test plan
- [x] `composer test` — ~210+ tests green
- [x] `composer phpstan` — level 8 clean
- [x] `composer style:check` — Itineris clean
- [x] `ImporterLifecycleTest` round-trip exercises filters end-to-end

🤖 Generated with [Claude Code](https://claude.com/claude-code)
EOF
)"
```

---

## Self-Review Notes

- **Spec coverage:** `RecordFilter` service (Task 1); `FilterRecordsEndpoint` (Task 2); `PreviewRecordsEndpoint` optional filters (Task 3); `ImporterValidator` structural check (Task 4); container bindings + endpoint list (Task 5); integration coverage (Task 6). Every numbered decision in the spec maps to a task.
- **Out-of-scope items preserved:** No custom operator registry. No wizard UI. No schema change. No per-record transform work. No chunked/timeout handling.
- **Consistency:** `apply(list<array>, list<array>, string): list<array>` signature is identical in the service, the FilterRecordsEndpoint test, and the PreviewRecordsEndpoint integration. Operator names match RECREATE_PROMPT §11 verbatim. Error codes (`records_required`, `invalid_filters`, `validation_failed`) reuse the B2 conventions.
- **Asymmetry call-outs:** Runtime leniency vs validator strictness is tested on both sides (`test_unknown_operator_is_dropped` in Task 1, `test_validate_passes_unknown_operator_leniently` in Task 4) so future readers see the intended behavior from the tests alone.
