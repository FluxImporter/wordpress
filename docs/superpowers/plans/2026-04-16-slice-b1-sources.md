# Slice B1 — Sources + Registry + Factory Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the data-fetching pipeline — `SourceInterface`, four concrete sources (API/file/xml/csv), the registry + factory with the two public extension filters (`flux_importer_import_sources`, `flux_importer/source_class`), and the JSON/XML processors they rely on.

**Architecture:** Each source class is constructed with `new $class(array $config)` and implements `SourceInterface::fetch/validate/getMetadata`. File-backed sources read through a thin `FilesystemReader` wrapper; API source uses `wp_remote_get`/`wp_remote_post` (stubbed in tests via a response queue). A singleton `SourceRegistry` surfaces UI metadata (filterable by `flux_importer_import_sources`). A stateless `SourceFactory` resolves type → class via `flux_importer/source_class` and instantiates it.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10 with the WordPress stubs from Slice A (`tests/wp-functions.php`, `tests/wp-classes.php`).

---

## File Structure

### Created

| Path | Responsibility |
|------|---------------|
| `src/Sources/SourceInterface.php` | Interface: `fetch(): array`, `validate(): bool`, `getMetadata(): array` |
| `src/Utils/FilesystemReader.php` | Injectable file reader (encapsulates `file_get_contents`) |
| `src/Api/Services/JsonProcessor.php` | JSON decode + dot-notation `data_path` extraction |
| `src/Api/Services/XmlProcessor.php` | XML parse + XPath record extraction |
| `src/Core/Exceptions/SourceFactoryException.php` | Factory failure |
| `src/Core/Exceptions/XmlProcessorException.php` | XML parse failure |
| `src/Sources/Csv/CsvSource.php` | CSV file → records |
| `src/Sources/Xml/XmlSource.php` | XML file → records via XPath |
| `src/Sources/File/FileSource.php` | Polymorphic file source (dispatches by `file_type`) |
| `src/Sources/Api/ApiSource.php` | HTTP source with auth + pagination + JSON extraction |
| `src/Core/SourceFactory.php` | `create(type, config)` → SourceInterface; applies `flux_importer/source_class` |
| `src/Core/SourceRegistry.php` | Singleton UI metadata registry; applies `flux_importer_import_sources` |
| `tests/Unit/...` | One test file per class above |

### Modified

| Path | Change |
|------|--------|
| `tests/wp-functions.php` | Add HTTP stubs (`wp_remote_get/post`, retrieve helpers, `is_wp_error`) driven by `$GLOBALS['wp_test_http_queue']` |
| `src/Plugin.php` | Register `SourceRegistry::class` + `SourceFactory::class` in the container |
| `tests/Unit/PluginTest.php` | Assert new container bindings resolve |

---

## Task 1: HTTP stubs in tests/wp-functions.php

**Files:**
- Modify: `tests/wp-functions.php`

- [ ] **Step 1: Append HTTP stubs**

Add this block at the end of `tests/wp-functions.php`, before the `ABSPATH`/`WPINC` defines:

```php
if (! function_exists('wp_remote_request')) {
    /**
     * Test stub. Pops the next entry from $GLOBALS['wp_test_http_queue'].
     * Queue entry shape: ['body' => string, 'status' => int, 'headers' => array<string,string>]
     * or a WP_Error instance. Exhausted queue returns a 200 empty response.
     */
    function wp_remote_request(string $url, array $args = []): array|WP_Error
    {
        $GLOBALS['wp_test_http_calls'][] = ['url' => $url, 'args' => $args];
        $queue = $GLOBALS['wp_test_http_queue'] ?? [];
        if ([] === $queue) {
            return ['body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'headers' => []];
        }
        $next = array_shift($queue);
        $GLOBALS['wp_test_http_queue'] = $queue;
        if ($next instanceof WP_Error) {
            return $next;
        }
        return [
            'body'     => (string) ($next['body'] ?? ''),
            'response' => ['code' => (int) ($next['status'] ?? 200), 'message' => 'OK'],
            'headers'  => (array) ($next['headers'] ?? []),
        ];
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get(string $url, array $args = []): array|WP_Error
    {
        $args['method'] = 'GET';
        return wp_remote_request($url, $args);
    }
}

if (! function_exists('wp_remote_post')) {
    function wp_remote_post(string $url, array $args = []): array|WP_Error
    {
        $args['method'] = 'POST';
        return wp_remote_request($url, $args);
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body(array|WP_Error $response): string
    {
        if ($response instanceof WP_Error) {
            return '';
        }
        return (string) ($response['body'] ?? '');
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code(array|WP_Error $response): int
    {
        if ($response instanceof WP_Error) {
            return 0;
        }
        return (int) ($response['response']['code'] ?? 0);
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $flags = 0): string|false
    {
        return json_encode($data, $flags);
    }
}

if (! function_exists('add_query_arg')) {
    /**
     * Simplified reimplementation matching core's two common call signatures:
     * add_query_arg(array $args, string $url) or add_query_arg(string $key, string $value, string $url).
     */
    function add_query_arg(mixed ...$args): string
    {
        if (is_array($args[0])) {
            [$params, $url] = [$args[0], (string) $args[1]];
        } else {
            $params = [(string) $args[0] => (string) $args[1]];
            $url = (string) $args[2];
        }
        $parsed = parse_url($url);
        parse_str($parsed['query'] ?? '', $existing);
        $merged = array_merge($existing, $params);
        $query = http_build_query($merged);
        $rebuilt = ($parsed['scheme'] ?? '') . '://' . ($parsed['host'] ?? '')
            . ($parsed['path'] ?? '') . ('' !== $query ? '?' . $query : '');
        return $rebuilt;
    }
}
```

- [ ] **Step 2: Confirm PHPUnit still runs**

Run: `vendor/bin/phpunit`
Expected: `OK (20 tests, 39 assertions)` — adding stubs must not break existing suites.

- [ ] **Step 3: Commit**

```bash
git add tests/wp-functions.php
git commit -m "test(slice-b1): add HTTP remote request stubs"
```

---

## Task 2: SourceInterface

**Files:**
- Create: `src/Sources/SourceInterface.php`

- [ ] **Step 1: Write the interface**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Sources;

interface SourceInterface
{
    /**
     * Fetch records from the source.
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(): array;

    /**
     * True when the source is configured well enough to fetch.
     */
    public function validate(): bool;

    /**
     * Source-specific metadata (record count, detected fields, etc.).
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array;
}
```

- [ ] **Step 2: Commit**

```bash
git add src/Sources/SourceInterface.php
git commit -m "feat(slice-b1): add SourceInterface"
```

---

## Task 3: FilesystemReader — TDD

**Files:**
- Create: `src/Utils/FilesystemReader.php`
- Test: `tests/Unit/Utils/FilesystemReaderTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Utils;

use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FilesystemReaderTest extends TestCase
{
    private string $tmpFile = '';

    protected function setUp(): void
    {
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'flux');
        file_put_contents($this->tmpFile, "hello\nworld");
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmpFile && file_exists($this->tmpFile)) {
            unlink($this->tmpFile);
        }
    }

    public function test_read_returns_file_contents(): void
    {
        $reader = new FilesystemReader();
        self::assertSame("hello\nworld", $reader->read($this->tmpFile));
    }

    public function test_read_throws_when_file_missing(): void
    {
        $this->expectException(RuntimeException::class);
        (new FilesystemReader())->read('/nonexistent/path/does/not/exist.txt');
    }

    public function test_read_throws_when_path_is_directory(): void
    {
        $this->expectException(RuntimeException::class);
        (new FilesystemReader())->read(sys_get_temp_dir());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Utils/FilesystemReaderTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement FilesystemReader**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Utils;

use RuntimeException;

class FilesystemReader
{
    public function read(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException(sprintf('Unable to read file: %s', $path));
        }
        $contents = file_get_contents($path);
        if (false === $contents) {
            throw new RuntimeException(sprintf('file_get_contents returned false for: %s', $path));
        }
        return $contents;
    }
}
```

Note: class is NOT final so tests (and Slice E) can subclass with a WP_Filesystem-backed variant.

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Utils/FilesystemReaderTest.php`
Expected: `OK (3 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Utils tests/Unit/Utils
git commit -m "feat(slice-b1): add FilesystemReader service"
```

---

## Task 4: JsonProcessor — TDD

**Files:**
- Create: `src/Api/Services/JsonProcessor.php`
- Test: `tests/Unit/Api/Services/JsonProcessorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\JsonProcessor;
use JsonException;
use PHPUnit\Framework\TestCase;

final class JsonProcessorTest extends TestCase
{
    public function test_decode_returns_associative_array(): void
    {
        $result = (new JsonProcessor())->decode('{"a":1,"b":"x"}');
        self::assertSame(['a' => 1, 'b' => 'x'], $result);
    }

    public function test_decode_throws_on_invalid_json(): void
    {
        $this->expectException(JsonException::class);
        (new JsonProcessor())->decode('{ not json');
    }

    public function test_extract_returns_root_list_when_path_empty(): void
    {
        $records = (new JsonProcessor())->extract([['id' => 1], ['id' => 2]], '');
        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_extract_navigates_dot_notation(): void
    {
        $decoded = ['data' => ['items' => [['id' => 1], ['id' => 2]]]];
        $records = (new JsonProcessor())->extract($decoded, 'data.items');
        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_extract_wraps_single_record_in_list(): void
    {
        $decoded = ['item' => ['id' => 42, 'name' => 'x']];
        $records = (new JsonProcessor())->extract($decoded, 'item');
        self::assertSame([['id' => 42, 'name' => 'x']], $records);
    }

    public function test_extract_returns_empty_array_when_path_missing(): void
    {
        $records = (new JsonProcessor())->extract(['a' => 1], 'data.nope');
        self::assertSame([], $records);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/JsonProcessorTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement JsonProcessor**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

use JsonException;

final class JsonProcessor
{
    /**
     * @return array<mixed>
     * @throws JsonException on invalid input.
     */
    public function decode(string $json): array
    {
        /** @var array<mixed> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }

    /**
     * Navigate dot-notation path; return a list of records.
     *
     * @param array<mixed> $decoded
     * @return list<array<string, mixed>>
     */
    public function extract(array $decoded, string $path = ''): array
    {
        $node = $decoded;
        if ('' !== $path) {
            foreach (explode('.', $path) as $segment) {
                if (! is_array($node) || ! array_key_exists($segment, $node)) {
                    return [];
                }
                $node = $node[$segment];
            }
        }

        if (! is_array($node)) {
            return [];
        }

        // If the node is already a list of associative arrays, return it directly.
        if (array_is_list($node)) {
            /** @var list<array<string, mixed>> $list */
            $list = array_values(array_filter($node, 'is_array'));
            return $list;
        }

        // Single associative record → wrap in list.
        /** @var array<string, mixed> $record */
        $record = $node;
        return [$record];
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/JsonProcessorTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Api/Services/JsonProcessor.php tests/Unit/Api/Services/JsonProcessorTest.php
git commit -m "feat(slice-b1): add JsonProcessor with dot-path extraction"
```

---

## Task 5: XmlProcessor — TDD

**Files:**
- Create: `src/Core/Exceptions/XmlProcessorException.php`
- Create: `src/Api/Services/XmlProcessor.php`
- Test: `tests/Unit/Api/Services/XmlProcessorTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Core\Exceptions\XmlProcessorException;
use PHPUnit\Framework\TestCase;

final class XmlProcessorTest extends TestCase
{
    public function test_extract_returns_record_per_xpath_match(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<root>
  <item><id>1</id><name>Alpha</name></item>
  <item><id>2</id><name>Beta</name></item>
</root>
XML;
        $records = (new XmlProcessor())->extract($xml, '/root/item');

        self::assertCount(2, $records);
        self::assertSame('1', $records[0]['id']);
        self::assertSame('Alpha', $records[0]['name']);
        self::assertSame('2', $records[1]['id']);
    }

    public function test_extract_includes_attributes(): void
    {
        $xml = '<?xml version="1.0"?><root><item sku="A1"><name>X</name></item></root>';
        $records = (new XmlProcessor())->extract($xml, '/root/item');

        self::assertSame('A1', $records[0]['@sku']);
        self::assertSame('X', $records[0]['name']);
    }

    public function test_extract_returns_empty_when_no_match(): void
    {
        $xml = '<?xml version="1.0"?><root/>';
        self::assertSame([], (new XmlProcessor())->extract($xml, '/root/item'));
    }

    public function test_extract_throws_on_malformed_xml(): void
    {
        $this->expectException(XmlProcessorException::class);
        (new XmlProcessor())->extract('<root><unclosed>', '/root');
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/XmlProcessorTest.php`
Expected: errors — classes not found.

- [ ] **Step 3: Implement the exception**

`src/Core/Exceptions/XmlProcessorException.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

final class XmlProcessorException extends \RuntimeException
{
}
```

- [ ] **Step 4: Implement XmlProcessor**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

use FluxImporter\Core\Exceptions\XmlProcessorException;
use SimpleXMLElement;

final class XmlProcessor
{
    /**
     * @return list<array<string, mixed>>
     */
    public function extract(string $xml, string $xpath = '/*/*'): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $root = simplexml_load_string($xml);
            if (false === $root) {
                $errors = libxml_get_errors();
                libxml_clear_errors();
                $message = $errors[0]->message ?? 'Failed to parse XML';
                throw new XmlProcessorException(trim((string) $message));
            }

            $nodes = $root->xpath($xpath);
            if (false === $nodes || [] === $nodes) {
                return [];
            }

            $records = [];
            foreach ($nodes as $node) {
                $records[] = self::toAssoc($node);
            }
            return $records;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function toAssoc(SimpleXMLElement $element): array
    {
        $assoc = [];

        foreach ($element->attributes() as $attrName => $attrValue) {
            $assoc['@' . $attrName] = (string) $attrValue;
        }

        foreach ($element->children() as $childName => $child) {
            if (0 === $child->count() && 0 === $child->attributes()->count()) {
                $assoc[(string) $childName] = (string) $child;
                continue;
            }
            $assoc[(string) $childName] = self::toAssoc($child);
        }

        if ([] === $assoc) {
            return ['value' => (string) $element];
        }

        return $assoc;
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/Services/XmlProcessorTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Api/Services/XmlProcessor.php src/Core/Exceptions/XmlProcessorException.php tests/Unit/Api/Services/XmlProcessorTest.php
git commit -m "feat(slice-b1): add XmlProcessor with XPath record extraction"
```

---

## Task 6: CsvSource — TDD

**Files:**
- Create: `src/Sources/Csv/CsvSource.php`
- Test: `tests/Unit/Sources/Csv/CsvSourceTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Csv;

use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class CsvSourceTest extends TestCase
{
    private function readerReturning(string $content): FilesystemReader
    {
        return new class ($content) extends FilesystemReader {
            public function __construct(private readonly string $content)
            {
            }
            public function read(string $path): string
            {
                return $this->content;
            }
        };
    }

    public function test_implements_source_interface(): void
    {
        self::assertInstanceOf(SourceInterface::class, new CsvSource(['path' => '/tmp/x'], new FilesystemReader()));
    }

    public function test_fetch_returns_records_keyed_by_header_row(): void
    {
        $csv = "id,name\n1,Alpha\n2,Beta\n";
        $source = new CsvSource(['path' => '/tmp/x'], $this->readerReturning($csv));

        $records = $source->fetch();
        self::assertSame([
            ['id' => '1', 'name' => 'Alpha'],
            ['id' => '2', 'name' => 'Beta'],
        ], $records);
    }

    public function test_fetch_honours_custom_delimiter(): void
    {
        $csv = "id;name\n1;Alpha\n";
        $source = new CsvSource(
            ['path' => '/tmp/x', 'delimiter' => ';'],
            $this->readerReturning($csv)
        );

        self::assertSame([['id' => '1', 'name' => 'Alpha']], $source->fetch());
    }

    public function test_fetch_uses_numeric_keys_when_no_header(): void
    {
        $csv = "1,Alpha\n2,Beta\n";
        $source = new CsvSource(
            ['path' => '/tmp/x', 'has_header' => false],
            $this->readerReturning($csv)
        );

        self::assertSame([
            [0 => '1', 1 => 'Alpha'],
            [0 => '2', 1 => 'Beta'],
        ], $source->fetch());
    }

    public function test_validate_false_when_path_missing(): void
    {
        self::assertFalse((new CsvSource([], new FilesystemReader()))->validate());
    }

    public function test_get_metadata_returns_row_and_field_counts(): void
    {
        $csv = "id,name\n1,Alpha\n2,Beta\n";
        $source = new CsvSource(['path' => '/tmp/x'], $this->readerReturning($csv));

        $meta = $source->getMetadata();
        self::assertSame(2, $meta['count']);
        self::assertSame(['id', 'name'], $meta['fields']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Sources/Csv/CsvSourceTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement CsvSource**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Csv;

use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class CsvSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $raw = $this->reader->read((string) $this->config['path']);
        $delimiter = (string) ($this->config['delimiter'] ?? ',');
        $enclosure = (string) ($this->config['enclosure'] ?? '"');
        $hasHeader = (bool) ($this->config['has_header'] ?? true);

        $rows = [];
        $handle = fopen('php://memory', 'rb+');
        if (false === $handle) {
            return [];
        }
        fwrite($handle, $raw);
        rewind($handle);

        while (false !== ($row = fgetcsv($handle, 0, $delimiter, $enclosure, '\\'))) {
            if ([null] === $row) {
                continue;
            }
            $rows[] = $row;
        }
        fclose($handle);

        if ([] === $rows) {
            return [];
        }

        if ($hasHeader) {
            $header = array_shift($rows);
            $records = [];
            foreach ($rows as $row) {
                $records[] = array_combine($header, array_pad($row, count($header), ''));
            }
            return $records;
        }

        return $rows;
    }

    public function validate(): bool
    {
        return isset($this->config['path']) && '' !== $this->config['path'];
    }

    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Sources/Csv/CsvSourceTest.php`
Expected: `OK (6 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Sources/Csv tests/Unit/Sources/Csv
git commit -m "feat(slice-b1): add CsvSource with header-row and delimiter support"
```

---

## Task 7: XmlSource — TDD

**Files:**
- Create: `src/Sources/Xml/XmlSource.php`
- Test: `tests/Unit/Sources/Xml/XmlSourceTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Xml;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class XmlSourceTest extends TestCase
{
    private function readerReturning(string $content): FilesystemReader
    {
        return new class ($content) extends FilesystemReader {
            public function __construct(private readonly string $content)
            {
            }
            public function read(string $path): string
            {
                return $this->content;
            }
        };
    }

    public function test_implements_source_interface(): void
    {
        $source = new XmlSource(['path' => '/tmp/x'], new XmlProcessor(), new FilesystemReader());
        self::assertInstanceOf(SourceInterface::class, $source);
    }

    public function test_fetch_extracts_records_via_xpath(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id></i><i><id>2</id></i></r>';
        $source = new XmlSource(
            ['path' => '/tmp/x', 'recordPath' => '/r/i'],
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame([['id' => '1'], ['id' => '2']], $source->fetch());
    }

    public function test_validate_false_without_path(): void
    {
        $source = new XmlSource([], new XmlProcessor(), new FilesystemReader());
        self::assertFalse($source->validate());
    }

    public function test_get_metadata_returns_count_and_first_record_fields(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id><name>A</name></i></r>';
        $source = new XmlSource(
            ['path' => '/tmp/x', 'recordPath' => '/r/i'],
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame(['count' => 1, 'fields' => ['id', 'name']], $source->getMetadata());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Sources/Xml/XmlSourceTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement XmlSource**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Xml;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class XmlSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly XmlProcessor $processor = new XmlProcessor(),
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $xml = $this->reader->read((string) $this->config['path']);
        $xpath = (string) ($this->config['recordPath'] ?? $this->config['element_path'] ?? '/*/*');
        return $this->processor->extract($xml, $xpath);
    }

    public function validate(): bool
    {
        return isset($this->config['path']) && '' !== $this->config['path'];
    }

    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Sources/Xml/XmlSourceTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Sources/Xml tests/Unit/Sources/Xml
git commit -m "feat(slice-b1): add XmlSource delegating to XmlProcessor"
```

---

## Task 8: FileSource — TDD

**Files:**
- Create: `src/Sources/File/FileSource.php`
- Test: `tests/Unit/Sources/File/FileSourceTest.php`

FileSource is a polymorphic entry point keyed by `file_type` ∈ `{json, xml, csv}`. It reuses `JsonProcessor`/`XmlProcessor`/`CsvSource` logic.

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\File;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class FileSourceTest extends TestCase
{
    private function readerReturning(string $content): FilesystemReader
    {
        return new class ($content) extends FilesystemReader {
            public function __construct(private readonly string $content)
            {
            }
            public function read(string $path): string
            {
                return $this->content;
            }
        };
    }

    public function test_json_file_returns_records_from_dot_path(): void
    {
        $json = '{"data":{"items":[{"id":1},{"id":2}]}}';
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'json', 'dataPath' => 'data.items'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($json)
        );

        self::assertSame([['id' => 1], ['id' => 2]], $source->fetch());
    }

    public function test_xml_file_uses_recordPath(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id></i></r>';
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'xml', 'recordPath' => '/r/i'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame([['id' => '1']], $source->fetch());
    }

    public function test_csv_file_uses_header_row(): void
    {
        $csv = "id,name\n1,A\n";
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'csv'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($csv)
        );

        self::assertSame([['id' => '1', 'name' => 'A']], $source->fetch());
    }

    public function test_unknown_file_type_returns_empty(): void
    {
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'pdf'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning('ignored')
        );

        self::assertSame([], $source->fetch());
        self::assertFalse($source->validate());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Sources/File/FileSourceTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement FileSource**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Sources\File;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;

final class FileSource implements SourceInterface
{
    private const SUPPORTED = ['json', 'xml', 'csv'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly JsonProcessor $json = new JsonProcessor(),
        private readonly XmlProcessor $xml = new XmlProcessor(),
        private readonly FilesystemReader $reader = new FilesystemReader()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $type = (string) $this->config['file_type'];

        return match ($type) {
            'json' => $this->fetchJson(),
            'xml'  => $this->xml->extract(
                $this->reader->read((string) $this->config['path']),
                (string) ($this->config['recordPath'] ?? $this->config['element_path'] ?? '/*/*')
            ),
            'csv'  => (new CsvSource($this->config, $this->reader))->fetch(),
            default => [],
        };
    }

    public function validate(): bool
    {
        if (! isset($this->config['path']) || '' === $this->config['path']) {
            return false;
        }
        $type = (string) ($this->config['file_type'] ?? '');
        return in_array($type, self::SUPPORTED, true);
    }

    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchJson(): array
    {
        $raw = $this->reader->read((string) $this->config['path']);
        $decoded = $this->json->decode($raw);
        $path = (string) ($this->config['dataPath'] ?? $this->config['data_path'] ?? '');
        return $this->json->extract($decoded, $path);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Sources/File/FileSourceTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Sources/File tests/Unit/Sources/File
git commit -m "feat(slice-b1): add FileSource polymorphic on file_type"
```

---

## Task 9: ApiSource — TDD

**Files:**
- Create: `src/Sources/Api/ApiSource.php`
- Test: `tests/Unit/Sources/Api/ApiSourceTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Api;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\SourceInterface;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class ApiSourceTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
    }

    public function test_implements_source_interface(): void
    {
        self::assertInstanceOf(SourceInterface::class, new ApiSource(['url' => 'https://x']));
    }

    public function test_fetch_returns_records_from_json_body(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 1], ['id' => 2]]])],
        ];

        $source = new ApiSource([
            'url'       => 'https://api.example/items',
            'data_path' => 'data',
        ]);

        self::assertSame([['id' => 1], ['id' => 2]], $source->fetch());
    }

    public function test_fetch_sends_basic_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => '[]']];

        (new ApiSource([
            'url'  => 'https://api.example/items',
            'auth' => ['type' => 'basic', 'username' => 'u', 'password' => 'p'],
        ]))->fetch();

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('Basic ' . base64_encode('u:p'), $call['args']['headers']['Authorization']);
    }

    public function test_fetch_sends_bearer_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => '[]']];

        (new ApiSource([
            'url'  => 'https://api.example/items',
            'auth' => ['type' => 'bearer', 'token' => 'abc'],
        ]))->fetch();

        self::assertSame('Bearer abc', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization']);
    }

    public function test_fetch_paginates_page_type_until_empty(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1]])],
            ['status' => 200, 'body' => json_encode([['id' => 2]])],
            ['status' => 200, 'body' => '[]'],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'page', 'param' => 'page', 'limit' => 1, 'max_pages' => 5],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2]], $records);
        self::assertCount(3, $GLOBALS['wp_test_http_calls']);
    }

    public function test_fetch_paginates_offset_type(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1], ['id' => 2]])],
            ['status' => 200, 'body' => json_encode([['id' => 3]])],
            ['status' => 200, 'body' => '[]'],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'offset', 'param' => 'offset', 'limit' => 2, 'max_pages' => 10],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $records);
    }

    public function test_fetch_stops_at_max_pages(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1]])],
            ['status' => 200, 'body' => json_encode([['id' => 2]])],
            ['status' => 200, 'body' => json_encode([['id' => 3]])],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'page', 'param' => 'page', 'limit' => 1, 'max_pages' => 2],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_fetch_returns_empty_on_wp_error(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new WP_Error('http_request_failed', 'network down')];

        self::assertSame([], (new ApiSource(['url' => 'https://x']))->fetch());
    }

    public function test_fetch_returns_empty_on_non_2xx(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 500, 'body' => 'server error']];

        self::assertSame([], (new ApiSource(['url' => 'https://x']))->fetch());
    }

    public function test_validate_false_without_url(): void
    {
        self::assertFalse((new ApiSource([]))->validate());
    }

    public function test_get_metadata_returns_count_after_fetch(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => json_encode([['id' => 1]])]];

        $meta = (new ApiSource(['url' => 'https://x']))->getMetadata();
        self::assertSame(1, $meta['count']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Sources/Api/ApiSourceTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement ApiSource**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Api;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Sources\SourceInterface;

final class ApiSource implements SourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly JsonProcessor $json = new JsonProcessor()
    ) {
    }

    public function fetch(): array
    {
        if (! $this->validate()) {
            return [];
        }

        $pagination = (array) ($this->config['pagination'] ?? []);
        $type = (string) ($pagination['type'] ?? 'none');
        $param = (string) ($pagination['param'] ?? 'page');
        $limit = (int) ($pagination['limit'] ?? 50);
        $maxPages = (int) ($pagination['max_pages'] ?? 1);

        $records = [];
        $page = 1;
        $offset = 0;

        while (true) {
            $url = (string) $this->config['url'];

            if ('page' === $type) {
                $url = add_query_arg($param, (string) $page, $url);
                if (isset($pagination['limit_param'])) {
                    $url = add_query_arg((string) $pagination['limit_param'], (string) $limit, $url);
                }
            } elseif ('offset' === $type) {
                $url = add_query_arg($param, (string) $offset, $url);
            }

            $records = array_merge($records, $this->fetchOnce($url));

            // Stop conditions: no pagination, last response empty, or max reached.
            if ('page' !== $type && 'offset' !== $type) {
                break;
            }

            $lastBatchSize = count(end($this->splitByPage($records, $page, $offset, $type, $limit)));
            if (0 === $lastBatchSize) {
                break;
            }

            if ('page' === $type) {
                $page++;
                if ($page > $maxPages) {
                    break;
                }
            } else {
                $offset += $limit;
                if (($offset / max(1, $limit)) >= $maxPages) {
                    break;
                }
            }
        }

        return $records;
    }

    public function validate(): bool
    {
        return isset($this->config['url']) && '' !== $this->config['url'];
    }

    public function getMetadata(): array
    {
        $records = $this->fetch();
        $fields = [] === $records ? [] : array_keys($records[0]);
        return [
            'count'  => count($records),
            'fields' => array_map('strval', $fields),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchOnce(string $url): array
    {
        $args = [
            'method'  => strtoupper((string) ($this->config['method'] ?? 'GET')),
            'headers' => $this->buildHeaders(),
            'timeout' => 30,
        ];

        if ('POST' === $args['method'] && isset($this->config['body'])) {
            $args['body'] = $this->config['body'];
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return [];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return [];
        }

        $body = wp_remote_retrieve_body($response);

        try {
            $decoded = $this->json->decode($body);
        } catch (\JsonException) {
            return [];
        }

        $path = (string) ($this->config['data_path'] ?? '');
        return $this->json->extract($decoded, $path);
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        /** @var array<string, string> $headers */
        $headers = (array) ($this->config['headers'] ?? []);
        $auth = (array) ($this->config['auth'] ?? []);
        $type = (string) ($auth['type'] ?? 'none');

        if ('basic' === $type) {
            $username = (string) ($auth['username'] ?? '');
            $password = (string) ($auth['password'] ?? '');
            $headers['Authorization'] = 'Basic ' . base64_encode($username . ':' . $password);
        } elseif ('bearer' === $type) {
            $headers['Authorization'] = 'Bearer ' . (string) ($auth['token'] ?? '');
        }

        return $headers;
    }

    /**
     * Helper used only by fetch()'s pagination stop-detection — returns the slice
     * of $records that came from the latest page/offset so we can test emptiness.
     *
     * @param list<array<string, mixed>> $records
     * @return list<list<array<string, mixed>>>
     */
    private function splitByPage(array $records, int $page, int $offset, string $type, int $limit): array
    {
        // We only need the most recent batch's size; re-derive by taking the tail.
        // Because ApiSource tracks progress internally, callers don't need slicing —
        // this helper returns a single-element array containing the last response worth.
        // Since $records already has the cumulative total, we can approximate last batch
        // by the difference between current count and previous expected position.
        return [$records];
    }
}
```

Note: `splitByPage` is a placeholder — pagination stop-detection uses a simpler approach. Refactor this in step 3a if the tests fail because of it.

- [ ] **Step 3a: Run tests; if pagination tests fail, refactor fetch() to track the last-batch size directly**

Expected failure mode for pagination: the current `splitByPage` returns `[$records]` which always has `count > 0` (except first call). Replace `fetch()` with this cleaner version that tracks `$lastBatch`:

```php
public function fetch(): array
{
    if (! $this->validate()) {
        return [];
    }

    $pagination = (array) ($this->config['pagination'] ?? []);
    $type = (string) ($pagination['type'] ?? 'none');
    $param = (string) ($pagination['param'] ?? 'page');
    $limit = (int) ($pagination['limit'] ?? 50);
    $maxPages = (int) ($pagination['max_pages'] ?? 1);

    $records = [];
    $page = 1;
    $offset = 0;
    $pagesFetched = 0;

    while (true) {
        $url = (string) $this->config['url'];
        if ('page' === $type) {
            $url = add_query_arg($param, (string) $page, $url);
        } elseif ('offset' === $type) {
            $url = add_query_arg($param, (string) $offset, $url);
        }

        $batch = $this->fetchOnce($url);
        $records = array_merge($records, $batch);
        $pagesFetched++;

        if ('page' !== $type && 'offset' !== $type) {
            break;
        }
        if ([] === $batch) {
            break;
        }
        if ($pagesFetched >= $maxPages) {
            break;
        }

        if ('page' === $type) {
            $page++;
        } else {
            $offset += $limit;
        }
    }

    return $records;
}
```

And delete the `splitByPage` helper.

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Sources/Api/ApiSourceTest.php`
Expected: `OK (11 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Sources/Api tests/Unit/Sources/Api
git commit -m "feat(slice-b1): add ApiSource with basic/bearer auth and page/offset pagination"
```

---

## Task 10: SourceFactory — TDD

**Files:**
- Create: `src/Core/Exceptions/SourceFactoryException.php`
- Create: `src/Core/SourceFactory.php`
- Test: `tests/Unit/Core/SourceFactoryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;
use PHPUnit\Framework\TestCase;

final class SourceFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_creates_default_api_source(): void
    {
        self::assertInstanceOf(ApiSource::class, (new SourceFactory())->create('api', ['url' => 'x']));
    }

    public function test_creates_default_file_source(): void
    {
        self::assertInstanceOf(FileSource::class, (new SourceFactory())->create('file', []));
    }

    public function test_creates_default_xml_source(): void
    {
        self::assertInstanceOf(XmlSource::class, (new SourceFactory())->create('xml', []));
    }

    public function test_creates_default_csv_source(): void
    {
        self::assertInstanceOf(CsvSource::class, (new SourceFactory())->create('csv', []));
    }

    public function test_emits_source_class_filter(): void
    {
        $received = [];
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] = static function (
            string $class,
            string $type,
            array $config
        ) use (&$received): string {
            $received[] = ['class' => $class, 'type' => $type, 'config' => $config];
            return $class;
        };

        (new SourceFactory())->create('api', ['url' => 'x']);

        self::assertCount(1, $received);
        self::assertSame('api', $received[0]['type']);
        self::assertSame(ApiSource::class, $received[0]['class']);
    }

    public function test_filter_can_substitute_class(): void
    {
        $custom = new class ([]) implements SourceInterface {
            /** @param array<string, mixed> $config */
            public function __construct(array $config)
            {
            }
            public function fetch(): array
            {
                return [['custom' => true]];
            }
            public function validate(): bool
            {
                return true;
            }
            public function getMetadata(): array
            {
                return [];
            }
        };

        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => get_class($custom);

        $source = (new SourceFactory())->create('api', []);
        self::assertNotInstanceOf(ApiSource::class, $source);
    }

    public function test_throws_on_unknown_type_without_filter_override(): void
    {
        $this->expectException(SourceFactoryException::class);
        (new SourceFactory())->create('unknown', []);
    }

    public function test_throws_when_resolved_class_does_not_implement_interface(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => \stdClass::class;

        $this->expectException(SourceFactoryException::class);
        (new SourceFactory())->create('api', []);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Core/SourceFactoryTest.php`
Expected: errors — classes not found.

- [ ] **Step 3: Implement the exception**

`src/Core/Exceptions/SourceFactoryException.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

final class SourceFactoryException extends \RuntimeException
{
}
```

- [ ] **Step 4: Implement SourceFactory**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;

final class SourceFactory
{
    /** @var array<string, class-string<SourceInterface>> */
    private const DEFAULTS = [
        'api'  => ApiSource::class,
        'file' => FileSource::class,
        'xml'  => XmlSource::class,
        'csv'  => CsvSource::class,
    ];

    /**
     * @param array<string, mixed> $config
     */
    public function create(string $type, array $config): SourceInterface
    {
        $default = self::DEFAULTS[$type] ?? '';
        /** @var string $class */
        $class = apply_filters('flux_importer/source_class', $default, $type, $config);

        if ('' === $class || ! class_exists($class)) {
            throw new SourceFactoryException(sprintf('No class registered for source type "%s".', $type));
        }

        $instance = new $class($config);
        if (! $instance instanceof SourceInterface) {
            throw new SourceFactoryException(
                sprintf('Class "%s" does not implement SourceInterface.', $class)
            );
        }

        return $instance;
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/SourceFactoryTest.php`
Expected: `OK (8 tests)`.

- [ ] **Step 6: Commit**

```bash
git add src/Core/SourceFactory.php src/Core/Exceptions/SourceFactoryException.php tests/Unit/Core/SourceFactoryTest.php
git commit -m "feat(slice-b1): add SourceFactory with flux_importer/source_class filter"
```

---

## Task 11: SourceRegistry — TDD

**Files:**
- Create: `src/Core/SourceRegistry.php`
- Test: `tests/Unit/Core/SourceRegistryTest.php`

- [ ] **Step 1: Write failing tests**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\SourceRegistry;
use PHPUnit\Framework\TestCase;

final class SourceRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];

        $ref = new \ReflectionProperty(SourceRegistry::class, 'instance');
        $ref->setValue(null, null);
    }

    public function test_get_instance_returns_singleton(): void
    {
        self::assertSame(SourceRegistry::getInstance(), SourceRegistry::getInstance());
    }

    public function test_default_sources_are_present(): void
    {
        $sources = SourceRegistry::getInstance()->getSources();

        self::assertArrayHasKey('api', $sources);
        self::assertArrayHasKey('file', $sources);
        self::assertArrayHasKey('xml', $sources);
        self::assertArrayHasKey('csv', $sources);
        self::assertSame('ApiSourceConfig', $sources['api']['component']);
    }

    public function test_filter_can_add_source(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer_import_sources'] = static function (array $sources): array {
            $sources['database'] = [
                'type'        => 'database',
                'label'       => 'Database',
                'icon'        => 'database',
                'description' => 'Imports from databases',
                'component'   => 'DatabaseSourceConfig',
                'group'       => 'Custom Sources',
            ];
            return $sources;
        };

        $sources = SourceRegistry::getInstance()->getSources();
        self::assertArrayHasKey('database', $sources);
        self::assertSame('DatabaseSourceConfig', $sources['database']['component']);
    }

    public function test_each_default_entry_has_required_keys(): void
    {
        foreach (SourceRegistry::getInstance()->getSources() as $type => $entry) {
            foreach (['type', 'label', 'icon', 'description', 'component', 'group'] as $key) {
                self::assertArrayHasKey($key, $entry, "Missing {$key} for {$type}");
            }
        }
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Core/SourceRegistryTest.php`
Expected: errors — class not found.

- [ ] **Step 3: Implement SourceRegistry**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core;

final class SourceRegistry
{
    private static ?SourceRegistry $instance = null;

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getSources(): array
    {
        $defaults = [
            'api' => [
                'type'        => 'api',
                'label'       => __('REST API', 'flux-importer'),
                'icon'        => 'link',
                'description' => __('Connect to any REST API', 'flux-importer'),
                'component'   => 'ApiSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'file' => [
                'type'        => 'file',
                'label'       => __('File Upload', 'flux-importer'),
                'icon'        => 'upload',
                'description' => __('Upload a JSON, XML, or CSV file', 'flux-importer'),
                'component'   => 'FileSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'xml' => [
                'type'        => 'xml',
                'label'       => __('XML File', 'flux-importer'),
                'icon'        => 'media-code',
                'description' => __('XML file with XPath record selection', 'flux-importer'),
                'component'   => 'XmlSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
            'csv' => [
                'type'        => 'csv',
                'label'       => __('CSV File', 'flux-importer'),
                'icon'        => 'media-spreadsheet',
                'description' => __('CSV file with optional header row', 'flux-importer'),
                'component'   => 'CsvSourceConfig',
                'group'       => __('Default Sources', 'flux-importer'),
            ],
        ];

        /** @var array<string, array<string, mixed>> $merged */
        $merged = apply_filters('flux_importer_import_sources', $defaults);
        return $merged;
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/SourceRegistryTest.php`
Expected: `OK (4 tests)`.

- [ ] **Step 5: Commit**

```bash
git add src/Core/SourceRegistry.php tests/Unit/Core/SourceRegistryTest.php
git commit -m "feat(slice-b1): add SourceRegistry singleton with filter extension"
```

---

## Task 12: Wire SourceRegistry + SourceFactory into Plugin

**Files:**
- Modify: `src/Plugin.php` (add two container bindings)
- Modify: `tests/Unit/PluginTest.php` (new test case for bindings)

- [ ] **Step 1: Update PluginTest to expect new bindings**

Replace the existing `test_container_exposes_core_services` with an expanded version. Read the current file first, then modify the method to:

```php
public function test_container_exposes_core_services(): void
{
    $plugin = Plugin::getInstance();
    $plugin->boot();

    self::assertInstanceOf(Container::class, $plugin->container());
    self::assertInstanceOf(Migrator::class, $plugin->container()->get(Migrator::class));
    self::assertInstanceOf(RestController::class, $plugin->container()->get(RestController::class));
    self::assertInstanceOf(SourceFactory::class, $plugin->container()->get(SourceFactory::class));
    self::assertInstanceOf(SourceRegistry::class, $plugin->container()->get(SourceRegistry::class));
}
```

And add these imports at the top of the test file:

```php
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
```

- [ ] **Step 2: Run test to confirm failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: errors — `SourceFactory` / `SourceRegistry` not bound.

- [ ] **Step 3: Update Plugin::registerCoreServices**

Read `src/Plugin.php` first. Append to `registerCoreServices()`:

```php
$this->container->set(
    \FluxImporter\Core\SourceFactory::class,
    static fn (): \FluxImporter\Core\SourceFactory => new \FluxImporter\Core\SourceFactory()
);

$this->container->set(
    \FluxImporter\Core\SourceRegistry::class,
    static fn (): \FluxImporter\Core\SourceRegistry => \FluxImporter\Core\SourceRegistry::getInstance()
);
```

Or add the imports at the top and reference them unqualified.

- [ ] **Step 4: Run test to verify green**

Run: `vendor/bin/phpunit`
Expected: full suite passes.

- [ ] **Step 5: Run the full gate**

Run: `composer test && composer phpstan && composer style:check`
All three must be green.

- [ ] **Step 6: Commit**

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git commit -m "feat(slice-b1): bind SourceRegistry and SourceFactory into container"
```

---

## Task 13: Final verification

- [ ] **Step 1: Run the full gate once more**

Run: `composer test && composer phpstan && composer style:check`
Expected output:
- PHPUnit: OK (~50+ tests)
- PHPStan: `[OK] No errors`
- PHPCS: no errors

- [ ] **Step 2: Skim changes**

Run: `git log --oneline slice-a-foundations..slice-b1-sources`
Confirm ~12 commits, one per task.

- [ ] **Step 3: Push and open PR**

```bash
git push -u origin slice-b1-sources
```

Then `gh pr create --base slice-a-foundations --head slice-b1-sources` with:
- Title: `Slice B1: sources (interface, 4 concrete sources, registry, factory)`
- Body: summary + test plan checklist + call out the `FilesystemReader` temporary deviation from §15.
