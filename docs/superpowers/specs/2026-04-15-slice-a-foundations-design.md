# Slice A — Foundations — Design

**Date:** 2026-04-15
**Branch:** `slice-a-foundations`
**Source of truth:** `RECREATE_PROMPT.md` (rooted spec — this doc only covers decisions NOT already fixed there).

## Scope

Bootstrap + plumbing only. No sources, no destinations, no UI, no AI.

- `fluximporter.php` plugin main + constants
- `includes/class-autoloader.php` PSR-4 fallback
- `src/Plugin.php` singleton; wires activation/deactivation hooks, boots migrator + REST controller on `rest_api_init`, registers `removed` post status on `init@20`
- `src/Activator.php` / `src/Deactivator.php`
- `src/Core/Container.php` minimal DI container (PSR-11-shaped)
- `src/Storage/Database/Migrator.php` creates the 3 tables via `dbDelta`, guarded by `flux_importer_db_version` option
- `src/Api/BaseEndpoint.php` + `src/Api/RestController.php`
- `uninstall.php`
- Composer, PHPUnit 10, PHPStan level 8, PHPCS config
- `tests/` bootstrap + `wp-functions.php` + `wp-classes.php` stubs
- PHPUnit tests for Container, Migrator, BaseEndpoint response envelope, RestController registration

## Decisions (not in RECREATE_PROMPT.md)

### Container

Minimal custom class. PSR-11-shaped API without the `psr/container` dep.

```php
final class Container {
    public function set(string $id, \Closure $factory): void;
    public function get(string $id): mixed;        // throws NotFoundException
    public function has(string $id): bool;
}
```

Factories are closures; resolved instances are memoised. No autowiring, no circular-dependency detection (YAGNI for this project). Exceptions: `FluxImporter\Core\Exceptions\ContainerNotFoundException` extends `\RuntimeException`.

### BaseEndpoint response envelope

Helper methods on `BaseEndpoint`:
- `success(mixed $data, int $status = 200): \WP_REST_Response` → `['success' => true, 'data' => $data]`
- `error(string $code, string $message, int $status = 400, array $data = []): \WP_Error`
- `checkPermission(): bool` → `apply_filters('flux-importer/user/can-manage-options', current_user_can('manage_options'))`
- `registerRoute(string $path, array $args, string $method = 'GET'): void` → wraps `register_rest_route('wp/v2/fluximporter', …)`

### RestController

`RestController` holds a list of endpoint class names (injected). On `rest_api_init` it resolves each via the container and calls `$endpoint->register()`. Slice A registers zero endpoints; it's the wiring that matters so later slices can just append class names.

### Migrator

- Option `flux_importer_db_version` holds the integer schema version.
- `FLUX_IMPORTER_DB_VERSION` constant starts at `3` (matches spec).
- `Migrator::run()` short-circuits if stored version >= constant; otherwise runs `dbDelta` for all three tables and updates the option.
- No down-migrations.

### Testing without WordPress

- `tests/wp-functions.php` declares the minimum stubs Slice A touches: `add_action`, `add_filter`, `apply_filters`, `register_activation_hook`, `register_deactivation_hook`, `register_rest_route`, `get_option`, `update_option`, `current_user_can`, `__`, `esc_html`, `sanitize_text_field`, `wp_parse_args`, `maybe_serialize`, `maybe_unserialize`, `register_post_status`.
- `tests/wp-classes.php` declares `WP_REST_Response`, `WP_REST_Request`, `WP_Error`, `WP_REST_Controller` minimally.
- `tests/bootstrap.php` requires both files then `vendor/autoload.php`.
- Tests use `$GLOBALS['wpdb']` mock where SQL is exercised (Migrator test asserts `dbDelta` is called with expected table SQLs).

### Composer manifest

```json
{
  "name": "fluximporter/fluximporter",
  "type": "wordpress-plugin",
  "require": { "php": ">=8.1" },
  "require-dev": {
    "phpunit/phpunit": "^10",
    "szepeviktor/phpstan-wordpress": "^2",
    "itinerisltd/itineris-wp-coding-standards": "^1",
    "php-stubs/wordpress-stubs": "*"
  },
  "autoload": { "psr-4": { "FluxImporter\\": "src/" } },
  "autoload-dev": { "psr-4": { "FluxImporter\\Tests\\": "tests/" } },
  "scripts": {
    "test": "phpunit",
    "test:coverage": "phpunit --coverage-html coverage",
    "style:check": "phpcs",
    "style:fix": "phpcbf",
    "phpstan": "phpstan analyse"
  }
}
```

### Out of scope (explicit)

- No `package.json` / webpack / React (Slice E).
- No source/destination/engine classes (Slice B+).
- No REST endpoints besides the empty controller.
- No i18n .pot generation (Slice I).

## Acceptance

- `composer install` succeeds.
- `composer test` green.
- `composer phpstan` green at level 8 (only on Slice A files).
- `composer style:check` clean.
- Plugin activates in a WP install without fatals (manual smoke — not gated by CI yet).
- After activation, `wp_options.flux_importer_db_version = 3` and the three tables exist.
- Deactivation and uninstall cleanly remove options + tables.

## Risks / Open Questions

- **Container choice** — user expressed uncertainty; this design commits to the minimal custom class. Can swap to `php-di/php-di` later without changing the API shape.
- **PHPCS ruleset conflicts** — `itinerisltd/itineris-wp-coding-standards` may flag things PHPStan-level-8 strict-types code won't trip. Accept warnings for now; tune the ruleset in Slice I.
