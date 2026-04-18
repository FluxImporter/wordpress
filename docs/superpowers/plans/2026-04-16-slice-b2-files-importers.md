# Slice B2 — Files + Importer CRUD + Detection/Preview Endpoints Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Persist importers/files/logs, upload/delete files, validate draft→published transitions, and provide uniform record-path detection + record preview across every source type (first-party or third-party) via two new filterable factories that mirror Slice B1's source pattern.

**Architecture:** Repositories own one table each and keep SQL boring (no JOINs, no aggregates, pagination in PHP). Endpoints extend `BaseEndpoint` and route through `FileResolver` before hitting `SourceFactory`/`DetectorFactory`. `DetectorRegistry` + `DetectorFactory` are built exactly like `SourceRegistry` + `SourceFactory` from B1, with filters `flux_importer/detectors` and `flux_importer/detector_class`. A richer `wpdb` stub in `tests/wp-classes.php` keeps the suite WordPress-free.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10. Uses `random_bytes` (UUIDv4), `SimpleXMLElement` + `DOMDocument`/XPath for detection, `file_get_contents` for reads, `wp_handle_upload`/`wp_delete_file` for writes.

**Reference spec:** `docs/superpowers/specs/2026-04-16-slice-b2-files-importers-design.md`

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Core/Uuid.php` | `Uuid::v4(): string` — UUIDv4 via `random_bytes(16)` + RFC 4122 byte manipulation |
| `src/Core/ImporterValidator.php` | `validateForPublish(array $row): array` — returns error map (empty = valid) |
| `src/Core/Exceptions/FileResolverException.php` | Raised when `file_id` does not resolve |
| `src/Core/Exceptions/DetectorFactoryException.php` | Raised when detector type is unknown/invalid |
| `src/Storage/Repositories/ImporterRepository.php` | CRUD on `{$wpdb->prefix}fluximporter_importers` |
| `src/Storage/Repositories/FileRepository.php` | CRUD on `{$wpdb->prefix}fluximporter_files` |
| `src/Storage/Repositories/LogRepository.php` | CRUD on `{$wpdb->prefix}fluximporter_logs` (no endpoints this slice) |
| `src/Storage/FileResolver.php` | Swaps `{file_id: N}` → `{path: '...'}` in a source config array |
| `src/Detectors/RecordPathDetectorInterface.php` | `detect(array $config): list<array{path:string,sample_count:int,sample_keys:list<string>}>` |
| `src/Detectors/DetectorRegistry.php` | Singleton; default map + `flux_importer/detectors` filter |
| `src/Detectors/DetectorFactory.php` | `create(string $type, array $config)` + `flux_importer/detector_class` filter |
| `src/Detectors/XmlRecordDetector.php` | Repeated-element heuristic over XML |
| `src/Detectors/JsonRecordDetector.php` | Repeated-element heuristic over decoded JSON (internal helper; not type-registered) |
| `src/Detectors/CsvRecordDetector.php` | Returns `[]` (no detection needed; UI reads metadata) |
| `src/Detectors/FileRecordDetector.php` | Dispatches to Xml/Json/Csv detector by `file_type` |
| `src/Detectors/ApiRecordDetector.php` | One probe request → body → `JsonRecordDetector` |
| `src/Api/Endpoints/ImportersEndpoint.php` | REST: list/get/create/update/delete/publish importers |
| `src/Api/Endpoints/FileUploadEndpoint.php` | REST: `POST /files` (multipart) |
| `src/Api/Endpoints/FileDeleteEndpoint.php` | REST: `DELETE /files/{id}` |
| `src/Api/Endpoints/DetectRecordPathEndpoint.php` | REST: `POST /detect-record-path` |
| `src/Api/Endpoints/PreviewRecordsEndpoint.php` | REST: `POST /preview-records` |

### Created — tests

One test file per new class (plus integration test). Paths mirror `src/` under `tests/Unit/` and `tests/Integration/`.

### Modified

| Path | Change |
|------|--------|
| `tests/wp-classes.php` | Add `wpdb` stub with in-memory tables |
| `tests/wp-functions.php` | Add `wp_handle_upload`, `wp_delete_file`, `wp_max_upload_size`, `wp_check_filetype`, `wp_upload_dir`, `sanitize_file_name`, `wp_generate_password` stubs |
| `src/Plugin.php` | Register `ImporterRepository`, `FileRepository`, `LogRepository`, `FileResolver`, `ImporterValidator`, `DetectorRegistry`, `DetectorFactory`, and all 5 endpoints; pass endpoint class list to `RestController` |
| `tests/Unit/PluginTest.php` | Assert new container bindings resolve |

---

## Task 1: wpdb stub in tests/wp-classes.php — TDD

**Files:**
- Modify: `tests/wp-classes.php`
- Create: `tests/Unit/Support/WpdbStubTest.php`

- [ ] **Step 1: Write failing tests for the wpdb stub behaviour**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class WpdbStubTest extends TestCase
{
    /** @var \wpdb */
    private $wpdb;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->wpdb = $wpdb;
    }

    public function test_insert_assigns_insert_id_and_stores_row(): void
    {
        $this->wpdb->insert('wp_things', ['name' => 'first'], ['%s']);
        self::assertSame(1, $this->wpdb->insert_id);

        $this->wpdb->insert('wp_things', ['name' => 'second'], ['%s']);
        self::assertSame(2, $this->wpdb->insert_id);
    }

    public function test_get_row_matches_string_column(): void
    {
        $this->wpdb->insert('wp_things', ['id' => 'abc', 'name' => 'x'], ['%s', '%s']);
        $row = $this->wpdb->get_row("SELECT * FROM wp_things WHERE id = 'abc'", ARRAY_A);
        self::assertSame(['id' => 'abc', 'name' => 'x'], $row);
    }

    public function test_get_row_returns_null_when_missing(): void
    {
        self::assertNull($this->wpdb->get_row("SELECT * FROM wp_things WHERE id = 'nope'", ARRAY_A));
    }

    public function test_get_results_returns_all_rows_for_select_star(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '1', 'name' => 'a'], ['%s', '%s']);
        $this->wpdb->insert('wp_things', ['id' => '2', 'name' => 'b'], ['%s', '%s']);
        $rows = $this->wpdb->get_results('SELECT * FROM wp_things', ARRAY_A);
        self::assertCount(2, $rows);
        self::assertSame('a', $rows[0]['name']);
    }

    public function test_get_var_returns_scalar_first_column_first_row(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '7', 'name' => 'only'], ['%s', '%s']);
        self::assertSame('7', $this->wpdb->get_var("SELECT id FROM wp_things WHERE name = 'only'"));
    }

    public function test_update_replaces_matching_rows(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '9', 'name' => 'old'], ['%s', '%s']);
        $affected = $this->wpdb->update('wp_things', ['name' => 'new'], ['id' => '9'], ['%s'], ['%s']);
        self::assertSame(1, $affected);
        $row = $this->wpdb->get_row("SELECT * FROM wp_things WHERE id = '9'", ARRAY_A);
        self::assertSame('new', $row['name']);
    }

    public function test_delete_removes_matching_rows(): void
    {
        $this->wpdb->insert('wp_things', ['id' => '5', 'name' => 'gone'], ['%s', '%s']);
        $affected = $this->wpdb->delete('wp_things', ['id' => '5'], ['%s']);
        self::assertSame(1, $affected);
        self::assertNull($this->wpdb->get_row("SELECT * FROM wp_things WHERE id = '5'", ARRAY_A));
    }

    public function test_prepare_renders_placeholders(): void
    {
        $sql = $this->wpdb->prepare("SELECT * FROM wp_things WHERE id = %s AND n = %d", 'x', 3);
        self::assertSame("SELECT * FROM wp_things WHERE id = 'x' AND n = 3", $sql);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Support/WpdbStubTest.php`
Expected: errors — `wpdb` class not found, or `ARRAY_A` constant undefined.

- [ ] **Step 3: Add the `wpdb` stub and `ARRAY_A` constant**

Append to `tests/wp-classes.php` (after the existing `WP_REST_Request` class, before the file ends):

```php
if (! defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (! class_exists('wpdb')) {
    /**
     * Minimal in-memory wpdb stub. Supports boring SQL only: INSERT, UPDATE, DELETE
     * via direct method calls, plus SELECT-single-column-equality via regex in
     * get_row/get_results/get_var. No JOINs, aggregates, ORDER BY, LIMIT, or charset.
     */
    class wpdb
    {
        public string $prefix = 'wp_';
        public int $insert_id = 0;
        public string $last_error = '';

        /** @var array<string, list<array<string, mixed>>> */
        private array $tables = [];

        /** @var array<string, int> */
        private array $autoIncrement = [];

        public function get_charset_collate(): string
        {
            return '';
        }

        public function prepare(string $query, mixed ...$args): string
        {
            if ([] !== $args && is_array($args[0])) {
                $args = $args[0];
            }
            $i = 0;
            return (string) preg_replace_callback(
                '/%[sdf]/',
                static function (array $m) use (&$i, $args): string {
                    $val = $args[$i++] ?? '';
                    return match ($m[0]) {
                        '%s'    => "'" . addslashes((string) $val) . "'",
                        '%d'    => (string) (int) $val,
                        '%f'    => (string) (float) $val,
                        default => (string) $val,
                    };
                },
                $query
            );
        }

        /**
         * @param array<string, mixed> $data
         * @param list<string>|null    $format
         */
        public function insert(string $table, array $data, ?array $format = null): int
        {
            if (! isset($this->tables[$table])) {
                $this->tables[$table] = [];
                $this->autoIncrement[$table] = 0;
            }
            if (! isset($data['id'])) {
                $data['id'] = ++$this->autoIncrement[$table];
            } elseif (is_int($data['id']) && $data['id'] > $this->autoIncrement[$table]) {
                $this->autoIncrement[$table] = $data['id'];
            }
            $this->tables[$table][] = $data;
            $this->insert_id = is_int($data['id']) ? $data['id'] : ++$this->autoIncrement[$table];
            return 1;
        }

        /**
         * @param array<string, mixed> $data
         * @param array<string, mixed> $where
         */
        public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int
        {
            $affected = 0;
            foreach ($this->tables[$table] ?? [] as $i => $row) {
                if ($this->matches($row, $where)) {
                    $this->tables[$table][$i] = array_merge($row, $data);
                    $affected++;
                }
            }
            return $affected;
        }

        /**
         * @param array<string, mixed> $where
         */
        public function delete(string $table, array $where, mixed $whereFormat = null): int
        {
            $before = count($this->tables[$table] ?? []);
            $this->tables[$table] = array_values(array_filter(
                $this->tables[$table] ?? [],
                fn (array $row): bool => ! $this->matches($row, $where)
            ));
            return $before - count($this->tables[$table]);
        }

        /**
         * @return array<string, mixed>|null
         */
        public function get_row(string $query, string $output = ARRAY_A): ?array
        {
            $rows = $this->runSelect($query);
            return $rows[0] ?? null;
        }

        /**
         * @return list<array<string, mixed>>
         */
        public function get_results(string $query, string $output = ARRAY_A): array
        {
            return $this->runSelect($query);
        }

        public function get_var(string $query): mixed
        {
            $rows = $this->runSelect($query, firstColumnOnly: true);
            if ([] === $rows) {
                return null;
            }
            $row = $rows[0];
            return array_values($row)[0] ?? null;
        }

        /**
         * Parses `SELECT ... FROM {table} [WHERE {col} = '{val}']` into matches.
         *
         * @return list<array<string, mixed>>
         */
        private function runSelect(string $query, bool $firstColumnOnly = false): array
        {
            if (! preg_match('/FROM\s+([a-zA-Z0-9_]+)/i', $query, $m)) {
                return [];
            }
            $table = $m[1];
            $rows = $this->tables[$table] ?? [];

            if (preg_match("/WHERE\s+([a-zA-Z0-9_]+)\s*=\s*'([^']*)'/i", $query, $w)) {
                [$col, $val] = [$w[1], $w[2]];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) ($r[$col] ?? '') === $val));
            } elseif (preg_match('/WHERE\s+([a-zA-Z0-9_]+)\s*=\s*(\d+)/i', $query, $w)) {
                [$col, $val] = [$w[1], (int) $w[2]];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) ($r[$col] ?? 0) === $val));
            }

            return $rows;
        }

        /**
         * @param array<string, mixed> $row
         * @param array<string, mixed> $where
         */
        private function matches(array $row, array $where): bool
        {
            foreach ($where as $col => $val) {
                if (! array_key_exists($col, $row) || (string) $row[$col] !== (string) $val) {
                    return false;
                }
            }
            return true;
        }
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Support/WpdbStubTest.php`
Expected: `OK (8 tests)`.

- [ ] **Step 5: Run full suite to confirm no regressions**

Run: `composer test`
Expected: B1's tests still pass (70 tests from B1 + 8 new = 78).

- [ ] **Step 6: Commit**

```bash
git add tests/wp-classes.php tests/Unit/Support
git commit -m "test(slice-b2): add in-memory wpdb stub for repository tests"
```

---

## Task 2: File upload stubs in tests/wp-functions.php — TDD

**Files:**
- Modify: `tests/wp-functions.php`
- Create: `tests/Unit/Support/UploadStubsTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class UploadStubsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_uploads_base'] = sys_get_temp_dir() . '/flux-uploads-' . uniqid();
        mkdir($GLOBALS['wp_test_uploads_base'], 0777, true);
    }

    protected function tearDown(): void
    {
        $dir = $GLOBALS['wp_test_uploads_base'] ?? null;
        if (is_string($dir) && is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_wp_upload_dir_returns_base_path(): void
    {
        $dir = wp_upload_dir();
        self::assertSame($GLOBALS['wp_test_uploads_base'], $dir['basedir']);
        self::assertSame('https://example.test/uploads', $dir['baseurl']);
    }

    public function test_wp_max_upload_size_defaults_to_2mb(): void
    {
        self::assertSame(2 * 1024 * 1024, wp_max_upload_size());
    }

    public function test_wp_check_filetype_detects_json(): void
    {
        $info = wp_check_filetype('records.json');
        self::assertSame('json', $info['ext']);
        self::assertSame('application/json', $info['type']);
    }

    public function test_wp_check_filetype_returns_false_for_unknown(): void
    {
        $info = wp_check_filetype('virus.exe');
        self::assertFalse($info['ext']);
        self::assertFalse($info['type']);
    }

    public function test_wp_handle_upload_moves_tmp_file_to_base_dir(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, '{"a":1}');
        $file = ['name' => 'records.json', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp), 'type' => 'application/json'];
        $result = wp_handle_upload($file, ['test_form' => false]);
        self::assertIsArray($result);
        self::assertArrayHasKey('file', $result);
        self::assertFileExists($result['file']);
        self::assertStringStartsWith($GLOBALS['wp_test_uploads_base'], $result['file']);
        @unlink($result['file']);
    }

    public function test_wp_delete_file_removes_file(): void
    {
        $path = $GLOBALS['wp_test_uploads_base'] . '/x.json';
        file_put_contents($path, 'x');
        wp_delete_file($path);
        self::assertFileDoesNotExist($path);
    }

    public function test_sanitize_file_name_replaces_bad_chars(): void
    {
        self::assertSame('a-b_c.json', sanitize_file_name('a b_c.json'));
        self::assertSame('safe.json', sanitize_file_name('../../safe.json'));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Support/UploadStubsTest.php`
Expected: errors — functions not defined.

- [ ] **Step 3: Append stubs**

Append to `tests/wp-functions.php` (before the `ABSPATH` define):

```php
if (! function_exists('wp_upload_dir')) {
    function wp_upload_dir(): array
    {
        $base = $GLOBALS['wp_test_uploads_base'] ?? sys_get_temp_dir();
        return [
            'path'    => $base,
            'url'     => 'https://example.test/uploads',
            'subdir'  => '',
            'basedir' => $base,
            'baseurl' => 'https://example.test/uploads',
            'error'   => false,
        ];
    }
}

if (! function_exists('wp_max_upload_size')) {
    function wp_max_upload_size(): int
    {
        return (int) ($GLOBALS['wp_test_max_upload_size'] ?? 2 * 1024 * 1024);
    }
}

if (! function_exists('wp_check_filetype')) {
    function wp_check_filetype(string $filename, mixed $mimes = null): array
    {
        $map = [
            'json' => 'application/json',
            'xml'  => 'application/xml',
            'csv'  => 'text/csv',
        ];
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if (isset($map[$ext])) {
            return ['ext' => $ext, 'type' => $map[$ext]];
        }
        return ['ext' => false, 'type' => false];
    }
}

if (! function_exists('wp_handle_upload')) {
    /**
     * Test stub. Respects $GLOBALS['wp_test_upload_override'] to force an error.
     * Moves $file['tmp_name'] to basedir/$file['name'] via copy().
     *
     * @param array{name: string, tmp_name: string, error: int, size: int, type: string} $file
     * @param array<string, mixed>                                                       $overrides
     * @return array{file: string, url: string, type: string}|array{error: string}
     */
    function wp_handle_upload(array $file, array $overrides = []): array
    {
        if (! empty($GLOBALS['wp_test_upload_override'])) {
            return $GLOBALS['wp_test_upload_override'];
        }
        $base = $GLOBALS['wp_test_uploads_base'] ?? sys_get_temp_dir();
        $dest = $base . '/' . basename($file['name']);
        if (! @copy($file['tmp_name'], $dest)) {
            return ['error' => 'copy failed'];
        }
        return [
            'file' => $dest,
            'url'  => 'https://example.test/uploads/' . basename($file['name']),
            'type' => (string) ($file['type'] ?? 'application/octet-stream'),
        ];
    }
}

if (! function_exists('wp_delete_file')) {
    function wp_delete_file(string $path): void
    {
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}

if (! function_exists('sanitize_file_name')) {
    function sanitize_file_name(string $filename): string
    {
        $filename = basename($filename);
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?? $filename;
        return trim($filename, '-');
    }
}

if (! function_exists('wp_generate_password')) {
    function wp_generate_password(int $length = 12, bool $specialChars = true, bool $extraSpecialChars = false): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Support/UploadStubsTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 5: Commit**

```bash
git add tests/wp-functions.php tests/Unit/Support/UploadStubsTest.php
git commit -m "test(slice-b2): add wp_handle_upload / wp_delete_file stubs"
```

---

## Task 3: Uuid::v4 — TDD

**Files:**
- Create: `src/Core/Uuid.php`
- Create: `tests/Unit/Core/UuidTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Uuid;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    public function test_v4_returns_36_char_string(): void
    {
        self::assertSame(36, strlen(Uuid::v4()));
    }

    public function test_v4_matches_uuid_v4_shape(): void
    {
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            Uuid::v4()
        );
    }

    public function test_v4_values_are_unique(): void
    {
        $a = Uuid::v4();
        $b = Uuid::v4();
        self::assertNotSame($a, $b);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Core/UuidTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core;

final class Uuid
{
    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 10xx

        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/UuidTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Core/Uuid.php tests/Unit/Core/UuidTest.php
git commit -m "feat(slice-b2): add Uuid::v4 helper"
```

---

## Task 4: FileRepository — TDD

**Files:**
- Create: `src/Storage/Repositories/FileRepository.php`
- Create: `tests/Unit/Storage/Repositories/FileRepositoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;

final class FileRepositoryTest extends TestCase
{
    private FileRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
    }

    public function test_create_inserts_row_and_returns_id(): void
    {
        $id = $this->repo->create([
            'name'     => 'records.json',
            'filename' => 'records-abc123.json',
            'path'     => '/uploads/records-abc123.json',
            'type'     => 'application/json',
            'size'     => 1024,
        ]);
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
    }

    public function test_find_returns_stored_row(): void
    {
        $id = $this->repo->create([
            'name' => 'a.json', 'filename' => 'a.json', 'path' => '/a', 'type' => 'application/json', 'size' => 1,
        ]);
        $row = $this->repo->find($id);
        self::assertIsArray($row);
        self::assertSame('a.json', $row['name']);
        self::assertSame('/a', $row['path']);
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find(9999));
    }

    public function test_all_returns_every_row(): void
    {
        $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/a', 'type' => 'application/json', 'size' => 1]);
        $this->repo->create(['name' => 'b', 'filename' => 'b', 'path' => '/b', 'type' => 'application/xml', 'size' => 2]);
        self::assertCount(2, $this->repo->all());
    }

    public function test_delete_removes_row(): void
    {
        $id = $this->repo->create(['name' => 'x', 'filename' => 'x', 'path' => '/x', 'type' => 'application/json', 'size' => 1]);
        self::assertTrue($this->repo->delete($id));
        self::assertNull($this->repo->find($id));
    }

    public function test_delete_returns_false_when_missing(): void
    {
        self::assertFalse($this->repo->delete(4242));
    }

    public function test_create_sets_uploaded_at_if_omitted(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/a', 'type' => 'application/json', 'size' => 1]);
        $row = $this->repo->find($id);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) $row['uploaded_at']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/FileRepositoryTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class FileRepository
{
    private const TABLE_SUFFIX = 'fluximporter_files';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array{name:string,filename:string,path:string,type:string,size:int,uploaded_at?:string} $data
     */
    public function create(array $data): int
    {
        $data['uploaded_at'] = $data['uploaded_at'] ?? gmdate('Y-m-d H:i:s');
        $this->wpdb->insert(
            $this->table(),
            $data,
            ['%s', '%s', '%s', '%s', '%d', '%s']
        );
        return (int) $this->wpdb->insert_id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id = %d",
            $id
        );
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->wpdb->get_results("SELECT * FROM {$this->table()}", ARRAY_A);
        return is_array($rows) ? array_values($rows) : [];
    }

    public function delete(int $id): bool
    {
        $affected = $this->wpdb->delete($this->table(), ['id' => $id], ['%d']);
        return $affected > 0;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/FileRepositoryTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Storage/Repositories/FileRepository.php tests/Unit/Storage/Repositories/FileRepositoryTest.php
git commit -m "feat(slice-b2): add FileRepository"
```

---

## Task 5: ImporterRepository — TDD

**Files:**
- Create: `src/Storage/Repositories/ImporterRepository.php`
- Create: `tests/Unit/Storage/Repositories/ImporterRepositoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\ImporterRepository;
use PHPUnit\Framework\TestCase;

final class ImporterRepositoryTest extends TestCase
{
    private ImporterRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new ImporterRepository($wpdb);
    }

    public function test_create_stores_minimal_row_with_draft_status(): void
    {
        $id = $this->repo->create(['id' => 'uuid-1', 'name' => 'Products']);
        self::assertSame('uuid-1', $id);
        $row = $this->repo->find('uuid-1');
        self::assertSame('Products', $row['name']);
        self::assertSame('draft', $row['status']);
    }

    public function test_create_encodes_json_columns(): void
    {
        $this->repo->create([
            'id'            => 'uuid-2',
            'name'          => 'X',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name'],
            'settings'      => ['note' => 'ok'],
        ]);
        $row = $this->repo->find('uuid-2');
        self::assertSame(['url' => 'https://api.example/x'], $row['source_config']);
        self::assertSame(['title' => 'name'], $row['field_mapping']);
        self::assertSame(['note' => 'ok'], $row['settings']);
    }

    public function test_update_merges_partial_fields(): void
    {
        $this->repo->create(['id' => 'uuid-3', 'name' => 'Orig']);
        $this->repo->update('uuid-3', ['name' => 'Patched', 'status' => 'published']);
        $row = $this->repo->find('uuid-3');
        self::assertSame('Patched', $row['name']);
        self::assertSame('published', $row['status']);
    }

    public function test_update_returns_false_when_id_missing(): void
    {
        self::assertFalse($this->repo->update('nope', ['name' => 'x']));
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find('nope'));
    }

    public function test_all_returns_rows_with_decoded_json(): void
    {
        $this->repo->create(['id' => 'u1', 'name' => 'A', 'field_mapping' => ['x' => 'y']]);
        $this->repo->create(['id' => 'u2', 'name' => 'B']);
        $rows = $this->repo->all();
        self::assertCount(2, $rows);
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }
        self::assertSame(['x' => 'y'], $byId['u1']['field_mapping']);
    }

    public function test_delete_removes_row(): void
    {
        $this->repo->create(['id' => 'u9', 'name' => 'X']);
        self::assertTrue($this->repo->delete('u9'));
        self::assertNull($this->repo->find('u9'));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/ImporterRepositoryTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class ImporterRepository
{
    private const TABLE_SUFFIX = 'fluximporter_importers';

    /** @var list<string> Columns stored as JSON longtext. */
    private const JSON_COLUMNS = ['source_config', 'field_mapping', 'settings'];

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $data Requires at least `id` (UUID) and `name`.
     */
    public function create(array $data): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge(
            [
                'id'            => '',
                'name'          => '',
                'source_type'   => '',
                'source_config' => null,
                'field_mapping' => null,
                'post_type'     => 'post',
                'unique_field'  => null,
                'status'        => 'draft',
                'settings'      => null,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            $this->encodeJson($data)
        );
        $this->wpdb->insert($this->table(), $row);
        return (string) $row['id'];
    }

    /**
     * @param array<string, mixed> $data Partial fields to update. `updated_at` is always set.
     */
    public function update(string $id, array $data): bool
    {
        if (null === $this->find($id)) {
            return false;
        }
        $patch = $this->encodeJson($data);
        $patch['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->wpdb->update($this->table(), $patch, ['id' => $id]);
        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id = %s",
            $id
        );
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        return is_array($row) ? $this->decodeJson($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->wpdb->get_results("SELECT * FROM {$this->table()}", ARRAY_A);
        if (! is_array($rows)) {
            return [];
        }
        return array_values(array_map(fn (array $r): array => $this->decodeJson($r), $rows));
    }

    public function delete(string $id): bool
    {
        return $this->wpdb->delete($this->table(), ['id' => $id], ['%s']) > 0;
    }

    /**
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function encodeJson(array $data): array
    {
        foreach (self::JSON_COLUMNS as $col) {
            if (array_key_exists($col, $data) && null !== $data[$col] && ! is_string($data[$col])) {
                $data[$col] = (string) wp_json_encode($data[$col]);
            }
        }
        return $data;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeJson(array $row): array
    {
        foreach (self::JSON_COLUMNS as $col) {
            if (array_key_exists($col, $row) && is_string($row[$col]) && '' !== $row[$col]) {
                $decoded = json_decode($row[$col], true);
                $row[$col] = is_array($decoded) ? $decoded : $row[$col];
            }
        }
        return $row;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/ImporterRepositoryTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Storage/Repositories/ImporterRepository.php tests/Unit/Storage/Repositories/ImporterRepositoryTest.php
git commit -m "feat(slice-b2): add ImporterRepository"
```

---

## Task 6: LogRepository — TDD

**Files:**
- Create: `src/Storage/Repositories/LogRepository.php`
- Create: `tests/Unit/Storage/Repositories/LogRepositoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;

final class LogRepositoryTest extends TestCase
{
    private LogRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new LogRepository($wpdb);
    }

    public function test_create_stores_log_with_importer_id(): void
    {
        $id = $this->repo->create(['importer_id' => 'uuid-1', 'status' => 'running']);
        self::assertIsInt($id);
        $row = $this->repo->find($id);
        self::assertSame('uuid-1', $row['importer_id']);
        self::assertSame('running', $row['status']);
    }

    public function test_create_encodes_stats_json(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'uuid-1',
            'stats'       => ['created' => 3, 'updated' => 1],
        ]);
        $row = $this->repo->find($id);
        self::assertSame(['created' => 3, 'updated' => 1], $row['stats']);
    }

    public function test_update_patches_existing_row(): void
    {
        $id = $this->repo->create(['importer_id' => 'u', 'status' => 'pending']);
        $this->repo->update($id, ['status' => 'completed', 'total_records' => 5]);
        $row = $this->repo->find($id);
        self::assertSame('completed', $row['status']);
        self::assertSame(5, (int) $row['total_records']);
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find(9999));
    }

    public function test_find_by_importer_returns_only_matching_rows(): void
    {
        $this->repo->create(['importer_id' => 'a', 'status' => 'done']);
        $this->repo->create(['importer_id' => 'b', 'status' => 'done']);
        $this->repo->create(['importer_id' => 'a', 'status' => 'running']);
        $rows = $this->repo->findByImporter('a');
        self::assertCount(2, $rows);
    }

    public function test_delete_removes_row(): void
    {
        $id = $this->repo->create(['importer_id' => 'x']);
        self::assertTrue($this->repo->delete($id));
        self::assertNull($this->repo->find($id));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/LogRepositoryTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class LogRepository
{
    private const TABLE_SUFFIX = 'fluximporter_logs';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge(
            [
                'importer_id'   => '',
                'status'        => 'pending',
                'total_records' => 0,
                'total_chunks'  => 0,
                'stats'         => null,
                'started_at'    => null,
                'completed_at'  => null,
                'created_at'    => $now,
            ],
            $this->encodeStats($data)
        );
        $this->wpdb->insert($this->table(), $row);
        return (int) $this->wpdb->insert_id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        if (null === $this->find($id)) {
            return false;
        }
        $this->wpdb->update($this->table(), $this->encodeStats($data), ['id' => $id]);
        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id = %d",
            $id
        );
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        return is_array($row) ? $this->decodeStats($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByImporter(string $importerId): array
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE importer_id = %s",
            $importerId
        );
        $rows = $this->wpdb->get_results($sql, ARRAY_A);
        return is_array($rows) ? array_values(array_map(fn (array $r): array => $this->decodeStats($r), $rows)) : [];
    }

    public function delete(int $id): bool
    {
        return $this->wpdb->delete($this->table(), ['id' => $id], ['%d']) > 0;
    }

    /**
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function encodeStats(array $data): array
    {
        if (array_key_exists('stats', $data) && null !== $data['stats'] && ! is_string($data['stats'])) {
            $data['stats'] = (string) wp_json_encode($data['stats']);
        }
        return $data;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeStats(array $row): array
    {
        if (isset($row['stats']) && is_string($row['stats']) && '' !== $row['stats']) {
            $decoded = json_decode($row['stats'], true);
            $row['stats'] = is_array($decoded) ? $decoded : $row['stats'];
        }
        return $row;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/Repositories/LogRepositoryTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Storage/Repositories/LogRepository.php tests/Unit/Storage/Repositories/LogRepositoryTest.php
git commit -m "feat(slice-b2): add LogRepository"
```

---

## Task 7: FileResolver — TDD

**Files:**
- Create: `src/Core/Exceptions/FileResolverException.php`
- Create: `src/Storage/FileResolver.php`
- Create: `tests/Unit/Storage/FileResolverTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage;

use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;

final class FileResolverTest extends TestCase
{
    private FileRepository $repo;
    private FileResolver $resolver;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->resolver = new FileResolver($this->repo);
    }

    public function test_resolve_replaces_file_id_with_path(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/uploads/a.json', 'type' => 'application/json', 'size' => 1]);
        $out = $this->resolver->resolve(['file_id' => $id, 'file_type' => 'json']);
        self::assertSame(['file_type' => 'json', 'path' => '/uploads/a.json'], $out);
        self::assertArrayNotHasKey('file_id', $out);
    }

    public function test_resolve_passes_through_when_path_already_set(): void
    {
        $config = ['path' => '/existing/path.json', 'file_type' => 'json'];
        self::assertSame($config, $this->resolver->resolve($config));
    }

    public function test_resolve_passes_through_when_neither_present(): void
    {
        $config = ['url' => 'https://api.example'];
        self::assertSame($config, $this->resolver->resolve($config));
    }

    public function test_resolve_throws_when_file_id_unknown(): void
    {
        $this->expectException(FileResolverException::class);
        $this->resolver->resolve(['file_id' => 9999]);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/FileResolverTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement exception**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

use RuntimeException;

final class FileResolverException extends RuntimeException
{
}
```

- [ ] **Step 4: Implement FileResolver**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Storage;

use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Storage\Repositories\FileRepository;

final class FileResolver
{
    public function __construct(private readonly FileRepository $files)
    {
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function resolve(array $config): array
    {
        if (isset($config['path'])) {
            return $config;
        }
        if (! isset($config['file_id'])) {
            return $config;
        }
        $row = $this->files->find((int) $config['file_id']);
        if (null === $row) {
            throw new FileResolverException(sprintf('Unknown file_id: %s', (string) $config['file_id']));
        }
        $config['path'] = (string) $row['path'];
        unset($config['file_id']);
        return $config;
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/FileResolverTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Core/Exceptions/FileResolverException.php src/Storage/FileResolver.php tests/Unit/Storage/FileResolverTest.php
git commit -m "feat(slice-b2): add FileResolver to swap file_id for path"
```

---

## Task 8: ImporterValidator — TDD

**Files:**
- Create: `src/Core/ImporterValidator.php`
- Create: `tests/Unit/Core/ImporterValidatorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use PHPUnit\Framework\TestCase;

final class ImporterValidatorTest extends TestCase
{
    private ImporterValidator $validator;

    protected function setUp(): void
    {
        SourceRegistry::reset();
        $this->validator = new ImporterValidator(new SourceFactory(), SourceRegistry::getInstance());
    }

    protected function tearDown(): void
    {
        SourceRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_validate_passes_on_fully_configured_api_importer(): void
    {
        $errors = $this->validator->validateForPublish([
            'name'          => 'Products',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/items', 'auth_type' => 'none'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);
        self::assertSame([], $errors);
    }

    public function test_validate_reports_missing_source_type(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'field_mapping' => ['title' => 'name'], 'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('required', $errors['source_type']);
    }

    public function test_validate_reports_unknown_source_type(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'notreal', 'source_config' => [], 'field_mapping' => ['a' => 'b'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('unknown', $errors['source_type']);
    }

    public function test_validate_reports_invalid_source_config(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api', 'source_config' => [], 'field_mapping' => ['a' => 'b'],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('invalid', $errors['source_config']);
    }

    public function test_validate_reports_empty_field_mapping(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => [],
            'post_type' => 'post', 'unique_field' => 's',
        ]);
        self::assertSame('required', $errors['field_mapping']);
    }

    public function test_validate_reports_missing_post_type_and_unique_field(): void
    {
        $errors = $this->validator->validateForPublish([
            'name' => 'X', 'source_type' => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['a' => 'b'],
        ]);
        self::assertSame('required', $errors['post_type']);
        self::assertSame('required', $errors['unique_field']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;

final class ImporterValidator
{
    public function __construct(
        private readonly SourceFactory $factory,
        private readonly SourceRegistry $registry
    ) {
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string> Field-keyed error codes. Empty array = valid.
     */
    public function validateForPublish(array $row): array
    {
        $errors = [];

        $type = (string) ($row['source_type'] ?? '');
        if ('' === $type) {
            $errors['source_type'] = 'required';
        } elseif (! $this->registry->has($type)) {
            $errors['source_type'] = 'unknown';
        }

        $config = $row['source_config'] ?? null;
        if (! is_array($config) || [] === $config) {
            $errors['source_config'] = 'required';
        } elseif (! isset($errors['source_type'])) {
            try {
                if (! $this->factory->create($type, $config)->validate()) {
                    $errors['source_config'] = 'invalid';
                }
            } catch (SourceFactoryException) {
                $errors['source_config'] = 'invalid';
            }
        }

        $mapping = $row['field_mapping'] ?? null;
        if (! is_array($mapping) || [] === $mapping) {
            $errors['field_mapping'] = 'required';
        }

        if ('' === (string) ($row['post_type'] ?? '')) {
            $errors['post_type'] = 'required';
        }

        if ('' === (string) ($row['unique_field'] ?? '')) {
            $errors['unique_field'] = 'required';
        }

        return $errors;
    }
}
```

- [ ] **Step 4: Extend SourceRegistry with `has()` and `reset()`**

Edit `src/Core/SourceRegistry.php`. Add both methods (the validator needs `has()`; tests across this slice need `reset()` to clear the singleton between cases):

```php
public static function reset(): void
{
    self::$instance = null;
}

public function has(string $type): bool
{
    return isset($this->getSources()[$type]);
}
```

Also add a small unit test in `tests/Unit/Core/SourceRegistryTest.php` (append to the existing file):

```php
public function test_has_returns_true_for_registered_type(): void
{
    self::assertTrue(SourceRegistry::getInstance()->has('api'));
}

public function test_has_returns_false_for_unknown_type(): void
{
    self::assertFalse(SourceRegistry::getInstance()->has('nope'));
}

public function test_reset_clears_singleton(): void
{
    $first = SourceRegistry::getInstance();
    SourceRegistry::reset();
    self::assertNotSame($first, SourceRegistry::getInstance());
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/ImporterValidatorTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Core/ImporterValidator.php src/Core/SourceRegistry.php tests/Unit/Core/ImporterValidatorTest.php tests/Unit/Core/SourceRegistryTest.php
git commit -m "feat(slice-b2): add ImporterValidator for publish transition"
```

---

## Task 9: RecordPathDetectorInterface

**Files:**
- Create: `src/Detectors/RecordPathDetectorInterface.php`

- [ ] **Step 1: Write the interface**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

interface RecordPathDetectorInterface
{
    /**
     * @param  array<string, mixed> $config Source config (after FileResolver::resolve).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array;
}
```

- [ ] **Step 2: Commit**

```bash
git add src/Detectors/RecordPathDetectorInterface.php
git commit -m "feat(slice-b2): add RecordPathDetectorInterface"
```

---

## Task 10: JsonRecordDetector (internal helper) — TDD

**Files:**
- Create: `src/Detectors/JsonRecordDetector.php`
- Create: `tests/Unit/Detectors/JsonRecordDetectorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\JsonRecordDetector;
use PHPUnit\Framework\TestCase;

final class JsonRecordDetectorTest extends TestCase
{
    public function test_detect_finds_root_list(): void
    {
        $json = json_encode([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertCount(1, $candidates);
        self::assertSame('', $candidates[0]['path']);
        self::assertSame(2, $candidates[0]['sample_count']);
        self::assertSame(['id', 'name'], $candidates[0]['sample_keys']);
    }

    public function test_detect_finds_nested_list_and_ranks_by_count(): void
    {
        $json = json_encode([
            'data' => [
                'items' => [
                    ['id' => 1], ['id' => 2], ['id' => 3],
                ],
                'related' => [
                    ['ref' => 'a'], ['ref' => 'b'],
                ],
            ],
        ]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertNotEmpty($candidates);
        self::assertSame('data.items', $candidates[0]['path']);
        self::assertSame(3, $candidates[0]['sample_count']);
    }

    public function test_detect_ignores_single_element_lists(): void
    {
        $json = json_encode(['items' => [['id' => 1]]]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertSame([], $candidates);
    }

    public function test_detect_ignores_non_homogeneous_children(): void
    {
        $json = json_encode(['items' => [['id' => 1], 'raw string']]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertSame([], $candidates);
    }

    public function test_detect_returns_empty_when_body_missing(): void
    {
        self::assertSame([], (new JsonRecordDetector())->detect([]));
    }

    public function test_detect_returns_empty_when_json_invalid(): void
    {
        self::assertSame([], (new JsonRecordDetector())->detect(['body' => '{not json']));
    }

    public function test_detect_caps_at_10_candidates(): void
    {
        // Build 12 nested sibling lists so many candidates exist.
        $tree = [];
        for ($i = 0; $i < 12; $i++) {
            $tree["list{$i}"] = [['x' => 1], ['x' => 2]];
        }
        $candidates = (new JsonRecordDetector())->detect(['body' => json_encode($tree)]);
        self::assertCount(10, $candidates);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/JsonRecordDetectorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class JsonRecordDetector implements RecordPathDetectorInterface
{
    /**
     * @param  array<string, mixed> $config Expects `body` (string JSON) or `data` (pre-decoded array).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $data = $config['data'] ?? null;
        if (null === $data && isset($config['body'])) {
            $decoded = json_decode((string) $config['body'], true);
            if (! is_array($decoded)) {
                return [];
            }
            $data = $decoded;
        }
        if (! is_array($data)) {
            return [];
        }

        $candidates = [];
        $this->walk($data, '', $candidates);

        usort($candidates, static fn (array $a, array $b): int => $b['sample_count'] <=> $a['sample_count']);
        return array_slice($candidates, 0, 10);
    }

    /**
     * @param mixed                                                                    $node
     * @param string                                                                   $path
     * @param list<array{path: string, sample_count: int, sample_keys: list<string>}> $out
     */
    private function walk(mixed $node, string $path, array &$out): void
    {
        if (! is_array($node)) {
            return;
        }

        if ($this->isListOfHomogeneousObjects($node)) {
            /** @var array<string, mixed> $first */
            $first = $node[0];
            $out[] = [
                'path'         => $path,
                'sample_count' => count($node),
                'sample_keys'  => array_map('strval', array_keys($first)),
            ];
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $next = ('' === $path) ? (string) $key : $path . '.' . $key;
                $this->walk($child, $next, $out);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $node
     */
    private function isListOfHomogeneousObjects(array $node): bool
    {
        if (count($node) < 2 || ! array_is_list($node)) {
            return false;
        }
        $firstKeys = null;
        foreach ($node as $child) {
            if (! is_array($child) || array_is_list($child)) {
                return false;
            }
            $keys = array_keys($child);
            if (null === $firstKeys) {
                $firstKeys = $keys;
                continue;
            }
            if ($keys !== $firstKeys) {
                return false;
            }
        }
        return true;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/JsonRecordDetectorTest.php`
Expected: `OK (7 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/JsonRecordDetector.php tests/Unit/Detectors/JsonRecordDetectorTest.php
git commit -m "feat(slice-b2): add JsonRecordDetector with repeated-element heuristic"
```

---

## Task 11: XmlRecordDetector — TDD

**Files:**
- Create: `src/Detectors/XmlRecordDetector.php`
- Create: `tests/Unit/Detectors/XmlRecordDetectorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class XmlRecordDetectorTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'xml');
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_detect_finds_root_repeating_element(): void
    {
        file_put_contents($this->tmp, <<<'XML'
<?xml version="1.0"?>
<root>
  <product><id>1</id><name>a</name></product>
  <product><id>2</id><name>b</name></product>
</root>
XML);
        $candidates = (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('/root/product', $candidates[0]['path']);
        self::assertSame(2, $candidates[0]['sample_count']);
        self::assertSame(['id', 'name'], $candidates[0]['sample_keys']);
    }

    public function test_detect_ranks_by_sample_count(): void
    {
        file_put_contents($this->tmp, <<<'XML'
<?xml version="1.0"?>
<root>
  <categories>
    <cat><name>a</name></cat>
    <cat><name>b</name></cat>
  </categories>
  <products>
    <product><id>1</id></product>
    <product><id>2</id></product>
    <product><id>3</id></product>
  </products>
</root>
XML);
        $candidates = (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]);
        self::assertSame('/root/products/product', $candidates[0]['path']);
        self::assertSame(3, $candidates[0]['sample_count']);
    }

    public function test_detect_returns_empty_when_path_missing(): void
    {
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect([]));
    }

    public function test_detect_returns_empty_when_xml_invalid(): void
    {
        file_put_contents($this->tmp, '<not valid>');
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]));
    }

    public function test_detect_ignores_single_element(): void
    {
        file_put_contents($this->tmp, '<?xml version="1.0"?><root><only><id>1</id></only></root>');
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/XmlRecordDetectorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use FluxImporter\Utils\FilesystemReader;
use Throwable;

final class XmlRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(private readonly FilesystemReader $reader)
    {
    }

    /**
     * @param  array<string, mixed> $config Expects `path` (filesystem path to XML).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $path = (string) ($config['path'] ?? '');
        if ('' === $path) {
            return [];
        }

        try {
            $xml = $this->reader->read($path);
        } catch (Throwable) {
            return [];
        }

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (false === $loaded || null === $doc->documentElement) {
            return [];
        }

        $candidates = [];
        $this->walk($doc->documentElement, '/' . $doc->documentElement->nodeName, $candidates);

        usort($candidates, static fn (array $a, array $b): int => $b['sample_count'] <=> $a['sample_count']);
        return array_slice($candidates, 0, 10);
    }

    /**
     * @param list<array{path: string, sample_count: int, sample_keys: list<string>}> $out
     */
    private function walk(DOMElement $node, string $path, array &$out): void
    {
        $groups = $this->groupChildrenByName($node->childNodes);

        foreach ($groups as $name => $elements) {
            if (count($elements) >= 2) {
                $out[] = [
                    'path'         => $path . '/' . $name,
                    'sample_count' => count($elements),
                    'sample_keys'  => $this->childKeys($elements[0]),
                ];
            }
            foreach ($elements as $child) {
                $this->walk($child, $path . '/' . $name, $out);
            }
        }
    }

    /**
     * @return array<string, list<DOMElement>>
     */
    private function groupChildrenByName(DOMNodeList $nodes): array
    {
        $groups = [];
        foreach ($nodes as $child) {
            if ($child instanceof DOMElement) {
                $groups[$child->nodeName] ??= [];
                $groups[$child->nodeName][] = $child;
            }
        }
        return $groups;
    }

    /**
     * @return list<string>
     */
    private function childKeys(DOMElement $node): array
    {
        $keys = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $keys[] = $child->nodeName;
            }
        }
        return array_values(array_unique($keys));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/XmlRecordDetectorTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/XmlRecordDetector.php tests/Unit/Detectors/XmlRecordDetectorTest.php
git commit -m "feat(slice-b2): add XmlRecordDetector with repeated-element heuristic"
```

---

## Task 12: CsvRecordDetector — TDD

**Files:**
- Create: `src/Detectors/CsvRecordDetector.php`
- Create: `tests/Unit/Detectors/CsvRecordDetectorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\CsvRecordDetector;
use PHPUnit\Framework\TestCase;

final class CsvRecordDetectorTest extends TestCase
{
    public function test_detect_always_returns_empty(): void
    {
        self::assertSame([], (new CsvRecordDetector())->detect([]));
        self::assertSame([], (new CsvRecordDetector())->detect(['path' => '/anything.csv']));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/CsvRecordDetectorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class CsvRecordDetector implements RecordPathDetectorInterface
{
    /**
     * CSV has no hierarchical record path; the UI reads `CsvSource::getMetadata()['fields']` instead.
     *
     * @param  array<string, mixed> $config
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        return [];
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/CsvRecordDetectorTest.php`
Expected: `OK (1 test)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/CsvRecordDetector.php tests/Unit/Detectors/CsvRecordDetectorTest.php
git commit -m "feat(slice-b2): add CsvRecordDetector (no-op by design)"
```

---

## Task 13: FileRecordDetector — TDD

**Files:**
- Create: `src/Detectors/FileRecordDetector.php`
- Create: `tests/Unit/Detectors/FileRecordDetectorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class FileRecordDetectorTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_dispatches_to_xml_detector_by_file_type(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents(
            $this->tmp,
            '<?xml version="1.0"?><r><p><n>1</n></p><p><n>2</n></p></r>'
        );
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        $candidates = $detector->detect(['file_type' => 'xml', 'path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('/r/p', $candidates[0]['path']);
    }

    public function test_dispatches_to_json_detector_and_reads_body(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'j');
        file_put_contents($this->tmp, json_encode(['items' => [['id' => 1], ['id' => 2]]]));
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        $candidates = $detector->detect(['file_type' => 'json', 'path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('items', $candidates[0]['path']);
    }

    public function test_dispatches_to_csv_detector_and_returns_empty(): void
    {
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        self::assertSame([], $detector->detect(['file_type' => 'csv', 'path' => '/x']));
    }

    public function test_returns_empty_for_unknown_file_type(): void
    {
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        self::assertSame([], $detector->detect(['file_type' => 'pdf', 'path' => '/x']));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/FileRecordDetectorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use FluxImporter\Utils\FilesystemReader;
use Throwable;

final class FileRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(
        private readonly XmlRecordDetector $xml,
        private readonly JsonRecordDetector $json,
        private readonly CsvRecordDetector $csv,
        private readonly FilesystemReader $reader
    ) {
    }

    /**
     * @param  array<string, mixed> $config Expects `file_type` and `path`.
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $type = strtolower((string) ($config['file_type'] ?? ''));

        return match ($type) {
            'xml'  => $this->xml->detect($config),
            'json' => $this->json->detect($this->withBody($config)),
            'csv'  => $this->csv->detect($config),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function withBody(array $config): array
    {
        $path = (string) ($config['path'] ?? '');
        if ('' === $path) {
            return $config;
        }
        try {
            $config['body'] = $this->reader->read($path);
        } catch (Throwable) {
            $config['body'] = '';
        }
        return $config;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/FileRecordDetectorTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/FileRecordDetector.php tests/Unit/Detectors/FileRecordDetectorTest.php
git commit -m "feat(slice-b2): add FileRecordDetector dispatcher"
```

---

## Task 14: ApiRecordDetector — TDD

**Files:**
- Create: `src/Detectors/ApiRecordDetector.php`
- Create: `tests/Unit/Detectors/ApiRecordDetectorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use PHPUnit\Framework\TestCase;

final class ApiRecordDetectorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
    }

    public function test_detect_probes_api_once_and_forwards_body_to_json_detector(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => ['items' => [['id' => 1], ['id' => 2]]]]), 'status' => 200],
        ];
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url'       => 'https://api.example/items',
            'auth_type' => 'none',
        ]);
        self::assertCount(1, $GLOBALS['wp_test_http_calls']);
        self::assertSame('data.items', $candidates[0]['path']);
    }

    public function test_detect_returns_empty_on_http_error(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new \WP_Error('http_fail', 'down')];
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url' => 'https://api.example/items',
        ]);
        self::assertSame([], $candidates);
    }

    public function test_detect_returns_empty_when_url_missing(): void
    {
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([]);
        self::assertSame([], $candidates);
        self::assertSame([], $GLOBALS['wp_test_http_calls']);
    }

    public function test_detect_sends_bearer_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => '[]', 'status' => 200],
        ];
        (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url'       => 'https://api.example/items',
            'auth_type' => 'bearer',
            'auth'      => ['token' => 'secret'],
        ]);
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('Bearer secret', $call['args']['headers']['Authorization']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/ApiRecordDetectorTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use WP_Error;

final class ApiRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(private readonly JsonRecordDetector $json)
    {
    }

    /**
     * @param  array<string, mixed> $config Expects `url`; optional `auth_type` + `auth`.
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $url = (string) ($config['url'] ?? '');
        if ('' === $url) {
            return [];
        }

        $response = wp_remote_get($url, $this->buildArgs($config));
        if ($response instanceof WP_Error) {
            return [];
        }

        $body = wp_remote_retrieve_body($response);
        return $this->json->detect(['body' => $body]);
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function buildArgs(array $config): array
    {
        $args = ['timeout' => 15, 'headers' => []];
        $authType = (string) ($config['auth_type'] ?? 'none');
        $auth = (array) ($config['auth'] ?? []);

        if ('bearer' === $authType && isset($auth['token'])) {
            $args['headers']['Authorization'] = 'Bearer ' . (string) $auth['token'];
        }
        if ('basic' === $authType && isset($auth['username'], $auth['password'])) {
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found
            $args['headers']['Authorization'] = 'Basic ' . base64_encode($auth['username'] . ':' . $auth['password']);
        }

        return $args;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/ApiRecordDetectorTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/ApiRecordDetector.php tests/Unit/Detectors/ApiRecordDetectorTest.php
git commit -m "feat(slice-b2): add ApiRecordDetector with one-shot probe request"
```

---

## Task 15: DetectorRegistry — TDD

**Files:**
- Create: `src/Detectors/DetectorRegistry.php`
- Create: `tests/Unit/Detectors/DetectorRegistryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use PHPUnit\Framework\TestCase;

final class DetectorRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_default_map_contains_api_file_xml_csv(): void
    {
        $map = DetectorRegistry::getInstance()->getDetectors();
        self::assertArrayHasKey('api', $map);
        self::assertArrayHasKey('file', $map);
        self::assertArrayHasKey('xml', $map);
        self::assertArrayHasKey('csv', $map);
        self::assertSame(ApiRecordDetector::class, $map['api']);
        self::assertSame(FileRecordDetector::class, $map['file']);
        self::assertSame(XmlRecordDetector::class, $map['xml']);
        self::assertSame(CsvRecordDetector::class, $map['csv']);
    }

    public function test_filter_can_add_custom_detector(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detectors'] = static fn (array $map): array => array_merge(
            $map,
            ['myformat' => 'Acme\\MyDetector']
        );
        $map = DetectorRegistry::getInstance()->getDetectors();
        self::assertSame('Acme\\MyDetector', $map['myformat']);
    }

    public function test_has_reflects_filter_additions(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detectors'] = static fn (array $map): array => array_merge(
            $map,
            ['myformat' => 'Acme\\MyDetector']
        );
        self::assertTrue(DetectorRegistry::getInstance()->has('myformat'));
        self::assertFalse(DetectorRegistry::getInstance()->has('unknown'));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/DetectorRegistryTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class DetectorRegistry
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * @return array<string, class-string>
     */
    public function getDetectors(): array
    {
        $default = [
            'api'  => ApiRecordDetector::class,
            'file' => FileRecordDetector::class,
            'xml'  => XmlRecordDetector::class,
            'csv'  => CsvRecordDetector::class,
        ];
        /** @var array<string, class-string> $filtered */
        $filtered = apply_filters('flux_importer/detectors', $default);
        return $filtered;
    }

    public function has(string $type): bool
    {
        return isset($this->getDetectors()[$type]);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/DetectorRegistryTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Detectors/DetectorRegistry.php tests/Unit/Detectors/DetectorRegistryTest.php
git commit -m "feat(slice-b2): add DetectorRegistry with flux_importer/detectors filter"
```

---

## Task 16: DetectorFactory — TDD

**Files:**
- Create: `src/Core/Exceptions/DetectorFactoryException.php`
- Create: `src/Detectors/DetectorFactory.php`
- Create: `tests/Unit/Detectors/DetectorFactoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Core\Exceptions\DetectorFactoryException;
use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\RecordPathDetectorInterface;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class DetectorFactoryTest extends TestCase
{
    private DetectorFactory $factory;

    protected function setUp(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];

        $reader = new FilesystemReader();
        $json   = new JsonRecordDetector();
        $xml    = new XmlRecordDetector($reader);
        $csv    = new CsvRecordDetector();

        $this->factory = new DetectorFactory(
            DetectorRegistry::getInstance(),
            [
                ApiRecordDetector::class  => fn (): ApiRecordDetector  => new ApiRecordDetector($json),
                XmlRecordDetector::class  => fn (): XmlRecordDetector  => $xml,
                CsvRecordDetector::class  => fn (): CsvRecordDetector  => $csv,
                FileRecordDetector::class => fn (): FileRecordDetector => new FileRecordDetector($xml, $json, $csv, $reader),
            ]
        );
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_create_returns_xml_detector_for_xml_type(): void
    {
        $detector = $this->factory->create('xml', ['path' => '/tmp/x.xml']);
        self::assertInstanceOf(XmlRecordDetector::class, $detector);
    }

    public function test_create_returns_file_detector_for_file_type(): void
    {
        $detector = $this->factory->create('file', ['file_type' => 'json', 'path' => '/tmp/x.json']);
        self::assertInstanceOf(FileRecordDetector::class, $detector);
    }

    public function test_create_throws_for_unknown_type(): void
    {
        $this->expectException(DetectorFactoryException::class);
        $this->factory->create('notreal', []);
    }

    public function test_detector_class_filter_overrides_resolution(): void
    {
        $custom = new class () implements RecordPathDetectorInterface {
            public function detect(array $config): array
            {
                return [];
            }
        };
        $GLOBALS['wp_test_filters']['flux_importer/detector_class'] = static function (string $class, string $type, array $config) use ($custom): string|object {
            return 'xml' === $type ? $custom : $class;
        };
        $detector = $this->factory->create('xml', []);
        self::assertSame($custom, $detector);
    }

    public function test_create_throws_when_filter_returns_non_detector(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detector_class'] = static fn (): string => 'stdClass';
        $this->expectException(DetectorFactoryException::class);
        $this->factory->create('xml', []);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Detectors/DetectorFactoryTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement exception**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

use RuntimeException;

final class DetectorFactoryException extends RuntimeException
{
}
```

- [ ] **Step 4: Implement DetectorFactory**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use FluxImporter\Core\Exceptions\DetectorFactoryException;

final class DetectorFactory
{
    /**
     * @param array<class-string, callable(): RecordPathDetectorInterface> $builders
     *        Map from default detector class → factory closure. Lets the DI container
     *        inject collaborators (FilesystemReader, JsonRecordDetector, etc.).
     */
    public function __construct(
        private readonly DetectorRegistry $registry,
        private readonly array $builders
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function create(string $type, array $config): RecordPathDetectorInterface
    {
        $map = $this->registry->getDetectors();
        if (! isset($map[$type])) {
            throw new DetectorFactoryException(sprintf('Unknown detector type: %s', $type));
        }

        /** @var mixed $resolved */
        $resolved = apply_filters('flux_importer/detector_class', $map[$type], $type, $config);

        if ($resolved instanceof RecordPathDetectorInterface) {
            return $resolved;
        }

        if (! is_string($resolved) || ! class_exists($resolved)) {
            throw new DetectorFactoryException(sprintf('Invalid detector for type: %s', $type));
        }

        $instance = isset($this->builders[$resolved])
            ? ($this->builders[$resolved])()
            : new $resolved();

        if (! $instance instanceof RecordPathDetectorInterface) {
            throw new DetectorFactoryException(sprintf('Class %s is not a RecordPathDetectorInterface', $resolved));
        }

        return $instance;
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Detectors/DetectorFactoryTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Core/Exceptions/DetectorFactoryException.php src/Detectors/DetectorFactory.php tests/Unit/Detectors/DetectorFactoryTest.php
git commit -m "feat(slice-b2): add DetectorFactory with flux_importer/detector_class filter"
```

---

## Task 17: ImportersEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/ImportersEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/ImportersEndpointTest.php`

This endpoint registers six routes under `wp/v2/fluximporter`:
- `GET /importers` — list
- `GET /importers/{id}` — read
- `POST /importers` — create (lax; only `name` required)
- `PUT /importers/{id}` and `PATCH /importers/{id}` — update (runs validator if resulting status === 'published')
- `DELETE /importers/{id}` — remove
- `POST /importers/{id}/publish` — transition to published, runs validator

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportersEndpoint;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Storage\Repositories\ImporterRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class ImportersEndpointTest extends TestCase
{
    private ImporterRepository $repo;
    private ImportersEndpoint $endpoint;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        SourceRegistry::reset();
        $this->repo = new ImporterRepository($wpdb);
        $this->endpoint = new ImportersEndpoint(
            $this->repo,
            new ImporterValidator(new SourceFactory(), SourceRegistry::getInstance())
        );
    }

    public function test_register_registers_six_routes(): void
    {
        $GLOBALS['wp_test_calls']['register_rest_route'] = [];
        $this->endpoint->register();
        self::assertGreaterThanOrEqual(6, count($GLOBALS['wp_test_calls']['register_rest_route'] ?? []));
    }

    public function test_create_accepts_name_only_and_returns_draft(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'New Importer');
        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertSame('New Importer', $data['name']);
        self::assertSame('draft', $data['status']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $data['id']);
    }

    public function test_create_returns_400_when_name_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('name_required', $resp->get_error_code());
    }

    public function test_list_returns_all_importers(): void
    {
        $this->repo->create(['id' => 'u1', 'name' => 'A']);
        $this->repo->create(['id' => 'u2', 'name' => 'B']);
        $resp = $this->endpoint->list(new WP_REST_Request('GET', ''));
        self::assertCount(2, $resp->get_data()['data']);
    }

    public function test_get_returns_importer_by_id(): void
    {
        $this->repo->create(['id' => 'u3', 'name' => 'C']);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'u3');
        $resp = $this->endpoint->get($req);
        self::assertSame('C', $resp->get_data()['data']['name']);
    }

    public function test_get_returns_404_when_missing(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'nope');
        $resp = $this->endpoint->get($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_found', $resp->get_error_code());
    }

    public function test_update_patches_draft_fields(): void
    {
        $this->repo->create(['id' => 'u4', 'name' => 'X']);
        $req = new WP_REST_Request('PUT', '');
        $req->set_param('id', 'u4');
        $req->set_param('name', 'Y');
        $req->set_param('post_type', 'page');
        $resp = $this->endpoint->update($req);
        $data = $resp->get_data()['data'];
        self::assertSame('Y', $data['name']);
        self::assertSame('page', $data['post_type']);
    }

    public function test_delete_removes_row(): void
    {
        $this->repo->create(['id' => 'u5', 'name' => 'D']);
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', 'u5');
        $resp = $this->endpoint->delete($req);
        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find('u5'));
    }

    public function test_publish_returns_422_with_error_map_for_invalid_importer(): void
    {
        $this->repo->create(['id' => 'u6', 'name' => 'Invalid']);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'u6');
        $resp = $this->endpoint->publish($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        $data = $resp->get_error_data();
        self::assertSame(422, $data['status']);
        self::assertArrayHasKey('source_type', $data['errors']);
    }

    public function test_publish_promotes_valid_importer(): void
    {
        $this->repo->create([
            'id'            => 'u7',
            'name'          => 'Ready',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'u7');
        $resp = $this->endpoint->publish($req);
        self::assertSame('published', $resp->get_data()['data']['status']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportersEndpointTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\Uuid;
use FluxImporter\Storage\Repositories\ImporterRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ImportersEndpoint extends BaseEndpoint
{
    /** @var list<string> Fields that may be set on create/update (everything except server-managed cols). */
    private const WRITABLE = [
        'name', 'source_type', 'source_config', 'field_mapping',
        'post_type', 'unique_field', 'status', 'settings',
    ];

    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly ImporterValidator $validator
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('importers', ['methods' => 'GET',  'callback' => [$this, 'list']]);
        $this->registerRoute('importers', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('importers/(?P<id>[0-9a-f-]{36})', ['methods' => 'GET',    'callback' => [$this, 'get']]);
        $this->registerRoute('importers/(?P<id>[0-9a-f-]{36})', ['methods' => 'PUT,PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute('importers/(?P<id>[0-9a-f-]{36})', ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
        $this->registerRoute('importers/(?P<id>[0-9a-f-]{36})/publish', ['methods' => 'POST', 'callback' => [$this, 'publish']]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success($this->importers->all());
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->importers->find((string) $request->get_param('id'));
        if (null === $row) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        return $this->success($row);
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $name = (string) ($request->get_param('name') ?? '');
        if ('' === $name) {
            return $this->error('name_required', 'The "name" field is required', 400);
        }
        $data = $this->pickWritable($request->get_params());
        $data['id'] = Uuid::v4();
        $data['name'] = $name;
        $data['status'] = 'draft';
        $id = $this->importers->create($data);
        return $this->success($this->importers->find($id), 201);
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        $existing = $this->importers->find($id);
        if (null === $existing) {
            return $this->error('not_found', 'Importer not found', 404);
        }

        $patch = $this->pickWritable($request->get_params());
        $merged = array_merge($existing, $patch);

        if ('published' === (string) ($merged['status'] ?? '')) {
            $errors = $this->validator->validateForPublish($merged);
            if ([] !== $errors) {
                return $this->error('validation_failed', 'Importer is not valid', 422, ['errors' => $errors]);
            }
        }

        $this->importers->update($id, $patch);
        return $this->success($this->importers->find($id));
    }

    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        if (null === $this->importers->find($id)) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        $this->importers->delete($id);
        return $this->success(['deleted' => true]);
    }

    public function publish(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        $row = $this->importers->find($id);
        if (null === $row) {
            return $this->error('not_found', 'Importer not found', 404);
        }
        $errors = $this->validator->validateForPublish($row);
        if ([] !== $errors) {
            return $this->error('validation_failed', 'Importer is not valid', 422, ['errors' => $errors]);
        }
        $this->importers->update($id, ['status' => 'published']);
        return $this->success($this->importers->find($id));
    }

    /**
     * @param  array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function pickWritable(array $params): array
    {
        return array_intersect_key($params, array_flip(self::WRITABLE));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/ImportersEndpointTest.php`
Expected: `OK (10 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Api/Endpoints/ImportersEndpoint.php tests/Unit/Api/Endpoints/ImportersEndpointTest.php
git commit -m "feat(slice-b2): add ImportersEndpoint with publish validation"
```

---

## Task 18: FileUploadEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/FileUploadEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/FileUploadEndpointTest.php`

Upload flow:
1. Read `$_FILES['file']` (or `WP_REST_Request::get_file_params()['file']`).
2. Check extension against `.json|.xml|.csv` and MIME via `wp_check_filetype`.
3. Check size ≤ `wp_max_upload_size()`.
4. Call `wp_handle_upload`.
5. Rename to `{next_id}-{sha256-first-12}.{ext}` on disk (computed from the just-uploaded file).
6. Insert into `FileRepository` with preserved original name.

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FileUploadEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FileUploadEndpointTest extends TestCase
{
    private FileRepository $repo;
    private FileUploadEndpoint $endpoint;
    private string $uploadDir = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->endpoint = new FileUploadEndpoint($this->repo);

        $this->uploadDir = sys_get_temp_dir() . '/flux-b2-' . uniqid();
        mkdir($this->uploadDir);
        $GLOBALS['wp_test_uploads_base'] = $this->uploadDir;
        $GLOBALS['wp_test_max_upload_size'] = 2 * 1024 * 1024;
        $GLOBALS['wp_test_upload_override'] = null;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->uploadDir);
    }

    /**
     * @return array{name:string,tmp_name:string,error:int,size:int,type:string}
     */
    private function fixtureFile(string $name, string $contents, string $mime): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, $contents);
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($contents), 'type' => $mime];
    }

    public function test_upload_stores_file_and_returns_row(): void
    {
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertSame('records.json', $data['name']);
        self::assertStringEndsWith('.json', $data['filename']);
        self::assertFileExists($data['path']);
        self::assertGreaterThan(0, $data['id']);
    }

    public function test_upload_rejects_disallowed_mime(): void
    {
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('virus.exe', 'MZ...', 'application/x-msdownload')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_type', $resp->get_error_code());
    }

    public function test_upload_rejects_oversize_file(): void
    {
        $GLOBALS['wp_test_max_upload_size'] = 4; // 4 bytes
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_too_large', $resp->get_error_code());
    }

    public function test_upload_rejects_missing_file(): void
    {
        $GLOBALS['wp_test_files'] = [];
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_missing', $resp->get_error_code());
    }

    public function test_upload_rejects_when_wp_handle_upload_errors(): void
    {
        $GLOBALS['wp_test_upload_override'] = ['error' => 'move failed'];
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('upload_failed', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Add file params accessor to WP_REST_Request stub**

Edit `tests/wp-classes.php`, inside the `WP_REST_Request` class add:

```php
/**
 * @return array<string, array{name:string,tmp_name:string,error:int,size:int,type:string}>
 */
public function get_file_params(): array
{
    return $GLOBALS['wp_test_files'] ?? [];
}
```

- [ ] **Step 3: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FileUploadEndpointTest.php`
Expected: error — class not found.

- [ ] **Step 4: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FileUploadEndpoint extends BaseEndpoint
{
    private const ALLOWED_MIMES = [
        'application/json',
        'application/xml',
        'text/xml',
        'text/csv',
        'application/csv',
    ];

    private const ALLOWED_EXTS = ['json', 'xml', 'csv'];

    public function __construct(private readonly FileRepository $files)
    {
    }

    public function register(): void
    {
        $this->registerRoute('files', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $files = $request->get_file_params();
        $file = $files['file'] ?? null;
        if (! is_array($file) || ! isset($file['tmp_name'], $file['name'], $file['size'])) {
            return $this->error('file_missing', 'No file uploaded', 400);
        }

        $ext = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $detected = wp_check_filetype((string) $file['name']);
        if (! in_array($ext, self::ALLOWED_EXTS, true) || false === $detected['type'] || ! in_array($detected['type'], self::ALLOWED_MIMES, true)) {
            return $this->error('invalid_type', 'Only .json / .xml / .csv files are allowed', 400);
        }

        if ((int) $file['size'] > wp_max_upload_size()) {
            return $this->error('file_too_large', 'File exceeds maximum upload size', 413);
        }

        $uploaded = wp_handle_upload($file, ['test_form' => false]);
        if (! isset($uploaded['file']) || isset($uploaded['error'])) {
            $msg = isset($uploaded['error']) ? (string) $uploaded['error'] : 'Upload failed';
            return $this->error('upload_failed', $msg, 500);
        }

        $originalName = (string) $file['name'];
        $uploadedPath = (string) $uploaded['file'];
        $sha = substr(hash_file('sha256', $uploadedPath), 0, 12);

        $id = $this->files->create([
            'name'     => $originalName,
            'filename' => basename($uploadedPath),
            'path'     => $uploadedPath,
            'type'     => (string) $detected['type'],
            'size'     => (int) $file['size'],
        ]);

        $hashedName = sprintf('%d-%s.%s', $id, $sha, $ext);
        $finalPath = dirname($uploadedPath) . '/' . $hashedName;
        if ($uploadedPath !== $finalPath) {
            @rename($uploadedPath, $finalPath);
            $this->files->delete($id);
            $id = $this->files->create([
                'name'     => $originalName,
                'filename' => $hashedName,
                'path'     => $finalPath,
                'type'     => (string) $detected['type'],
                'size'     => (int) $file['size'],
            ]);
        }

        return $this->success($this->files->find($id), 201);
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FileUploadEndpointTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Endpoints/FileUploadEndpoint.php tests/Unit/Api/Endpoints/FileUploadEndpointTest.php tests/wp-classes.php
git commit -m "feat(slice-b2): add FileUploadEndpoint with MIME allowlist"
```

---

## Task 19: FileDeleteEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/FileDeleteEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/FileDeleteEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FileDeleteEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FileDeleteEndpointTest extends TestCase
{
    private FileRepository $repo;
    private FileDeleteEndpoint $endpoint;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->endpoint = new FileDeleteEndpoint($this->repo);
    }

    public function test_delete_removes_row_and_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'del');
        file_put_contents($path, 'x');
        $id = $this->repo->create(['name' => 'x', 'filename' => 'x', 'path' => $path, 'type' => 'application/json', 'size' => 1]);

        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find($id));
        self::assertFileDoesNotExist($path);
    }

    public function test_delete_returns_404_when_missing(): void
    {
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', 9999);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_found', $resp->get_error_code());
    }

    public function test_delete_row_even_when_disk_file_already_gone(): void
    {
        $id = $this->repo->create(['name' => 'x', 'filename' => 'x', 'path' => '/nonexistent', 'type' => 'application/json', 'size' => 1]);
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find($id));
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FileDeleteEndpointTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FileDeleteEndpoint extends BaseEndpoint
{
    public function __construct(private readonly FileRepository $files)
    {
    }

    public function register(): void
    {
        $this->registerRoute('files/(?P<id>\d+)', ['methods' => 'DELETE', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $row = $this->files->find($id);
        if (null === $row) {
            return $this->error('not_found', 'File not found', 404);
        }
        wp_delete_file((string) $row['path']);
        $this->files->delete($id);
        return $this->success(['deleted' => true]);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/FileDeleteEndpointTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Api/Endpoints/FileDeleteEndpoint.php tests/Unit/Api/Endpoints/FileDeleteEndpointTest.php
git commit -m "feat(slice-b2): add FileDeleteEndpoint"
```

---

## Task 20: DetectRecordPathEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/DetectRecordPathEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/DetectRecordPathEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\DetectRecordPathEndpoint;
use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class DetectRecordPathEndpointTest extends TestCase
{
    private FileRepository $files;
    private DetectRecordPathEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        DetectorRegistry::reset();
        $this->files = new FileRepository($wpdb);

        $reader = new FilesystemReader();
        $json   = new JsonRecordDetector();
        $xml    = new XmlRecordDetector($reader);
        $csv    = new CsvRecordDetector();
        $file   = new FileRecordDetector($xml, $json, $csv, $reader);

        $factory = new DetectorFactory(DetectorRegistry::getInstance(), [
            ApiRecordDetector::class  => fn (): ApiRecordDetector  => new ApiRecordDetector($json),
            XmlRecordDetector::class  => fn (): XmlRecordDetector  => $xml,
            CsvRecordDetector::class  => fn (): CsvRecordDetector  => $csv,
            FileRecordDetector::class => fn (): FileRecordDetector => $file,
        ]);

        $this->endpoint = new DetectRecordPathEndpoint($factory, new FileResolver($this->files));
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_detect_by_file_id_resolves_path_and_routes_to_file_detector(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'det');
        file_put_contents($this->tmp, '<?xml version="1.0"?><r><p><n>1</n></p><p><n>2</n></p></r>');
        $fileId = $this->files->create(['name' => 'x.xml', 'filename' => 'x.xml', 'path' => $this->tmp, 'type' => 'application/xml', 'size' => 64]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'xml']);

        $resp = $this->endpoint->handle($req);
        $candidates = $resp->get_data()['data'];
        self::assertNotEmpty($candidates);
        self::assertSame('/r/p', $candidates[0]['path']);
    }

    public function test_detect_returns_422_when_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('config', []);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_detect_returns_404_for_unknown_type(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'notreal');
        $req->set_param('config', []);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('unknown_type', $resp->get_error_code());
    }

    public function test_detect_returns_422_when_file_id_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => 9999, 'file_type' => 'json']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/DetectRecordPathEndpointTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\DetectorFactoryException;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Storage\FileResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class DetectRecordPathEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly DetectorFactory $factory,
        private readonly FileResolver $resolver
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('detect-record-path', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "type" field is required', 422);
        }
        $config = (array) ($request->get_param('config') ?? []);

        try {
            $config = $this->resolver->resolve($config);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        try {
            $detector = $this->factory->create($type, $config);
        } catch (DetectorFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        return $this->success($detector->detect($config));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/DetectRecordPathEndpointTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Api/Endpoints/DetectRecordPathEndpoint.php tests/Unit/Api/Endpoints/DetectRecordPathEndpointTest.php
git commit -m "feat(slice-b2): add DetectRecordPathEndpoint"
```

---

## Task 21: PreviewRecordsEndpoint — TDD

**Files:**
- Create: `src/Api/Endpoints/PreviewRecordsEndpoint.php`
- Create: `tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PreviewRecordsEndpoint;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class PreviewRecordsEndpointTest extends TestCase
{
    private FileRepository $files;
    private PreviewRecordsEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->files = new FileRepository($wpdb);
        $this->endpoint = new PreviewRecordsEndpoint(new SourceFactory(), new FileResolver($this->files));
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_preview_file_source_returns_records(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,a\n2,b\n3,c\n");
        $fileId = $this->files->create(['name' => 'x.csv', 'filename' => 'x.csv', 'path' => $this->tmp, 'type' => 'text/csv', 'size' => 20]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('limit', 2);

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertCount(2, $data);
        self::assertSame('a', $data[0]['name']);
    }

    public function test_preview_default_limit_is_10(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ["id,n"];
        for ($i = 1; $i <= 20; $i++) {
            $lines[] = "$i,x";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create(['name' => 'x.csv', 'filename' => 'x.csv', 'path' => $this->tmp, 'type' => 'text/csv', 'size' => 100]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(10, $data);
    }

    public function test_preview_limit_is_capped_at_100(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ["id,n"];
        for ($i = 1; $i <= 200; $i++) {
            $lines[] = "$i,x";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create(['name' => 'x.csv', 'filename' => 'x.csv', 'path' => $this->tmp, 'type' => 'text/csv', 'size' => 1000]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('limit', 500);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(100, $data);
    }

    public function test_preview_returns_422_when_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_preview_returns_422_when_file_id_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => 9999, 'file_type' => 'csv']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`
Expected: error — class not found.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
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
        private readonly FileResolver $resolver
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

        return $this->success(array_slice($source->fetch(), 0, $limit));
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php`
Expected: `OK (5 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Api/Endpoints/PreviewRecordsEndpoint.php tests/Unit/Api/Endpoints/PreviewRecordsEndpointTest.php
git commit -m "feat(slice-b2): add PreviewRecordsEndpoint"
```

---

## Task 22: Wire services and endpoints into the container — TDD

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Extend PluginTest with assertions for new bindings**

In `tests/Unit/PluginTest.php` add (or append to the existing binding-resolution test):

```php
public function test_container_resolves_slice_b2_services(): void
{
    $c = \FluxImporter\Plugin::getInstance()->container();
    self::assertInstanceOf(\FluxImporter\Storage\Repositories\ImporterRepository::class, $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class));
    self::assertInstanceOf(\FluxImporter\Storage\Repositories\FileRepository::class, $c->get(\FluxImporter\Storage\Repositories\FileRepository::class));
    self::assertInstanceOf(\FluxImporter\Storage\Repositories\LogRepository::class, $c->get(\FluxImporter\Storage\Repositories\LogRepository::class));
    self::assertInstanceOf(\FluxImporter\Storage\FileResolver::class, $c->get(\FluxImporter\Storage\FileResolver::class));
    self::assertInstanceOf(\FluxImporter\Core\ImporterValidator::class, $c->get(\FluxImporter\Core\ImporterValidator::class));
    self::assertInstanceOf(\FluxImporter\Detectors\DetectorRegistry::class, $c->get(\FluxImporter\Detectors\DetectorRegistry::class));
    self::assertInstanceOf(\FluxImporter\Detectors\DetectorFactory::class, $c->get(\FluxImporter\Detectors\DetectorFactory::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\ImportersEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\ImportersEndpoint::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\FileUploadEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\FileUploadEndpoint::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\FileDeleteEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\FileDeleteEndpoint::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class));
    self::assertInstanceOf(\FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class, $c->get(\FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class));
}
```

Note: `Plugin::getInstance` returns a singleton, so other tests will have set `$wpdb` already. If `PluginTest` doesn't currently initialise `$wpdb`, add `global $wpdb; $wpdb = new \wpdb();` to its `setUp` before constructing the plugin.

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: failures — new bindings not registered.

- [ ] **Step 3: Update `Plugin::registerCoreServices`**

Replace the body of `registerCoreServices()` in `src/Plugin.php` with:

```php
private function registerCoreServices(): void
{
    $version = defined('FLUX_IMPORTER_DB_VERSION') ? (int) FLUX_IMPORTER_DB_VERSION : 3;

    $this->container->set(
        Migrator::class,
        static fn (): Migrator => new Migrator(currentVersion: $version),
    );

    $this->container->set(
        SourceFactory::class,
        static fn (): SourceFactory => new SourceFactory(),
    );

    $this->container->set(
        SourceRegistry::class,
        static fn (): SourceRegistry => SourceRegistry::getInstance(),
    );

    // Slice B2 — file-reader + processors + detectors.
    $this->container->set(
        \FluxImporter\Utils\FilesystemReader::class,
        static fn (): \FluxImporter\Utils\FilesystemReader => new \FluxImporter\Utils\FilesystemReader(),
    );
    $this->container->set(
        \FluxImporter\Detectors\JsonRecordDetector::class,
        static fn (): \FluxImporter\Detectors\JsonRecordDetector => new \FluxImporter\Detectors\JsonRecordDetector(),
    );
    $this->container->set(
        \FluxImporter\Detectors\CsvRecordDetector::class,
        static fn (): \FluxImporter\Detectors\CsvRecordDetector => new \FluxImporter\Detectors\CsvRecordDetector(),
    );
    $this->container->set(
        \FluxImporter\Detectors\XmlRecordDetector::class,
        static fn (Container $c): \FluxImporter\Detectors\XmlRecordDetector =>
            new \FluxImporter\Detectors\XmlRecordDetector($c->get(\FluxImporter\Utils\FilesystemReader::class)),
    );
    $this->container->set(
        \FluxImporter\Detectors\FileRecordDetector::class,
        static fn (Container $c): \FluxImporter\Detectors\FileRecordDetector =>
            new \FluxImporter\Detectors\FileRecordDetector(
                $c->get(\FluxImporter\Detectors\XmlRecordDetector::class),
                $c->get(\FluxImporter\Detectors\JsonRecordDetector::class),
                $c->get(\FluxImporter\Detectors\CsvRecordDetector::class),
                $c->get(\FluxImporter\Utils\FilesystemReader::class)
            ),
    );
    $this->container->set(
        \FluxImporter\Detectors\ApiRecordDetector::class,
        static fn (Container $c): \FluxImporter\Detectors\ApiRecordDetector =>
            new \FluxImporter\Detectors\ApiRecordDetector($c->get(\FluxImporter\Detectors\JsonRecordDetector::class)),
    );
    $this->container->set(
        \FluxImporter\Detectors\DetectorRegistry::class,
        static fn (): \FluxImporter\Detectors\DetectorRegistry => \FluxImporter\Detectors\DetectorRegistry::getInstance(),
    );
    $this->container->set(
        \FluxImporter\Detectors\DetectorFactory::class,
        static fn (Container $c): \FluxImporter\Detectors\DetectorFactory => new \FluxImporter\Detectors\DetectorFactory(
            $c->get(\FluxImporter\Detectors\DetectorRegistry::class),
            [
                \FluxImporter\Detectors\ApiRecordDetector::class  => fn () => $c->get(\FluxImporter\Detectors\ApiRecordDetector::class),
                \FluxImporter\Detectors\XmlRecordDetector::class  => fn () => $c->get(\FluxImporter\Detectors\XmlRecordDetector::class),
                \FluxImporter\Detectors\CsvRecordDetector::class  => fn () => $c->get(\FluxImporter\Detectors\CsvRecordDetector::class),
                \FluxImporter\Detectors\FileRecordDetector::class => fn () => $c->get(\FluxImporter\Detectors\FileRecordDetector::class),
            ]
        ),
    );

    // Slice B2 — repositories + validator + resolver.
    /** @var \wpdb $wpdb */
    global $wpdb;
    $wpdbRef = $wpdb;
    $this->container->set(
        \FluxImporter\Storage\Repositories\ImporterRepository::class,
        static fn (): \FluxImporter\Storage\Repositories\ImporterRepository =>
            new \FluxImporter\Storage\Repositories\ImporterRepository($wpdbRef),
    );
    $this->container->set(
        \FluxImporter\Storage\Repositories\FileRepository::class,
        static fn (): \FluxImporter\Storage\Repositories\FileRepository =>
            new \FluxImporter\Storage\Repositories\FileRepository($wpdbRef),
    );
    $this->container->set(
        \FluxImporter\Storage\Repositories\LogRepository::class,
        static fn (): \FluxImporter\Storage\Repositories\LogRepository =>
            new \FluxImporter\Storage\Repositories\LogRepository($wpdbRef),
    );
    $this->container->set(
        \FluxImporter\Storage\FileResolver::class,
        static fn (Container $c): \FluxImporter\Storage\FileResolver =>
            new \FluxImporter\Storage\FileResolver($c->get(\FluxImporter\Storage\Repositories\FileRepository::class)),
    );
    $this->container->set(
        \FluxImporter\Core\ImporterValidator::class,
        static fn (Container $c): \FluxImporter\Core\ImporterValidator =>
            new \FluxImporter\Core\ImporterValidator(
                $c->get(SourceFactory::class),
                $c->get(SourceRegistry::class)
            ),
    );

    // Slice B2 — endpoints.
    $this->container->set(
        \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
        static fn (Container $c): \FluxImporter\Api\Endpoints\ImportersEndpoint =>
            new \FluxImporter\Api\Endpoints\ImportersEndpoint(
                $c->get(\FluxImporter\Storage\Repositories\ImporterRepository::class),
                $c->get(\FluxImporter\Core\ImporterValidator::class)
            ),
    );
    $this->container->set(
        \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
        static fn (Container $c): \FluxImporter\Api\Endpoints\FileUploadEndpoint =>
            new \FluxImporter\Api\Endpoints\FileUploadEndpoint(
                $c->get(\FluxImporter\Storage\Repositories\FileRepository::class)
            ),
    );
    $this->container->set(
        \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
        static fn (Container $c): \FluxImporter\Api\Endpoints\FileDeleteEndpoint =>
            new \FluxImporter\Api\Endpoints\FileDeleteEndpoint(
                $c->get(\FluxImporter\Storage\Repositories\FileRepository::class)
            ),
    );
    $this->container->set(
        \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
        static fn (Container $c): \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint =>
            new \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint(
                $c->get(\FluxImporter\Detectors\DetectorFactory::class),
                $c->get(\FluxImporter\Storage\FileResolver::class)
            ),
    );
    $this->container->set(
        \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
        static fn (Container $c): \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint =>
            new \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint(
                $c->get(SourceFactory::class),
                $c->get(\FluxImporter\Storage\FileResolver::class)
            ),
    );

    $endpoints = [
        \FluxImporter\Api\Endpoints\ImportersEndpoint::class,
        \FluxImporter\Api\Endpoints\FileUploadEndpoint::class,
        \FluxImporter\Api\Endpoints\FileDeleteEndpoint::class,
        \FluxImporter\Api\Endpoints\DetectRecordPathEndpoint::class,
        \FluxImporter\Api\Endpoints\PreviewRecordsEndpoint::class,
    ];
    $this->container->set(
        RestController::class,
        static fn (Container $c): RestController => new RestController($c, $endpoints),
    );
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `composer test`
Expected: all tests pass including the new binding assertions.

- [ ] **Step 5: Run full gate**

Run: `composer phpstan && composer style:check`
Expected: both green.

- [ ] **Step 6: Commit**

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git commit -m "feat(slice-b2): bind B2 services and endpoints into the container"
```

---

## Task 23: Integration test — end-to-end importer flow

**Files:**
- Create: `tests/Integration/ImporterLifecycleTest.php`
- Create: `tests/Fixtures/products.xml`

- [ ] **Step 1: Create fixture**

`tests/Fixtures/products.xml`:

```xml
<?xml version="1.0"?>
<catalog>
  <product><sku>A1</sku><name>Alpha</name></product>
  <product><sku>B2</sku><name>Bravo</name></product>
  <product><sku>C3</sku><name>Charlie</name></product>
</catalog>
```

- [ ] **Step 2: Write the integration test**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Integration;

use FluxImporter\Api\Endpoints\DetectRecordPathEndpoint;
use FluxImporter\Api\Endpoints\FileUploadEndpoint;
use FluxImporter\Api\Endpoints\ImportersEndpoint;
use FluxImporter\Api\Endpoints\PreviewRecordsEndpoint;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Plugin;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_REST_Request;

final class ImporterLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        SourceRegistry::reset();
        DetectorRegistry::reset();

        // Reset Plugin singleton so bindings pick up the fresh $wpdb.
        $ref = new ReflectionClass(Plugin::class);
        $prop = $ref->getProperty('instance');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $GLOBALS['wp_test_uploads_base'] = sys_get_temp_dir() . '/flux-integ-' . uniqid();
        mkdir($GLOBALS['wp_test_uploads_base']);
    }

    protected function tearDown(): void
    {
        foreach (glob($GLOBALS['wp_test_uploads_base'] . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($GLOBALS['wp_test_uploads_base']);
    }

    public function test_upload_detect_preview_create_publish_round_trip(): void
    {
        $container = Plugin::getInstance()->container();

        $uploadEndpoint   = $container->get(FileUploadEndpoint::class);
        $detectEndpoint   = $container->get(DetectRecordPathEndpoint::class);
        $previewEndpoint  = $container->get(PreviewRecordsEndpoint::class);
        $importersEndpoint = $container->get(ImportersEndpoint::class);

        // 1. Upload products.xml
        $fixture = __DIR__ . '/../Fixtures/products.xml';
        $tmp = tempnam(sys_get_temp_dir(), 'int');
        copy($fixture, $tmp);
        $GLOBALS['wp_test_files'] = [
            'file' => [
                'name' => 'products.xml', 'tmp_name' => $tmp, 'error' => 0,
                'size' => filesize($fixture), 'type' => 'application/xml',
            ],
        ];
        $uploadResp = $uploadEndpoint->handle(new WP_REST_Request('POST', ''));
        $file = $uploadResp->get_data()['data'];
        self::assertIsInt($file['id']);

        // 2. Detect record path.
        $detectReq = new WP_REST_Request('POST', '');
        $detectReq->set_param('type', 'file');
        $detectReq->set_param('config', ['file_id' => $file['id'], 'file_type' => 'xml']);
        $candidates = $detectEndpoint->handle($detectReq)->get_data()['data'];
        self::assertSame('/catalog/product', $candidates[0]['path']);

        // 3. Preview records — XmlSource uses xpath/record_path config.
        $previewReq = new WP_REST_Request('POST', '');
        $previewReq->set_param('type', 'file');
        $previewReq->set_param('config', [
            'file_id'     => $file['id'],
            'file_type'   => 'xml',
            'element_path' => '/catalog/product',
        ]);
        $previewReq->set_param('limit', 3);
        $previewResp = $previewEndpoint->handle($previewReq);
        self::assertCount(3, $previewResp->get_data()['data']);

        // 4. Create draft importer.
        $createReq = new WP_REST_Request('POST', '');
        $createReq->set_param('name', 'Products');
        $created = $importersEndpoint->create($createReq)->get_data()['data'];
        self::assertSame('draft', $created['status']);

        // 5. Patch with full config.
        $updateReq = new WP_REST_Request('PATCH', '');
        $updateReq->set_param('id', $created['id']);
        $updateReq->set_param('source_type', 'file');
        $updateReq->set_param('source_config', [
            'file_id'     => $file['id'],
            'file_type'   => 'xml',
            'element_path' => '/catalog/product',
        ]);
        $updateReq->set_param('field_mapping', ['title' => 'name', 'sku' => 'sku']);
        $updateReq->set_param('post_type', 'product');
        $updateReq->set_param('unique_field', 'sku');
        $importersEndpoint->update($updateReq);

        // 6. Publish.
        $publishReq = new WP_REST_Request('POST', '');
        $publishReq->set_param('id', $created['id']);
        $published = $importersEndpoint->publish($publishReq)->get_data()['data'];
        self::assertSame('published', $published['status']);
    }
}
```

- [ ] **Step 3: Run integration test**

Run: `vendor/bin/phpunit tests/Integration/ImporterLifecycleTest.php`
Expected: `OK (1 test)`. Config key `element_path` is what `XmlSource`/`FileSource` actually read (they also accept the camelCase alias `recordPath` — see `src/Sources/Xml/XmlSource.php:38` and `src/Sources/File/FileSource.php:46`).

- [ ] **Step 4: Commit**

```bash
git add tests/Integration/ImporterLifecycleTest.php tests/Fixtures/products.xml
git commit -m "test(slice-b2): add end-to-end importer lifecycle integration test"
```

---

## Task 24: Final gate

- [ ] **Step 1: Run full suite**

Run: `composer test`
Expected: `OK (~130+ tests)`.

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan`
Expected: level 8 clean, 0 errors.

- [ ] **Step 3: Run PHPCS**

Run: `composer style:check`
Expected: Itineris clean, 0 errors.

- [ ] **Step 4: If any gate fails**

Fix inline, re-run only the failing gate, then re-run `composer test` to confirm no regressions. Commit each fix as its own commit: `fix(slice-b2): <what>`.

- [ ] **Step 5: Push branch and open PR**

```bash
git push -u origin slice-b2-files-importers
gh pr create --base slice-a-foundations --title "Slice B2: Files + Importer CRUD + Detection/Preview Endpoints" --body "$(cat <<'EOF'
## Summary
- Adds FileRepository, ImporterRepository, LogRepository on top of the Slice A schema.
- Introduces FileResolver, ImporterValidator, and Uuid helpers.
- Adds the uniform record-path detection contract (`RecordPathDetectorInterface`, `DetectorRegistry`, `DetectorFactory`) with two new public filters (`flux_importer/detectors`, `flux_importer/detector_class`) and 5 built-in detectors.
- Adds 5 REST endpoints: importers CRUD + publish, file upload, file delete, detect-record-path, preview-records.
- Extends the test harness with an in-memory wpdb stub and upload stubs.

## Test plan
- [ ] `composer test` — ~130+ tests green
- [ ] `composer phpstan` — level 8 clean
- [ ] `composer style:check` — Itineris clean
- [ ] Round-trip integration test (`ImporterLifecycleTest`) exercises upload → detect → preview → create → publish
- [ ] Both detector filters (`flux_importer/detectors`, `flux_importer/detector_class`) are covered by unit tests

🤖 Generated with [Claude Code](https://claude.com/claude-code)
EOF
)"
```

---

## Self-Review Notes

- **Spec coverage:** Every decision in `2026-04-16-slice-b2-files-importers-design.md` has a matching task: lifecycle (Tasks 5, 8, 17); detector contract + filters (Tasks 9–16); detect/preview endpoints (Tasks 20, 21); file upload constraints (Task 18); `FilesystemReader` unchanged (reused from B1); UUIDv4 (Task 3); wpdb stub (Task 1); permissions (`BaseEndpoint::checkPermission` reused); FileResolver (Task 7).
- **Out-of-scope items preserved:** No log endpoint tasks; no filter/suggester; no WP-CLI; no Admin UI.
- **Config key alignment:** Task 23's integration test uses `element_path` for the XML record xpath, matching `XmlSource`/`FileSource` as shipped in B1.
- **Validation re-runs on every PATCH that keeps status=published** (see Task 17, `update()`).
