# Slice A — Foundations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Scaffold the Flux Importer WordPress plugin with a working activation → migration → REST controller pipeline, zero endpoints, full PHPUnit / PHPStan / PHPCS tooling, and unit tests for every non-trivial class.

**Architecture:** A singleton `Plugin` class holds a minimal custom DI `Container`. On `activation` the `Activator` calls `Migrator::run()` to create three tables guarded by the `flux_importer_db_version` option. On `rest_api_init` a `RestController` resolves an injected (initially empty) list of endpoint classes and registers them under `wp/v2/fluximporter/*`. Tests run without a WordPress install via hand-written stubs loaded before Composer's autoloader.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PSR-4 autoload `FluxImporter\\` → `src/`, PHPUnit 10, PHPStan level 8 (`szepeviktor/phpstan-wordpress`), PHPCS (`itinerisltd/itineris-wp-coding-standards`), Composer.

---

## File Structure

### Created

| Path | Responsibility |
|------|---------------|
| `composer.json` | Autoload, deps, scripts |
| `phpunit.xml` | Test bootstrap + suite config |
| `phpstan.neon` | Level 8 + WP stubs |
| `phpcs.xml` | WordPress coding standards |
| `fluximporter.php` | Plugin main file — constants + bootstrap |
| `uninstall.php` | Clean up options + tables |
| `includes/class-autoloader.php` | PSR-4 autoload fallback |
| `src/Plugin.php` | Singleton, wires activation/deactivation + `init` + `rest_api_init` |
| `src/Activator.php` | Runs `Migrator::run()` |
| `src/Deactivator.php` | Flushes rewrite rules |
| `src/Core/Container.php` | Minimal PSR-11-shaped DI |
| `src/Core/Exceptions/ContainerNotFoundException.php` | `\RuntimeException` subclass |
| `src/Storage/Database/Migrator.php` | `dbDelta` for 3 tables, version-gated |
| `src/Api/BaseEndpoint.php` | Abstract base: permission + response helpers |
| `src/Api/RestController.php` | Registers endpoints on `rest_api_init` |
| `tests/bootstrap.php` | Loads stubs + Composer autoloader |
| `tests/wp-functions.php` | WP function stubs |
| `tests/wp-classes.php` | `WP_REST_Response`, `WP_Error`, etc. |
| `tests/Unit/Core/ContainerTest.php` | Container unit tests |
| `tests/Unit/Storage/Database/MigratorTest.php` | Migrator unit tests |
| `tests/Unit/Api/BaseEndpointTest.php` | BaseEndpoint helpers |
| `tests/Unit/Api/RestControllerTest.php` | Endpoint registration |
| `tests/Unit/PluginTest.php` | Plugin singleton + hook registration |
| `tests/Unit/ActivatorTest.php` | Activator runs migrator |
| `.phpcs-cache` ignored; `build/`, `vendor/`, `coverage/` already gitignored |

### Not created this slice

- `package.json`, webpack, any React
- Any `src/Api/Endpoints/*`
- Any `src/Sources/*`, `src/Destinations/*`
- `languages/`, `views/`, `assets/`

---

## Task 1: Composer manifest + directory skeleton

**Files:**
- Create: `composer.json`

- [ ] **Step 1: Write `composer.json`**

```json
{
    "name": "fluximporter/fluximporter",
    "description": "Import data from APIs, files and more into WordPress posts, users and terms.",
    "type": "wordpress-plugin",
    "license": "GPL-2.0-or-later",
    "require": {
        "php": ">=8.1"
    },
    "require-dev": {
        "phpunit/phpunit": "^10",
        "szepeviktor/phpstan-wordpress": "^2",
        "itinerisltd/itineris-wp-coding-standards": "^1",
        "php-stubs/wordpress-stubs": "*"
    },
    "autoload": {
        "psr-4": {
            "FluxImporter\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "FluxImporter\\Tests\\": "tests/"
        }
    },
    "scripts": {
        "test": "phpunit",
        "test:coverage": "phpunit --coverage-html coverage",
        "style:check": "phpcs",
        "style:fix": "phpcbf",
        "phpstan": "phpstan analyse"
    },
    "config": {
        "allow-plugins": {
            "dealerdirect/phpcodesniffer-composer-installer": true
        },
        "sort-packages": true
    },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

- [ ] **Step 2: Install dependencies**

Run: `composer install`
Expected: vendor/ populated, `vendor/autoload.php` exists. Warnings about missing `src/` classes are fine — nothing's been written yet.

- [ ] **Step 3: Commit**

```bash
git add composer.json composer.lock
git commit -m "chore(slice-a): add composer manifest and install dev deps"
```

---

## Task 2: PHPUnit configuration + stubs

**Files:**
- Create: `phpunit.xml`
- Create: `tests/bootstrap.php`
- Create: `tests/wp-functions.php`
- Create: `tests/wp-classes.php`

- [ ] **Step 1: Write `phpunit.xml`**

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="tests/bootstrap.php"
    colors="true"
    cacheDirectory=".phpunit.cache"
    executionOrder="random"
    failOnWarning="true"
    failOnRisky="true"
    beStrictAboutOutputDuringTests="true"
>
    <testsuites>
        <testsuite name="unit">
            <directory>tests/Unit</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory>src</directory>
        </include>
    </source>
</phpunit>
```

- [ ] **Step 2: Write `tests/bootstrap.php`**

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/wp-functions.php';
require_once __DIR__ . '/wp-classes.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';
```

- [ ] **Step 3: Write `tests/wp-functions.php`** (stubs — tests override per-test via globals)

```php
<?php

declare(strict_types=1);

// Test harness bucket for recording calls.
$GLOBALS['wp_test_calls'] = [];
$GLOBALS['wp_test_options'] = [];
$GLOBALS['wp_test_filters'] = [];

if (! function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_action'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        return true;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_filter'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        return true;
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        if (isset($GLOBALS['wp_test_filters'][$hook]) && is_callable($GLOBALS['wp_test_filters'][$hook])) {
            return ($GLOBALS['wp_test_filters'][$hook])($value, ...$args);
        }
        return $value;
    }
}

if (! function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void {
        $GLOBALS['wp_test_calls']['do_action'][] = ['hook' => $hook, 'args' => $args];
    }
}

if (! function_exists('register_activation_hook')) {
    function register_activation_hook(string $file, callable $callback): void {
        $GLOBALS['wp_test_calls']['register_activation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_deactivation_hook')) {
    function register_deactivation_hook(string $file, callable $callback): void {
        $GLOBALS['wp_test_calls']['register_deactivation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool {
        $GLOBALS['wp_test_calls']['register_rest_route'][] = compact('namespace', 'route', 'args', 'override');
        return true;
    }
}

if (! function_exists('register_post_status')) {
    function register_post_status(string $status, array $args = []): object {
        $GLOBALS['wp_test_calls']['register_post_status'][] = compact('status', 'args');
        return (object) $args;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        return $GLOBALS['wp_test_options'][$name] ?? $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $name, mixed $value, bool $autoload = true): bool {
        $GLOBALS['wp_test_options'][$name] = $value;
        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option(string $name): bool {
        unset($GLOBALS['wp_test_options'][$name]);
        return true;
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $cap): bool {
        return $GLOBALS['wp_test_current_user_can'] ?? true;
    }
}

if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string {
        return $text;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string {
        return $text;
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string {
        return trim(strip_tags($str));
    }
}

if (! function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules(bool $hard = true): void {
        $GLOBALS['wp_test_calls']['flush_rewrite_rules'][] = ['hard' => $hard];
    }
}

if (! function_exists('plugin_basename')) {
    function plugin_basename(string $file): string {
        return basename(dirname($file)) . '/' . basename($file);
    }
}

if (! function_exists('plugin_dir_path')) {
    function plugin_dir_path(string $file): string {
        return trailingslashit(dirname($file));
    }
}

if (! function_exists('plugin_dir_url')) {
    function plugin_dir_url(string $file): string {
        return 'https://example.test/wp-content/plugins/' . basename(dirname($file)) . '/';
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit(string $str): string {
        return rtrim($str, '/\\') . '/';
    }
}

if (! function_exists('dbDelta')) {
    function dbDelta(string|array $queries, bool $execute = true): array {
        $GLOBALS['wp_test_calls']['dbDelta'][] = ['queries' => $queries, 'execute' => $execute];
        return [];
    }
}

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wp/');
}

if (! defined('WPINC')) {
    define('WPINC', 'wp-includes');
}
```

- [ ] **Step 4: Write `tests/wp-classes.php`**

```php
<?php

declare(strict_types=1);

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public array $errors = [];
        public array $error_data = [];

        public function __construct(string $code = '', string $message = '', mixed $data = null)
        {
            if ('' !== $code) {
                $this->errors[$code][] = $message;
                if (null !== $data) {
                    $this->error_data[$code] = $data;
                }
            }
        }

        public function get_error_code(): string
        {
            return array_key_first($this->errors) ?? '';
        }

        public function get_error_message(): string
        {
            $code = $this->get_error_code();
            return $code ? ($this->errors[$code][0] ?? '') : '';
        }

        public function get_error_data(string $code = ''): mixed
        {
            if ('' === $code) {
                $code = $this->get_error_code();
            }
            return $this->error_data[$code] ?? null;
        }
    }
}

if (! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public mixed $data;
        public int $status;
        public array $headers;

        public function __construct(mixed $data = null, int $status = 200, array $headers = [])
        {
            $this->data = $data;
            $this->status = $status;
            $this->headers = $headers;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private array $params = [];

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function get_params(): array
        {
            return $this->params;
        }
    }
}
```

- [ ] **Step 5: Run PHPUnit to confirm the harness boots**

Run: `vendor/bin/phpunit --list-suites`
Expected: lists "unit" with 0 tests (no test files yet).

- [ ] **Step 6: Commit**

```bash
git add phpunit.xml tests/bootstrap.php tests/wp-functions.php tests/wp-classes.php
git commit -m "test(slice-a): add PHPUnit bootstrap and WordPress stubs"
```

---

## Task 3: Container (DI) — TDD

**Files:**
- Create: `src/Core/Exceptions/ContainerNotFoundException.php`
- Create: `src/Core/Container.php`
- Test: `tests/Unit/Core/ContainerTest.php`

- [ ] **Step 1: Write failing tests**

`tests/Unit/Core/ContainerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Container;
use FluxImporter\Core\Exceptions\ContainerNotFoundException;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase
{
    public function test_get_resolves_registered_factory(): void
    {
        $container = new Container();
        $container->set('greeting', static fn (): string => 'hello');

        self::assertSame('hello', $container->get('greeting'));
    }

    public function test_get_memoises_resolved_instance(): void
    {
        $container = new Container();
        $container->set('obj', static fn (): object => new \stdClass());

        self::assertSame($container->get('obj'), $container->get('obj'));
    }

    public function test_has_returns_true_when_registered(): void
    {
        $container = new Container();
        $container->set('x', static fn (): int => 1);

        self::assertTrue($container->has('x'));
        self::assertFalse($container->has('y'));
    }

    public function test_get_throws_when_unknown(): void
    {
        $this->expectException(ContainerNotFoundException::class);

        (new Container())->get('missing');
    }

    public function test_factory_receives_container_for_dependency_resolution(): void
    {
        $container = new Container();
        $container->set('a', static fn (): int => 2);
        $container->set('b', static fn (Container $c): int => $c->get('a') * 10);

        self::assertSame(20, $container->get('b'));
    }
}
```

- [ ] **Step 2: Run the tests to see them fail**

Run: `vendor/bin/phpunit tests/Unit/Core/ContainerTest.php`
Expected: 5 errors — `Class Container not found`.

- [ ] **Step 3: Write the exception**

`src/Core/Exceptions/ContainerNotFoundException.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

final class ContainerNotFoundException extends \RuntimeException
{
}
```

- [ ] **Step 4: Write the Container**

`src/Core/Container.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Core;

use Closure;
use FluxImporter\Core\Exceptions\ContainerNotFoundException;

final class Container
{
    /** @var array<string, Closure> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $resolved = [];

    public function set(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->resolved[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        if (! isset($this->factories[$id])) {
            throw new ContainerNotFoundException(
                sprintf('No factory registered for id "%s".', $id)
            );
        }

        $this->resolved[$id] = ($this->factories[$id])($this);

        return $this->resolved[$id];
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Core/ContainerTest.php`
Expected: OK (5 tests, 5 assertions+).

- [ ] **Step 6: Commit**

```bash
git add src/Core tests/Unit/Core
git commit -m "feat(slice-a): add minimal DI container with tests"
```

---

## Task 4: Autoloader fallback

**Files:**
- Create: `includes/class-autoloader.php`

- [ ] **Step 1: Write autoloader**

`includes/class-autoloader.php`:

```php
<?php

declare(strict_types=1);

/**
 * PSR-4 autoloader fallback used when Composer's autoloader is unavailable.
 *
 * Maps the namespace prefix `FluxImporter\` to the plugin's `src/` directory.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'FluxImporter\\';
    $baseDir = __DIR__ . '/../src/';

    if (0 !== strpos($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = $baseDir . str_replace('\\', '/', $relative) . '.php';

    if (is_readable($file)) {
        require $file;
    }
});
```

- [ ] **Step 2: Smoke-check it parses**

Run: `php -l includes/class-autoloader.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Commit**

```bash
git add includes/class-autoloader.php
git commit -m "feat(slice-a): add PSR-4 autoloader fallback"
```

---

## Task 5: Migrator — TDD

**Files:**
- Create: `src/Storage/Database/Migrator.php`
- Test: `tests/Unit/Storage/Database/MigratorTest.php`

- [ ] **Step 1: Write failing tests**

`tests/Unit/Storage/Database/MigratorTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Database;

use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $charset_collate = 'utf8mb4_unicode_ci';
            public function get_charset_collate(): string
            {
                return $this->charset_collate;
            }
        };
    }

    public function test_run_creates_three_tables_and_sets_version(): void
    {
        $migrator = new Migrator(currentVersion: 3);
        $migrator->run();

        $calls = $GLOBALS['wp_test_calls']['dbDelta'] ?? [];
        self::assertCount(1, $calls, 'dbDelta should be called once with all queries.');

        $queries = $calls[0]['queries'];
        self::assertIsArray($queries);
        self::assertCount(3, $queries);

        $joined = implode("\n", $queries);
        self::assertStringContainsString('wp_fluximporter_importers', $joined);
        self::assertStringContainsString('wp_fluximporter_logs', $joined);
        self::assertStringContainsString('wp_fluximporter_files', $joined);

        self::assertSame(3, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_run_is_skipped_when_stored_version_is_current(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 3;

        (new Migrator(currentVersion: 3))->run();

        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls']);
    }

    public function test_run_reapplies_when_stored_version_is_older(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 1;

        (new Migrator(currentVersion: 3))->run();

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(3, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Storage/Database/MigratorTest.php`
Expected: 3 errors — `Class Migrator not found`.

- [ ] **Step 3: Implement Migrator**

`src/Storage/Database/Migrator.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

final class Migrator
{
    public const OPTION_NAME = 'flux_importer_db_version';

    public function __construct(private readonly int $currentVersion)
    {
    }

    public function run(): void
    {
        $stored = (int) get_option(self::OPTION_NAME, 0);
        if ($stored >= $this->currentVersion) {
            return;
        }

        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        $prefix = $wpdb->prefix;
        $charsetCollate = $wpdb->get_charset_collate();

        $importers = "CREATE TABLE {$prefix}fluximporter_importers (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            source_type varchar(50) NOT NULL,
            source_config longtext,
            field_mapping longtext,
            post_type varchar(50) DEFAULT 'post',
            unique_field varchar(255) DEFAULT NULL,
            status varchar(20) DEFAULT 'draft',
            settings longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) {$charsetCollate};";

        $logs = "CREATE TABLE {$prefix}fluximporter_logs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            importer_id varchar(36) NOT NULL,
            status varchar(20) DEFAULT 'pending',
            total_records int DEFAULT 0,
            total_chunks int DEFAULT 0,
            stats longtext,
            started_at datetime,
            completed_at datetime,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_importer (importer_id),
            KEY idx_status (status)
        ) {$charsetCollate};";

        $files = "CREATE TABLE {$prefix}fluximporter_files (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            filename varchar(255) NOT NULL,
            path text NOT NULL,
            type varchar(100) NOT NULL,
            size bigint(20) NOT NULL,
            uploaded_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_uploaded (uploaded_at)
        ) {$charsetCollate};";

        dbDelta([$importers, $logs, $files]);

        update_option(self::OPTION_NAME, $this->currentVersion);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Storage/Database/MigratorTest.php`
Expected: OK (3 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Storage tests/Unit/Storage
git commit -m "feat(slice-a): add Migrator with version-gated dbDelta"
```

---

## Task 6: BaseEndpoint — TDD

**Files:**
- Create: `src/Api/BaseEndpoint.php`
- Test: `tests/Unit/Api/BaseEndpointTest.php`

- [ ] **Step 1: Write failing tests**

`tests/Unit/Api/BaseEndpointTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api;

use FluxImporter\Api\BaseEndpoint;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Response;

final class BaseEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_current_user_can'] = true;
    }

    private function makeSubject(): BaseEndpoint
    {
        return new class extends BaseEndpoint {
            public function register(): void
            {
                $this->registerRoute('things', ['callback' => fn () => null]);
            }

            public function callSuccess(mixed $data, int $status = 200): WP_REST_Response
            {
                return $this->success($data, $status);
            }

            public function callError(string $code, string $message, int $status = 400): WP_Error
            {
                return $this->error($code, $message, $status);
            }

            public function callCheck(): bool
            {
                return $this->checkPermission();
            }
        };
    }

    public function test_success_wraps_data_in_envelope(): void
    {
        $res = $this->makeSubject()->callSuccess(['a' => 1]);

        self::assertSame(200, $res->get_status());
        self::assertSame(['success' => true, 'data' => ['a' => 1]], $res->get_data());
    }

    public function test_error_returns_wp_error_with_status(): void
    {
        $err = $this->makeSubject()->callError('bad', 'Oops', 422);

        self::assertSame('bad', $err->get_error_code());
        self::assertSame('Oops', $err->get_error_message());
        self::assertSame(['status' => 422], $err->get_error_data('bad'));
    }

    public function test_register_route_prefixes_namespace(): void
    {
        $this->makeSubject()->register();

        $calls = $GLOBALS['wp_test_calls']['register_rest_route'];
        self::assertCount(1, $calls);
        self::assertSame('wp/v2/fluximporter', $calls[0]['namespace']);
        self::assertSame('/things', $calls[0]['route']);
        self::assertArrayHasKey('permission_callback', $calls[0]['args']);
    }

    public function test_check_permission_is_filterable(): void
    {
        $GLOBALS['wp_test_current_user_can'] = true;
        $GLOBALS['wp_test_filters']['flux-importer/user/can-manage-options'] =
            static fn (bool $can): bool => false;

        self::assertFalse($this->makeSubject()->callCheck());
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/BaseEndpointTest.php`
Expected: errors — `BaseEndpoint not found`.

- [ ] **Step 3: Implement BaseEndpoint**

`src/Api/BaseEndpoint.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api;

use WP_Error;
use WP_REST_Response;

abstract class BaseEndpoint
{
    public const NAMESPACE = 'wp/v2/fluximporter';

    abstract public function register(): void;

    protected function registerRoute(string $path, array $args, string $method = 'GET'): void
    {
        $args['methods'] = $args['methods'] ?? $method;
        $args['permission_callback'] = $args['permission_callback'] ?? fn (): bool => $this->checkPermission();

        register_rest_route(self::NAMESPACE, '/' . ltrim($path, '/'), $args);
    }

    protected function checkPermission(): bool
    {
        $can = current_user_can('manage_options');
        /** @var bool $filtered */
        $filtered = apply_filters('flux-importer/user/can-manage-options', $can);
        return (bool) $filtered;
    }

    protected function success(mixed $data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response(['success' => true, 'data' => $data], $status);
    }

    protected function error(string $code, string $message, int $status = 400, array $data = []): WP_Error
    {
        $data['status'] = $status;
        return new WP_Error($code, $message, $data);
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/BaseEndpointTest.php`
Expected: OK (4 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Api/BaseEndpoint.php tests/Unit/Api/BaseEndpointTest.php
git commit -m "feat(slice-a): add BaseEndpoint with permission filter and envelope helpers"
```

---

## Task 7: RestController — TDD

**Files:**
- Create: `src/Api/RestController.php`
- Test: `tests/Unit/Api/RestControllerTest.php`

- [ ] **Step 1: Write failing tests**

`tests/Unit/Api/RestControllerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use PHPUnit\Framework\TestCase;

final class RestControllerTest extends TestCase
{
    public function test_register_endpoints_resolves_each_from_container_and_calls_register(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        $endpoint = new class extends BaseEndpoint {
            public int $registerCalls = 0;

            public function register(): void
            {
                $this->registerCalls++;
            }
        };

        $container = new Container();
        $container->set(get_class($endpoint), static fn () => $endpoint);

        $controller = new RestController($container, [get_class($endpoint)]);
        $controller->registerEndpoints();

        self::assertSame(1, $endpoint->registerCalls);
    }

    public function test_register_endpoints_with_empty_list_is_noop(): void
    {
        $GLOBALS['wp_test_calls'] = [];

        (new RestController(new Container(), []))->registerEndpoints();

        self::assertArrayNotHasKey('register_rest_route', $GLOBALS['wp_test_calls']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/Api/RestControllerTest.php`
Expected: errors — `RestController not found`.

- [ ] **Step 3: Implement RestController**

`src/Api/RestController.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Api;

use FluxImporter\Core\Container;

final class RestController
{
    /**
     * @param list<class-string<BaseEndpoint>> $endpoints
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $endpoints
    ) {
    }

    public function registerEndpoints(): void
    {
        foreach ($this->endpoints as $class) {
            /** @var BaseEndpoint $endpoint */
            $endpoint = $this->container->get($class);
            $endpoint->register();
        }
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/Api/RestControllerTest.php`
Expected: OK (2 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Api/RestController.php tests/Unit/Api/RestControllerTest.php
git commit -m "feat(slice-a): add RestController that registers container-resolved endpoints"
```

---

## Task 8: Activator + Deactivator — TDD

**Files:**
- Create: `src/Activator.php`
- Create: `src/Deactivator.php`
- Test: `tests/Unit/ActivatorTest.php`

- [ ] **Step 1: Write failing test**

`tests/Unit/ActivatorTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use FluxImporter\Activator;
use FluxImporter\Deactivator;
use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class ActivatorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function get_charset_collate(): string
            {
                return '';
            }
        };
    }

    public function test_activate_runs_migrator(): void
    {
        Activator::activate(new Migrator(currentVersion: 3));

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(3, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_deactivate_flushes_rewrite_rules(): void
    {
        Deactivator::deactivate();

        self::assertArrayHasKey('flush_rewrite_rules', $GLOBALS['wp_test_calls']);
    }
}
```

- [ ] **Step 2: Run test to see failure**

Run: `vendor/bin/phpunit tests/Unit/ActivatorTest.php`
Expected: errors — classes not found.

- [ ] **Step 3: Implement Activator**

`src/Activator.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Storage\Database\Migrator;

final class Activator
{
    public static function activate(Migrator $migrator): void
    {
        $migrator->run();
    }
}
```

- [ ] **Step 4: Implement Deactivator**

`src/Deactivator.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter;

final class Deactivator
{
    public static function deactivate(): void
    {
        flush_rewrite_rules();
    }
}
```

- [ ] **Step 5: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/ActivatorTest.php`
Expected: OK (2 tests).

- [ ] **Step 6: Commit**

```bash
git add src/Activator.php src/Deactivator.php tests/Unit/ActivatorTest.php
git commit -m "feat(slice-a): add Activator + Deactivator with migration and flush"
```

---

## Task 9: Plugin singleton — TDD

**Files:**
- Create: `src/Plugin.php`
- Test: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Write failing test**

`tests/Unit/PluginTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use FluxImporter\Plugin;
use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function get_charset_collate(): string
            {
                return '';
            }
        };

        // Reset singleton between tests.
        $ref = new \ReflectionProperty(Plugin::class, 'instance');
        $ref->setValue(null, null);
    }

    public function test_get_instance_returns_same_object(): void
    {
        self::assertSame(Plugin::getInstance(), Plugin::getInstance());
    }

    public function test_boot_registers_init_and_rest_api_hooks(): void
    {
        Plugin::getInstance()->boot();

        $actions = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
        self::assertContains('init', $actions);
        self::assertContains('rest_api_init', $actions);
    }

    public function test_boot_registers_removed_post_status_on_init(): void
    {
        Plugin::getInstance()->boot();

        $initHook = null;
        foreach ($GLOBALS['wp_test_calls']['add_action'] as $call) {
            if ('init' === $call['hook'] && 20 === $call['priority']) {
                $initHook = $call['callback'];
                break;
            }
        }

        self::assertNotNull($initHook);
        ($initHook)();

        $statuses = array_column($GLOBALS['wp_test_calls']['register_post_status'] ?? [], 'status');
        self::assertContains('removed', $statuses);
    }

    public function test_container_exposes_core_services(): void
    {
        $plugin = Plugin::getInstance();
        $plugin->boot();

        self::assertInstanceOf(Container::class, $plugin->container());
        self::assertInstanceOf(Migrator::class, $plugin->container()->get(Migrator::class));
        self::assertInstanceOf(RestController::class, $plugin->container()->get(RestController::class));
    }
}
```

- [ ] **Step 2: Run tests to see failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: errors — Plugin not found.

- [ ] **Step 3: Implement Plugin**

`src/Plugin.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Api\RestController;
use FluxImporter\Core\Container;
use FluxImporter\Storage\Database\Migrator;

final class Plugin
{
    private static ?Plugin $instance = null;

    private readonly Container $container;

    private function __construct()
    {
        $this->container = new Container();
        $this->registerCoreServices();
    }

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function boot(): void
    {
        add_action('init', [$this, 'registerRemovedPostStatus'], 20);
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
    }

    public function registerRemovedPostStatus(): void
    {
        register_post_status('removed', [
            'label'                     => __('Removed', 'flux-importer'),
            'public'                    => false,
            'internal'                  => true,
            'exclude_from_search'       => true,
            'show_in_admin_all_list'    => false,
            'show_in_admin_status_list' => false,
        ]);
    }

    public function registerRestRoutes(): void
    {
        $this->container->get(RestController::class)->registerEndpoints();
    }

    private function registerCoreServices(): void
    {
        $version = defined('FLUX_IMPORTER_DB_VERSION') ? (int) FLUX_IMPORTER_DB_VERSION : 3;

        $this->container->set(
            Migrator::class,
            static fn (): Migrator => new Migrator(currentVersion: $version)
        );

        $this->container->set(
            RestController::class,
            static fn (Container $c): RestController => new RestController($c, [])
        );
    }
}
```

- [ ] **Step 4: Run tests to verify green**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php`
Expected: OK (4 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git commit -m "feat(slice-a): add Plugin singleton wiring container, hooks, post status"
```

---

## Task 10: Plugin main file + uninstall

**Files:**
- Create: `fluximporter.php`
- Create: `uninstall.php`

- [ ] **Step 1: Write `fluximporter.php`**

```php
<?php

declare(strict_types=1);

/**
 * Plugin Name: Flux Importer
 * Description: Import data from APIs, files and more into WordPress posts, users and terms.
 * Version:     0.1.0
 * Requires PHP: 8.1
 * Requires at least: 5.0
 * Text Domain: flux-importer
 * Domain Path: /languages
 * License:     GPL-2.0-or-later
 */

if (! defined('ABSPATH')) {
    exit;
}

define('FLUX_IMPORTER_VERSION', '0.1.0');
define('FLUX_IMPORTER_DB_VERSION', 3);
define('FLUX_IMPORTER_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('FLUX_IMPORTER_PLUGIN_URL', plugin_dir_url(__FILE__));
define('FLUX_IMPORTER_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('FLUX_IMPORTER_TEXT_DOMAIN', 'flux-importer');
define('FLUX_IMPORTER_BUILD_DIR', FLUX_IMPORTER_PLUGIN_DIR . 'build/');
define('FLUX_IMPORTER_BUILD_URL', FLUX_IMPORTER_PLUGIN_URL . 'build/');

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    require_once __DIR__ . '/includes/class-autoloader.php';
}

register_activation_hook(__FILE__, static function (): void {
    \FluxImporter\Activator::activate(
        \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Storage\Database\Migrator::class)
    );
});

register_deactivation_hook(__FILE__, static function (): void {
    \FluxImporter\Deactivator::deactivate();
});

\FluxImporter\Plugin::getInstance()->boot();
```

- [ ] **Step 2: Write `uninstall.php`**

```php
<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/** @var \wpdb $wpdb */
global $wpdb;

$tables = [
    $wpdb->prefix . 'fluximporter_importers',
    $wpdb->prefix . 'fluximporter_logs',
    $wpdb->prefix . 'fluximporter_files',
];

foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS `{$table}`"); // phpcs:ignore WordPress.DB
}

delete_option('flux_importer_db_version');
delete_option('flux_importer_settings');
```

- [ ] **Step 3: Syntax check both**

Run: `php -l fluximporter.php && php -l uninstall.php`
Expected: `No syntax errors detected` for both.

- [ ] **Step 4: Commit**

```bash
git add fluximporter.php uninstall.php
git commit -m "feat(slice-a): add plugin main file and uninstall handler"
```

---

## Task 11: PHPStan configuration

**Files:**
- Create: `phpstan.neon`

- [ ] **Step 1: Write `phpstan.neon`**

```yaml
includes:
    - vendor/szepeviktor/phpstan-wordpress/extension.neon

parameters:
    level: 8
    paths:
        - src
        - fluximporter.php
        - uninstall.php
    bootstrapFiles:
        - vendor/php-stubs/wordpress-stubs/wordpress-stubs.php
    ignoreErrors:
        - '#Constant FLUX_IMPORTER_[A-Z_]+ not found.#'
    treatPhpDocTypesAsCertain: false
```

- [ ] **Step 2: Run PHPStan**

Run: `composer phpstan`
Expected: `[OK] No errors`.

Fix any level-8 errors that come up (most likely missing return types or array shape annotations). Re-run until clean.

- [ ] **Step 3: Commit**

```bash
git add phpstan.neon
git commit -m "chore(slice-a): add PHPStan level 8 configuration"
```

---

## Task 12: PHPCS configuration

**Files:**
- Create: `phpcs.xml`

- [ ] **Step 1: Write `phpcs.xml`**

```xml
<?xml version="1.0"?>
<ruleset name="Flux Importer">
    <description>Coding standard for Flux Importer.</description>

    <file>src</file>
    <file>fluximporter.php</file>
    <file>uninstall.php</file>

    <arg name="colors"/>
    <arg name="extensions" value="php"/>
    <arg value="sp"/>

    <rule ref="Itineris"/>

    <config name="minimum_supported_wp_version" value="5.0"/>
    <config name="testVersion" value="8.1-"/>
</ruleset>
```

- [ ] **Step 2: Run PHPCS and fix**

Run: `composer style:check`
If violations, run: `composer style:fix`, then re-check.
Expected: no errors (warnings tolerable).

- [ ] **Step 3: Commit**

```bash
git add phpcs.xml
git commit -m "chore(slice-a): add PHPCS ruleset"
```

---

## Task 13: Final verification + README stub

**Files:**
- Create: `README.md`

- [ ] **Step 1: Write a short README**

```markdown
# Flux Importer

WordPress plugin that imports data from APIs and files into WordPress posts, users and taxonomy terms.

## Status

Work-in-progress rewrite. See `RECREATE_PROMPT.md` for the full product spec and `docs/superpowers/specs/` for per-slice designs.

## Development

```bash
composer install
composer test
composer phpstan
composer style:check
```

Slice A (this branch) ships only the foundations: plugin bootstrap, activation, database migrator, DI container, REST controller. No endpoints, no UI yet.
```

- [ ] **Step 2: Run the full test + analysis gate**

Run: `composer test && composer phpstan && composer style:check`
Expected: all three green.

- [ ] **Step 3: Commit**

```bash
git add README.md
git commit -m "docs(slice-a): add README stub"
```

- [ ] **Step 4: Final manual checklist (no commands, just eyeball)**

- [ ] `composer test` reports ≥ 16 tests passing
- [ ] `composer phpstan` reports 0 errors
- [ ] `composer style:check` reports 0 errors
- [ ] `vendor/`, `build/`, `coverage/` are not committed
- [ ] No React/webpack/package.json files exist on this branch

---

## Post-plan: Push branch and open PR

- [ ] Push: `git push -u origin slice-a-foundations`
- [ ] Open PR via `gh pr create` with a summary listing the 12 implementation tasks and the three CI gates (`composer test`, `composer phpstan`, `composer style:check`).
