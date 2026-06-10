# Slice F — Admin Frontend Foundation + MainPage Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stand up the JavaScript build chain (`@wordpress/scripts` + PostCSS + Tailwind) and ship the WP admin **MainPage** as a list view of importers with a working delete flow. Create / Edit / Run buttons render as stub links whose target pages 404 until later slices register them.

**Architecture:** Three small PHP classes under a new `src/Admin/` namespace (`MenuRegistrar`, `AssetEnqueuer`, `MainPageController`) wired into the existing `Plugin` container. On the frontend, a thin `webpack.config.js` extends `@wordpress/scripts`' preset to enable multi-entry (`main`, `shared`) and PostCSS+Tailwind. Tailwind is scoped to `.flux-importer-app` via `important:` so it never bleeds into wp-admin chrome. JS layout: `assets/admin/js/{shared,main}/` for source, `assets/admin/js/__tests__/` for Jest specs, `assets/admin/css/` for Tailwind inputs, `build/` for compiled output (gitignored).

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10.5.63, PHPStan level 8, Itineris PHPCS. New JS toolchain: `@wordpress/scripts` ^27, `tailwindcss` ^3, `postcss`, `autoprefixer`, `@wordpress/eslint-plugin`, `@wordpress/stylelint-config`. Jest comes bundled with `@wordpress/scripts` (jsdom env, babel preset).

**Reference spec:** `docs/superpowers/specs/2026-06-09-slice-f-admin-foundation-mainpage-design.md`

**Important global rules for every commit in this plan:**
- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts messages with `cat -n` prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Admin/MenuRegistrar.php` | `admin_menu` callback; registers the `flux-importer` top-level menu |
| `src/Admin/AssetEnqueuer.php` | `admin_enqueue_scripts` callback; loads `build/main.{js,css}` + `build/shared.{js,css}` only on our screen; localizes `fluxImporterMain` |
| `src/Admin/MainPageController.php` | The `add_menu_page` render callback; echoes the React mount point + no-JS fallback |

### Created — PHP tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Admin/MenuRegistrarTest.php` | Asserts `add_menu_page` called with the right slug/icon/capability/position |
| `tests/Unit/Admin/AssetEnqueuerTest.php` | Asserts enqueue + localize on our screen; asserts no-op on others |
| `tests/Unit/Admin/MainPageControllerTest.php` | Asserts the render output contains the mount div and a no-JS message |

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `package.json`, `package-lock.json` | npm deps + `lint:js` / `lint:css` / `build` / `start` / `test` scripts |
| `webpack.config.js` | Multi-entry + PostCSS injection |
| `postcss.config.js` | Tailwind + Autoprefixer |
| `tailwind.config.js` | `important: '.flux-importer-app'`, content globs |
| `.eslintrc.js` | Extends `plugin:@wordpress/eslint-plugin/recommended` |
| `.stylelintrc.json` | Extends `@wordpress/stylelint-config` |
| `assets/admin/css/main.css` | Tailwind input |
| `assets/admin/css/shared.css` | Tailwind input (currently identical body) |
| `assets/admin/js/shared/restClient.js` | `apiFetch` wrapper; normalized errors |
| `assets/admin/js/shared/useImporters.js` | Hook: load + delete importers with optimistic updates |
| `assets/admin/js/shared/formatters.js` | Pretty labels + Tailwind status color map |
| `assets/admin/js/main/index.js` | Entry; mounts `<MainPage />` |
| `assets/admin/js/main/MainPage.jsx` | Top-level component |
| `assets/admin/js/main/components/PageHeader.jsx` | Title + "Create new" CTA |
| `assets/admin/js/main/components/ImporterList.jsx` | Loading / error / empty / table branches |
| `assets/admin/js/main/components/ImporterTable.jsx` | Table chrome |
| `assets/admin/js/main/components/ImporterRow.jsx` | One row with chips + action buttons |
| `assets/admin/js/main/components/EmptyState.jsx` | Zero-importers CTA |
| `assets/admin/js/main/components/DeleteConfirmDialog.jsx` | Modal: confirm by re-typing name |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/restClient.test.js` | Error normalization shape |
| `assets/admin/js/__tests__/useImporters.test.js` | Load, delete success, delete failure rollback |
| `assets/admin/js/__tests__/formatters.test.js` | Labels + status color map |
| `assets/admin/js/__tests__/MainPage.test.jsx` | Renders header + list states |
| `assets/admin/js/__tests__/ImporterRow.test.jsx` | Action buttons + chips |
| `assets/admin/js/__tests__/EmptyState.test.jsx` | CTA renders + link target |
| `assets/admin/js/__tests__/DeleteConfirmDialog.test.jsx` | Confirm gates on name match |

### Modified

| Path | Change |
|------|--------|
| `tests/wp-functions.php` | Add stubs: `add_menu_page`, `add_submenu_page`, `wp_enqueue_script`, `wp_enqueue_style`, `wp_register_script`, `wp_register_style`, `wp_localize_script`, `wp_set_script_translations`, `rest_url`, `wp_create_nonce`, `get_current_screen` |
| `src/Plugin.php` | Container bindings for the three new Admin services; `boot()` wires `admin_menu` + `admin_enqueue_scripts` |
| `.gitignore` | Add `build/`, `node_modules/` |
| `phpcs.xml` | No change (the existing `<file>src</file>` line picks up `src/Admin/` automatically — verify in Task 5) |
| `phpstan.neon` | No change (same reason; verify in Task 5) |

---

## Task 1: Extend PHP test stubs for the admin surface — TDD-light

The new PHP classes use WP admin functions that aren't stubbed yet. Add them with the `wp_test_calls` recorder pattern that the rest of the suite already uses.

**Files:**
- Modify: `tests/wp-functions.php`

- [ ] **Step 1: Write a smoke test asserting each new stub exists and records into `wp_test_calls`**

Create `tests/Unit/wpStubsAdminTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class WpStubsAdminTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_current_screen'] = null;
    }

    public function test_add_menu_page_records_call_and_returns_hook_suffix(): void
    {
        $hook = add_menu_page('Flux', 'Flux', 'manage_options', 'flux-importer', static fn () => null, 'dashicons-download', 25);
        self::assertSame('toplevel_page_flux-importer', $hook);
        self::assertCount(1, $GLOBALS['wp_test_calls']['add_menu_page']);
        self::assertSame('flux-importer', $GLOBALS['wp_test_calls']['add_menu_page'][0]['menu_slug']);
    }

    public function test_wp_enqueue_script_and_style_record_calls(): void
    {
        wp_enqueue_script('flux-main', 'https://example.test/main.js', ['wp-element'], '1.0.0', true);
        wp_enqueue_style('flux-main', 'https://example.test/main.css', [], '1.0.0');
        self::assertCount(1, $GLOBALS['wp_test_calls']['wp_enqueue_script']);
        self::assertCount(1, $GLOBALS['wp_test_calls']['wp_enqueue_style']);
        self::assertSame(['wp-element'], $GLOBALS['wp_test_calls']['wp_enqueue_script'][0]['deps']);
    }

    public function test_wp_localize_script_records_data_payload(): void
    {
        wp_localize_script('flux-main', 'fluxImporterMain', ['restUrl' => 'x', 'restNonce' => 'y']);
        self::assertSame(
            ['restUrl' => 'x', 'restNonce' => 'y'],
            $GLOBALS['wp_test_calls']['wp_localize_script'][0]['data'],
        );
    }

    public function test_rest_url_and_wp_create_nonce_return_deterministic_strings(): void
    {
        self::assertSame('https://example.test/wp-json/wp/v2/fluximporter/', rest_url('wp/v2/fluximporter/'));
        self::assertSame('test-nonce-wp_rest', wp_create_nonce('wp_rest'));
    }

    public function test_get_current_screen_returns_seeded_object(): void
    {
        $GLOBALS['wp_test_current_screen'] = (object) ['id' => 'toplevel_page_flux-importer'];
        $screen = get_current_screen();
        self::assertNotNull($screen);
        self::assertSame('toplevel_page_flux-importer', $screen->id);
    }
}
```

- [ ] **Step 2: Run to confirm failure**

Run: `vendor/bin/phpunit tests/Unit/wpStubsAdminTest.php 2>&1 | tail -10`
Expected: `Call to undefined function add_menu_page()` (or similar).

- [ ] **Step 3: Add the stubs at the bottom of `tests/wp-functions.php` (above the `ABSPATH` define)**

```php
if (! function_exists('add_menu_page')) {
    function add_menu_page(
        string $page_title,
        string $menu_title,
        string $capability,
        string $menu_slug,
        callable|string $callback = '',
        string $icon_url = '',
        int|null|float $position = null
    ): string {
        $GLOBALS['wp_test_calls']['add_menu_page'][] = compact(
            'page_title',
            'menu_title',
            'capability',
            'menu_slug',
            'callback',
            'icon_url',
            'position',
        );
        return 'toplevel_page_' . $menu_slug;
    }
}

if (! function_exists('add_submenu_page')) {
    function add_submenu_page(
        ?string $parent_slug,
        string $page_title,
        string $menu_title,
        string $capability,
        string $menu_slug,
        callable|string $callback = '',
        int|null|float $position = null
    ): string|false {
        $GLOBALS['wp_test_calls']['add_submenu_page'][] = compact(
            'parent_slug',
            'page_title',
            'menu_title',
            'capability',
            'menu_slug',
            'callback',
            'position',
        );
        return null === $parent_slug ? 'admin_page_' . $menu_slug : $parent_slug . '_page_' . $menu_slug;
    }
}

if (! function_exists('wp_enqueue_script')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_enqueue_script(
        string $handle,
        string $src = '',
        array $deps = [],
        string|bool|null $ver = false,
        bool|array $in_footer = false
    ): bool {
        $GLOBALS['wp_test_calls']['wp_enqueue_script'][] = compact('handle', 'src', 'deps', 'ver', 'in_footer');
        return true;
    }
}

if (! function_exists('wp_register_script')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_register_script(
        string $handle,
        string $src,
        array $deps = [],
        string|bool|null $ver = false,
        bool|array $in_footer = false
    ): bool {
        $GLOBALS['wp_test_calls']['wp_register_script'][] = compact('handle', 'src', 'deps', 'ver', 'in_footer');
        return true;
    }
}

if (! function_exists('wp_enqueue_style')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_enqueue_style(
        string $handle,
        string $src = '',
        array $deps = [],
        string|bool|null $ver = false,
        string $media = 'all'
    ): bool {
        $GLOBALS['wp_test_calls']['wp_enqueue_style'][] = compact('handle', 'src', 'deps', 'ver', 'media');
        return true;
    }
}

if (! function_exists('wp_register_style')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_register_style(
        string $handle,
        string $src,
        array $deps = [],
        string|bool|null $ver = false,
        string $media = 'all'
    ): bool {
        $GLOBALS['wp_test_calls']['wp_register_style'][] = compact('handle', 'src', 'deps', 'ver', 'media');
        return true;
    }
}

if (! function_exists('wp_localize_script')) {
    function wp_localize_script(string $handle, string $object_name, mixed $data): bool
    {
        $GLOBALS['wp_test_calls']['wp_localize_script'][] = compact('handle', 'object_name', 'data');
        return true;
    }
}

if (! function_exists('wp_set_script_translations')) {
    function wp_set_script_translations(string $handle, string $domain = 'default', string $path = ''): bool
    {
        $GLOBALS['wp_test_calls']['wp_set_script_translations'][] = compact('handle', 'domain', 'path');
        return true;
    }
}

if (! function_exists('rest_url')) {
    function rest_url(string $path = '', string $scheme = 'rest'): string
    {
        return 'https://example.test/wp-json/' . ltrim($path, '/');
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce(string $action = '-1'): string
    {
        return 'test-nonce-' . $action;
    }
}

if (! function_exists('get_current_screen')) {
    function get_current_screen(): ?object
    {
        return $GLOBALS['wp_test_current_screen'] ?? null;
    }
}
```

Also add `$GLOBALS['wp_test_current_screen'] = null;` to the seeded-globals block at the top of `tests/wp-functions.php` (where `wp_test_calls` etc. are seeded).

- [ ] **Step 4: Run to verify the smoke test passes**

Run: `vendor/bin/phpunit tests/Unit/wpStubsAdminTest.php 2>&1 | tail -10`
Expected: `OK (5 tests, ...)`.

- [ ] **Step 5: Run the full suite + static gates**

Run: `composer test 2>&1 | tail -5` → green.
Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
test(slice-f): add admin-surface WP function stubs

Adds add_menu_page, add_submenu_page, wp_enqueue_script/style,
wp_register_script/style, wp_localize_script, wp_set_script_translations,
rest_url, wp_create_nonce, get_current_screen so Slice F's MenuRegistrar
and AssetEnqueuer can be unit-tested via the existing wp_test_calls
recorder pattern.
```

```bash
git add tests/wp-functions.php tests/Unit/wpStubsAdminTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `MenuRegistrar` — TDD

**Files:**
- Create: `src/Admin/MenuRegistrar.php`
- Create: `tests/Unit/Admin/MenuRegistrarTest.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Admin/MenuRegistrarTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\MainPageController;
use FluxImporter\Admin\MenuRegistrar;
use PHPUnit\Framework\TestCase;

final class MenuRegistrarTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_register_invokes_add_menu_page_with_expected_args(): void
    {
        $controller = new MainPageController();
        $registrar  = new MenuRegistrar($controller);

        $registrar->register();

        self::assertArrayHasKey('add_menu_page', $GLOBALS['wp_test_calls']);
        $call = $GLOBALS['wp_test_calls']['add_menu_page'][0];

        self::assertSame('Flux Importer', $call['page_title']);
        self::assertSame('Flux Importer', $call['menu_title']);
        self::assertSame('manage_options', $call['capability']);
        self::assertSame('flux-importer', $call['menu_slug']);
        self::assertSame('dashicons-download', $call['icon_url']);
        self::assertSame(25, $call['position']);
        self::assertIsCallable($call['callback']);
    }

    public function test_register_uses_controller_render_as_callback(): void
    {
        $controller = new MainPageController();
        $registrar  = new MenuRegistrar($controller);

        $registrar->register();

        $call = $GLOBALS['wp_test_calls']['add_menu_page'][0];
        self::assertSame([$controller, 'render'], $call['callback']);
    }
}
```

- [ ] **Step 2: Run to verify the failure**

Run: `vendor/bin/phpunit tests/Unit/Admin/MenuRegistrarTest.php 2>&1 | tail -10`
Expected: `Class "FluxImporter\Admin\MenuRegistrar" not found`.

- [ ] **Step 3: Implement `MainPageController` (stub) and `MenuRegistrar`**

Create `src/Admin/MainPageController.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MainPageController
{
    public function render(): void
    {
        // Real body lands in Task 3.
    }
}
```

Create `src/Admin/MenuRegistrar.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(private readonly MainPageController $controller)
    {
    }

    public function register(): void
    {
        add_menu_page(
            __('Flux Importer', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->controller, 'render'],
            'dashicons-download',
            25,
        );
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `vendor/bin/phpunit tests/Unit/Admin/MenuRegistrarTest.php 2>&1 | tail -10`
Expected: `OK (2 tests, ...)`.

- [ ] **Step 5: Run static gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add MenuRegistrar for the flux-importer admin page

Registers a single top-level menu (flux-importer) wired to the
MainPageController render callback. Icon dashicons-download,
capability manage_options, position 25. Other §14 menu slugs
(create/edit/run/settings) land in their respective slices.
```

```bash
git add src/Admin/MenuRegistrar.php src/Admin/MainPageController.php tests/Unit/Admin/MenuRegistrarTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `MainPageController` render output — TDD

The controller already exists as a stub. Now fill in the render body.

**Files:**
- Modify: `src/Admin/MainPageController.php`
- Create: `tests/Unit/Admin/MainPageControllerTest.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Admin/MainPageControllerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\MainPageController;
use PHPUnit\Framework\TestCase;

final class MainPageControllerTest extends TestCase
{
    public function test_render_outputs_react_mount_div_and_no_js_fallback(): void
    {
        $controller = new MainPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('id="flux-importer-main"', $html);
        self::assertStringContainsString('flux-importer-app', $html);
        self::assertStringContainsString('<noscript>', $html);
    }

    public function test_render_escapes_no_js_message(): void
    {
        $controller = new MainPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        // The noscript fallback text contains plain text, no raw HTML tags inside.
        self::assertMatchesRegularExpression('#<noscript>[^<]+</noscript>#', $html);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/Admin/MainPageControllerTest.php 2>&1 | tail -10`
Expected: assertion failure on `id="flux-importer-main"`.

- [ ] **Step 3: Fill in the render body**

Replace `src/Admin/MainPageController.php` body:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MainPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-main"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
```

Note: `esc_html__` is already stubbed in `tests/wp-functions.php` (used elsewhere in the suite). If a missing-stub error appears, grep `tests/wp-functions.php` to confirm; if absent, add `function esc_html__(string $text, string $domain = 'default'): string { return $text; }` alongside the other stubs.

- [ ] **Step 4: Run to verify the test passes**

Run: `vendor/bin/phpunit tests/Unit/Admin/MainPageControllerTest.php 2>&1 | tail -10`
Expected: `OK (2 tests, ...)`.

- [ ] **Step 5: Run static gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): render the MainPage mount point and no-JS fallback

MainPageController echoes a <div class="wrap"> wrapper, a
.flux-importer-app body for Tailwind scoping, the #flux-importer-main
mount node React will hydrate into, and a <noscript> message for
users without JavaScript.
```

```bash
git add src/Admin/MainPageController.php tests/Unit/Admin/MainPageControllerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: `AssetEnqueuer` — TDD

Loads the compiled bundles and localizes `fluxImporterMain`. Returns early on any admin screen that isn't ours.

**Files:**
- Create: `src/Admin/AssetEnqueuer.php`
- Create: `tests/Unit/Admin/AssetEnqueuerTest.php`

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Admin/AssetEnqueuerTest.php`:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\AssetEnqueuer;
use PHPUnit\Framework\TestCase;

final class AssetEnqueuerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_enqueue_is_noop_on_other_screens(): void
    {
        $enqueuer = new AssetEnqueuer(buildDir: '/tmp/flux/build/', buildUrl: 'https://example.test/build/');

        $enqueuer->enqueue('edit.php');
        $enqueuer->enqueue('plugins.php');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);
    }

    public function test_enqueue_loads_shared_then_main_on_our_screen(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];");
        file_put_contents($buildDir . 'main.asset.php',   "<?php return ['dependencies' => ['wp-element', 'wp-api-fetch', 'wp-i18n', 'flux-importer-shared'], 'version' => 'main-v1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(2, $scripts);
        self::assertSame('flux-importer-shared', $scripts[0]['handle']);
        self::assertSame('https://example.test/build/shared.js', $scripts[0]['src']);
        self::assertSame(['wp-element'], $scripts[0]['deps']);
        self::assertSame('shared-v1', $scripts[0]['ver']);
        self::assertTrue($scripts[0]['in_footer']);

        self::assertSame('flux-importer-main', $scripts[1]['handle']);
        self::assertSame('https://example.test/build/main.js', $scripts[1]['src']);
        self::assertContains('flux-importer-shared', $scripts[1]['deps']);

        $styles = $GLOBALS['wp_test_calls']['wp_enqueue_style'];
        self::assertCount(2, $styles);
        self::assertSame('flux-importer-shared', $styles[0]['handle']);
        self::assertSame('https://example.test/build/shared.css', $styles[0]['src']);
        self::assertSame('flux-importer-main', $styles[1]['handle']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'main.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_localizes_flux_importer_main_with_expected_keys(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'main.asset.php',   "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-main', $localize[0]['handle']);
        self::assertSame('fluxImporterMain', $localize[0]['object_name']);

        $data = $localize[0]['data'];
        self::assertSame('https://example.test/wp-json/wp/v2/fluximporter/', $data['restUrl']);
        self::assertSame('test-nonce-wp_rest', $data['restNonce']);
        self::assertIsBool($data['isDev']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'main.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_skips_silently_if_build_files_missing(): void
    {
        $enqueuer = new AssetEnqueuer(buildDir: '/tmp/nonexistent-flux-build/', buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('toplevel_page_flux-importer');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/Admin/AssetEnqueuerTest.php 2>&1 | tail -10`
Expected: `Class "FluxImporter\Admin\AssetEnqueuer" not found`.

- [ ] **Step 3: Implement `AssetEnqueuer`**

Create `src/Admin/AssetEnqueuer.php`:

```php
<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

final class AssetEnqueuer
{
    private const SCREEN_ID         = 'toplevel_page_flux-importer';
    private const SHARED_HANDLE     = 'flux-importer-shared';
    private const MAIN_HANDLE       = 'flux-importer-main';
    private const LOCALIZE_VAR      = 'fluxImporterMain';

    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        if (self::SCREEN_ID !== $hookSuffix) {
            return;
        }

        $shared = $this->readAsset('shared');
        $main   = $this->readAsset('main');
        if (null === $shared || null === $main) {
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

        wp_enqueue_script(
            self::MAIN_HANDLE,
            $this->buildUrl . 'main.js',
            array_values(array_unique(array_merge($main['dependencies'], [self::SHARED_HANDLE]))),
            $main['version'],
            true,
        );
        wp_enqueue_style(
            self::MAIN_HANDLE,
            $this->buildUrl . 'main.css',
            [self::SHARED_HANDLE],
            $main['version'],
        );

        wp_localize_script(self::MAIN_HANDLE, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url('wp/v2/fluximporter/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
        ]);
    }

    /**
     * @return array{dependencies: list<string>, version: string}|null
     */
    private function readAsset(string $name): ?array
    {
        $path = $this->buildDir . $name . '.asset.php';
        if (! is_file($path)) {
            return null;
        }
        /** @var array{dependencies?: list<string>, version?: string} $payload */
        $payload = require $path;
        return [
            'dependencies' => $payload['dependencies'] ?? [],
            'version'      => (string) ($payload['version'] ?? '0'),
        ];
    }
}
```

- [ ] **Step 4: Run to verify all four tests pass**

Run: `vendor/bin/phpunit tests/Unit/Admin/AssetEnqueuerTest.php 2>&1 | tail -10`
Expected: `OK (4 tests, ...)`.

- [ ] **Step 5: Run static gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add AssetEnqueuer for the flux-importer admin screen

Enqueues shared + main JS/CSS bundles, reads dependency arrays from
*.asset.php files generated by @wordpress/scripts, and localizes
fluxImporterMain with restUrl + restNonce + isDev. Returns early on
unrelated admin screens and skips silently when build artifacts are
missing (avoids fatals during plugin updates while a rebuild is queued).
```

```bash
git add src/Admin/AssetEnqueuer.php tests/Unit/Admin/AssetEnqueuerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: Wire admin services into `Plugin` + `boot()` — TDD-light

Bind the three Admin classes in the container and hook them into `admin_menu` / `admin_enqueue_scripts`. Also extend `PluginTest` to assert the resolutions.

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Add the failing assertions to `PluginTest`**

Append to `tests/Unit/PluginTest.php` (inside the existing class):

```php
public function test_container_resolves_slice_f_admin_services(): void
{
    $container = \FluxImporter\Plugin::getInstance()->container();

    self::assertInstanceOf(\FluxImporter\Admin\MenuRegistrar::class, $container->get(\FluxImporter\Admin\MenuRegistrar::class));
    self::assertInstanceOf(\FluxImporter\Admin\AssetEnqueuer::class, $container->get(\FluxImporter\Admin\AssetEnqueuer::class));
    self::assertInstanceOf(\FluxImporter\Admin\MainPageController::class, $container->get(\FluxImporter\Admin\MainPageController::class));
}

public function test_boot_wires_admin_menu_and_admin_enqueue_scripts(): void
{
    $GLOBALS['wp_test_calls'] = [];
    \FluxImporter\Plugin::getInstance()->boot();

    $hooks = array_column($GLOBALS['wp_test_calls']['add_action'] ?? [], 'hook');
    self::assertContains('admin_menu', $hooks);
    self::assertContains('admin_enqueue_scripts', $hooks);
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -10`
Expected: container `get()` throws "service not bound" or `assertContains` fails.

- [ ] **Step 3: Wire the services in `src/Plugin.php`**

In `registerCoreServices()` (after the existing bindings, before the closing brace), add:

```php
$this->container->set(
    \FluxImporter\Admin\MainPageController::class,
    static fn (): \FluxImporter\Admin\MainPageController => new \FluxImporter\Admin\MainPageController(),
);
$this->container->set(
    \FluxImporter\Admin\MenuRegistrar::class,
    static fn (Container $c): \FluxImporter\Admin\MenuRegistrar =>
        new \FluxImporter\Admin\MenuRegistrar($c->get(\FluxImporter\Admin\MainPageController::class)),
);
$this->container->set(
    \FluxImporter\Admin\AssetEnqueuer::class,
    static fn (): \FluxImporter\Admin\AssetEnqueuer => new \FluxImporter\Admin\AssetEnqueuer(
        buildDir: defined('FLUX_IMPORTER_BUILD_DIR') ? FLUX_IMPORTER_BUILD_DIR : __DIR__ . '/../build/',
        buildUrl: defined('FLUX_IMPORTER_BUILD_URL') ? FLUX_IMPORTER_BUILD_URL : '',
    ),
);
```

In `boot()` add two new `add_action` lines (after the existing two), pointing at thin wrapper methods on `Plugin` itself. PHPStan level 8 rejects `[$this->container->get(X::class), 'method']` because `Container::get()` returns `mixed` — the resulting `[mixed, string]` is not a `callable`. The repo's PHPStan policy forbids `@var` / `assert` / `@phpstan-ignore`, so the existing `registerRestRoutes()` wrapper-method pattern (see `src/Plugin.php`) is the canonical fix:

```php
add_action('admin_menu', [$this, 'registerAdminMenu']);
add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
```

Then add the two wrapper methods alongside `registerRestRoutes()`:

```php
public function registerAdminMenu(): void
{
    $this->container->get(\FluxImporter\Admin\MenuRegistrar::class)->register();
}

public function enqueueAdminAssets(string $hookSuffix): void
{
    $this->container->get(\FluxImporter\Admin\AssetEnqueuer::class)->enqueue($hookSuffix);
}
```

- [ ] **Step 4: Run to verify the tests pass**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -10`
Expected: `OK (X tests, ...)`.

Run the full PHP suite to confirm no regression:
Run: `composer test 2>&1 | tail -5` → green.

- [ ] **Step 5: Static gates**

Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 6: Verify phpcs / phpstan picked up `src/Admin/`**

Run: `composer style:check 2>&1 | grep -i admin` — should show no failures, but the absence of errors does NOT confirm coverage. Run `vendor/bin/phpcs src/Admin/ -p 2>&1 | tail -5` and confirm files are being inspected (look for `S` or `.` per file rather than "ERROR ... no files were inspected").
Run: `vendor/bin/phpstan analyse src/Admin/ 2>&1 | tail -3` → `[OK] No errors`.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): bind admin services and hook admin_menu/admin_enqueue

MainPageController, MenuRegistrar, and AssetEnqueuer resolve from the
container. boot() now hooks admin_menu -> MenuRegistrar::register and
admin_enqueue_scripts -> AssetEnqueuer::enqueue so the WP admin sidebar
gets a Flux Importer entry and the bundles load on that screen.
```

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: JS toolchain scaffold + sanity Jest test

Stand up `package.json`, `webpack.config.js`, `postcss.config.js`, `tailwind.config.js`, `.eslintrc.js`, `.stylelintrc.json`, `.gitignore` updates, and a trivial sanity Jest test. After this task, `npm test`, `npm run lint:js`, `npm run lint:css`, and `npm run build` all run cleanly.

**Files:**
- Create: `package.json`, `package-lock.json` (the lock file is generated by `npm install`)
- Create: `webpack.config.js`, `postcss.config.js`, `tailwind.config.js`
- Create: `.eslintrc.js`, `.stylelintrc.json`
- Create: `assets/admin/css/main.css`, `assets/admin/css/shared.css`
- Create: `assets/admin/js/shared/index.js`, `assets/admin/js/main/index.js` (minimal entry stubs for webpack)
- Create: `assets/admin/js/__tests__/sanity.test.js`
- Modify: `.gitignore`

- [ ] **Step 1: Create `package.json`**

```json
{
  "name": "fluximporter",
  "version": "0.1.0",
  "private": true,
  "description": "Build pipeline for the Flux Importer admin UI.",
  "scripts": {
    "build": "wp-scripts build",
    "start": "wp-scripts start",
    "test": "wp-scripts test-unit-js --passWithNoTests",
    "lint:js": "wp-scripts lint-js assets/admin/js",
    "lint:css": "wp-scripts lint-style 'assets/admin/css/**/*.css'"
  },
  "devDependencies": {
    "@wordpress/scripts": "^27.0.0",
    "@wordpress/stylelint-config": "^22.0.0",
    "autoprefixer": "^10.4.0",
    "postcss": "^8.4.0",
    "postcss-loader": "^7.0.0",
    "tailwindcss": "^3.4.0"
  }
}
```

- [ ] **Step 2: Create build configs**

`webpack.config.js`:

```js
/** @type {import('webpack').Configuration} */
const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const path = require('path');

module.exports = {
  ...defaultConfig,
  entry: {
    shared: path.resolve(__dirname, 'assets/admin/js/shared/index.js'),
    main:   path.resolve(__dirname, 'assets/admin/js/main/index.js'),
  },
  output: {
    ...defaultConfig.output,
    path: path.resolve(__dirname, 'build'),
  },
};
```

`postcss.config.js`:

```js
module.exports = {
  plugins: {
    tailwindcss: {},
    autoprefixer: {},
  },
};
```

`tailwind.config.js`:

```js
/** @type {import('tailwindcss').Config} */
module.exports = {
  content: ['./assets/admin/js/**/*.{js,jsx}'],
  important: '.flux-importer-app',
  theme: { extend: {} },
  plugins: [],
};
```

`.eslintrc.js`:

```js
module.exports = {
  root: true,
  extends: ['plugin:@wordpress/eslint-plugin/recommended'],
  rules: {
    'no-console': 'error',
  },
  overrides: [
    {
      files: ['**/__tests__/**/*.js', '**/__tests__/**/*.jsx', '**/*.test.js', '**/*.test.jsx'],
      env: { jest: true },
    },
  ],
};
```

(The `overrides` block prevents `describe`/`it`/`expect`/`jest` from being flagged as `no-undef` in test files; without it the sanity Jest spec in Step 4 and every later Jest spec will fail `npm run lint:js`.)

`.stylelintrc.json`:

```json
{
  "extends": "@wordpress/stylelint-config",
  "rules": {
    "at-rule-no-unknown": [
      true,
      { "ignoreAtRules": ["tailwind", "apply", "layer", "config", "screen"] }
    ]
  }
}
```

`assets/admin/css/main.css`:

```css
@tailwind base;
@tailwind components;
@tailwind utilities;
```

`assets/admin/css/shared.css`:

```css
@tailwind base;
@tailwind components;
@tailwind utilities;
```

`assets/admin/js/shared/index.js`:

```js
import '../../css/shared.css';
// Shared bundle entry — populated in Tasks 7–9.
```

`assets/admin/js/main/index.js`:

```js
import '../../css/main.css';
// Main bundle entry — populated in Task 10.
```

(The CSS import is required: `@wordpress/scripts`' MiniCssExtractPlugin only emits `build/<entry>.css` for CSS that an entry actually imports. Without these imports the build emits zero-byte CSS files and Tailwind utilities never reach the page.)

- [ ] **Step 3: Verify `.gitignore` covers `build/` and `node_modules/`**

Run: `git check-ignore -v build/ node_modules/`

Expected: both already ignored by the existing `.gitignore` (rules at lines 2–3 in the fluximporter repo). If they're not, append both as top-level patterns. No commit needed if already covered.

- [ ] **Step 4: Create sanity Jest test**

`assets/admin/js/__tests__/sanity.test.js`:

```js
describe('Jest sanity', () => {
  it('runs', () => {
    expect(1 + 1).toBe(2);
  });
});
```

- [ ] **Step 5: Install + verify each gate**

Run from project root:

```bash
npm install
```

Expected: lockfile generated, no errors. (Network call — if the host blocks npm registry, surface to the user and wait.)

```bash
npm test 2>&1 | tail -10
```

Expected: `Tests: 1 passed, 1 total`.

```bash
npm run lint:js 2>&1 | tail -5
```

Expected: silent (just `> wp-scripts lint-js ...` echo, no findings).

```bash
npm run lint:css 2>&1 | tail -5
```

Expected: silent.

```bash
npm run build 2>&1 | tail -15
```

Expected: webpack emits `build/main.js`, `build/main.css`, `build/main.asset.php`, `build/shared.js`, `build/shared.css`, `build/shared.asset.php`. No errors. Warnings about empty entry bundles are acceptable at this stage.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
build(slice-f): scaffold @wordpress/scripts + Tailwind + Jest toolchain

Adds package.json with build/start/test/lint scripts, a thin
webpack.config.js that extends @wordpress/scripts to enable the
shared+main multi-entry layout, PostCSS pipeline with Tailwind v3
scoped via `important: '.flux-importer-app'`, ESLint and Stylelint
configs extending the WordPress presets, and a sanity Jest spec to
prove the test runner is wired. build/ and node_modules/ join
.gitignore.
```

```bash
git add package.json package-lock.json webpack.config.js postcss.config.js tailwind.config.js .eslintrc.js .stylelintrc.json .gitignore assets/admin/css/main.css assets/admin/css/shared.css assets/admin/js/shared/index.js assets/admin/js/main/index.js assets/admin/js/__tests__/sanity.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `restClient.js` — TDD

Wrapper over `@wordpress/api-fetch` that prepends the REST root, attaches the nonce middleware, and normalizes errors.

**Files:**
- Create: `assets/admin/js/shared/restClient.js`
- Modify: `assets/admin/js/shared/index.js` (re-export)
- Create: `assets/admin/js/__tests__/restClient.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/restClient.test.js`:

```js
jest.mock('@wordpress/api-fetch', () => {
  const fn = jest.fn();
  fn.use = jest.fn();
  fn.createNonceMiddleware = jest.fn(() => 'nonce-mw');
  fn.createRootURLMiddleware = jest.fn(() => 'root-mw');
  return { __esModule: true, default: fn };
});

import apiFetch from '@wordpress/api-fetch';
import { restClient, __resetForTests } from '../shared/restClient.js';

describe('restClient', () => {
  beforeEach(() => {
    apiFetch.mockReset();
    apiFetch.use.mockReset();
    global.window.fluxImporterMain = {
      restUrl: 'https://example.test/wp-json/wp/v2/fluximporter/',
      restNonce: 'abc123',
      isDev: false,
    };
    __resetForTests();
  });

  it('installs nonce + root URL middleware on first use', async () => {
    apiFetch.mockResolvedValue([]);
    await restClient.get('importers');
    expect(apiFetch.createNonceMiddleware).toHaveBeenCalledWith('abc123');
    expect(apiFetch.use).toHaveBeenCalledWith('nonce-mw');
    expect(apiFetch.use).toHaveBeenCalledWith('root-mw');
  });

  it('prepends the plugin REST path to requests', async () => {
    apiFetch.mockResolvedValue({ ok: true });
    await restClient.get('importers');
    expect(apiFetch).toHaveBeenCalledWith({ path: '/wp/v2/fluximporter/importers', method: 'GET' });
  });

  it('normalizes errors to { code, message, status }', async () => {
    apiFetch.mockRejectedValue({ code: 'rest_not_found', message: 'Not found', data: { status: 404 } });
    await expect(restClient.delete('importers/missing')).rejects.toEqual({
      code: 'rest_not_found',
      message: 'Not found',
      status: 404,
    });
  });

  it('falls back to generic error shape on opaque failures', async () => {
    apiFetch.mockRejectedValue(new TypeError('network down'));
    await expect(restClient.get('importers')).rejects.toEqual({
      code: 'network_error',
      message: 'network down',
      status: 0,
    });
  });
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- restClient 2>&1 | tail -15`
Expected: `Cannot find module '../shared/restClient.js'`.

- [ ] **Step 3: Implement `restClient.js`**

`assets/admin/js/shared/restClient.js`:

```js
import apiFetch from '@wordpress/api-fetch';

let initialized = false;

function initialize() {
  if (initialized) {
    return;
  }
  const config = window.fluxImporterMain || {};
  if (config.restNonce) {
    apiFetch.use(apiFetch.createNonceMiddleware(config.restNonce));
  }
  if (config.restUrl) {
    // restUrl already includes the plugin namespace; trim it down to the wp-json root
    // so per-call paths (which include the namespace) resolve correctly.
    const root = config.restUrl.replace(/wp\/v2\/fluximporter\/$/, '');
    apiFetch.use(apiFetch.createRootURLMiddleware(root));
  }
  initialized = true;
}

function normalizeError(error) {
  if (error && typeof error === 'object' && error.code) {
    return {
      code: String(error.code),
      message: String(error.message || 'Request failed'),
      status: Number(error.data?.status || 0),
    };
  }
  return {
    code: 'network_error',
    message: error && error.message ? String(error.message) : 'Network error',
    status: 0,
  };
}

async function request(path, method, body) {
  initialize();
  const options = { path: `/wp/v2/fluximporter/${path}`.replace(/\/{2,}/g, '/'), method };
  if (body !== undefined) {
    options.data = body;
  }
  try {
    return await apiFetch(options);
  } catch (error) {
    throw normalizeError(error);
  }
}

export const restClient = {
  get:    (path) => request(path, 'GET'),
  post:   (path, body) => request(path, 'POST', body),
  put:    (path, body) => request(path, 'PUT', body),
  delete: (path) => request(path, 'DELETE'),
};

export function __resetForTests() {
  initialized = false;
}
```

Update `assets/admin/js/shared/index.js` to re-export:

```js
export { restClient } from './restClient.js';
```

- [ ] **Step 4: Run to verify passes**

Run: `npm test -- restClient 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Lint**

Run: `npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add shared restClient wrapping @wordpress/api-fetch

Centralizes the nonce + root URL middleware setup, prepends the
/wp/v2/fluximporter/ namespace to every call, and normalizes failure
shapes to {code, message, status} so React components never have to
branch on apiFetch's native error variants.
```

```bash
git add assets/admin/js/shared/restClient.js assets/admin/js/shared/index.js assets/admin/js/__tests__/restClient.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `useImporters` hook — TDD

React hook that loads the importer list, exposes `{importers, isLoading, error, refetch, deleteImporter}`, and does optimistic delete with rollback on failure.

**Files:**
- Create: `assets/admin/js/shared/useImporters.js`
- Create: `assets/admin/js/__tests__/useImporters.test.js`
- Modify: `assets/admin/js/shared/index.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useImporters.test.js`:

```js
jest.mock('../shared/restClient.js', () => ({
  __esModule: true,
  restClient: {
    get: jest.fn(),
    delete: jest.fn(),
  },
}));

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useImporters } from '../shared/useImporters.js';

describe('useImporters', () => {
  beforeEach(() => {
    restClient.get.mockReset();
    restClient.delete.mockReset();
  });

  it('loads importers on mount', async () => {
    restClient.get.mockResolvedValue([{ id: 'a', name: 'A' }]);
    const { result } = renderHook(() => useImporters());

    expect(result.current.isLoading).toBe(true);
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.importers).toEqual([{ id: 'a', name: 'A' }]);
    expect(result.current.error).toBeNull();
  });

  it('exposes error and empty list when load fails', async () => {
    restClient.get.mockRejectedValue({ code: 'fail', message: 'nope', status: 500 });
    const { result } = renderHook(() => useImporters());

    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.importers).toEqual([]);
    expect(result.current.error).toEqual({ code: 'fail', message: 'nope', status: 500 });
  });

  it('optimistically removes on delete and confirms on success', async () => {
    restClient.get.mockResolvedValue([{ id: 'a' }, { id: 'b' }]);
    restClient.delete.mockResolvedValue({ deleted: true });
    const { result } = renderHook(() => useImporters());

    await waitFor(() => expect(result.current.importers.length).toBe(2));

    await act(async () => {
      await result.current.deleteImporter('a');
    });

    expect(result.current.importers).toEqual([{ id: 'b' }]);
    expect(restClient.delete).toHaveBeenCalledWith('importers/a');
  });

  it('rolls back on delete failure', async () => {
    restClient.get.mockResolvedValue([{ id: 'a' }, { id: 'b' }]);
    restClient.delete.mockRejectedValue({ code: 'fail', message: 'no', status: 500 });
    const { result } = renderHook(() => useImporters());

    await waitFor(() => expect(result.current.importers.length).toBe(2));

    await act(async () => {
      try {
        await result.current.deleteImporter('a');
      } catch (e) {
        // expected
      }
    });

    expect(result.current.importers).toEqual([{ id: 'a' }, { id: 'b' }]);
  });

  it('refetch re-runs the GET', async () => {
    restClient.get.mockResolvedValue([{ id: 'a' }]);
    const { result } = renderHook(() => useImporters());
    await waitFor(() => expect(result.current.isLoading).toBe(false));

    restClient.get.mockResolvedValue([{ id: 'a' }, { id: 'c' }]);
    await act(async () => {
      await result.current.refetch();
    });
    expect(result.current.importers).toEqual([{ id: 'a' }, { id: 'c' }]);
  });
});
```

Note: this is the first task that needs runtime test dependencies. Add BOTH to `package.json` `devDependencies` and re-run `npm install`:

- `"@testing-library/react": "^14.0.0"` — `renderHook` / `act` / `waitFor` live here in v14+ (the older `@testing-library/react-hooks` is unmaintained).
- `"@wordpress/element": "^5.0.0"` — `useImporters` imports `useCallback/useEffect/useState` from this package. At build time `DependencyExtractionWebpackPlugin` externalizes it to `wp.element` (it lands in `build/shared.asset.php` as `wp-element`), but Jest needs a local copy to resolve the import. devDep, not dep — production never bundles it.

The wp-scripts Jest preset already includes jsdom.

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- useImporters 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `useImporters`**

`assets/admin/js/shared/useImporters.js`:

```js
import { useCallback, useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useImporters() {
  const [importers, setImporters] = useState([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState(null);

  const refetch = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      const data = await restClient.get('importers');
      setImporters(Array.isArray(data) ? data : []);
    } catch (err) {
      setError(err);
      setImporters([]);
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    refetch();
  }, [refetch]);

  const deleteImporter = useCallback(async (id) => {
    const previous = importers;
    setImporters(importers.filter((row) => row.id !== id));
    try {
      await restClient.delete(`importers/${id}`);
    } catch (err) {
      setImporters(previous);
      throw err;
    }
  }, [importers]);

  return { importers, isLoading, error, refetch, deleteImporter };
}
```

Append to `assets/admin/js/shared/index.js`:

```js
export { useImporters } from './useImporters.js';
```

- [ ] **Step 4: Run to verify passes**

Run: `npm test -- useImporters 2>&1 | tail -10`
Expected: `Tests: 5 passed`.

- [ ] **Step 5: Lint**

Run: `npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add useImporters hook with optimistic delete

useImporters loads /importers on mount, exposes refetch, and removes
rows from local state before the DELETE round-trips so the UI feels
instant. Failures restore the previous state and re-throw so callers
can surface a snackbar.
```

```bash
git add assets/admin/js/shared/useImporters.js assets/admin/js/shared/index.js assets/admin/js/__tests__/useImporters.test.js package.json package-lock.json
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: `formatters.js` — TDD

Pretty labels for `entity_type` / `source_type` and a status → Tailwind class map per §14 UI rules.

**Files:**
- Create: `assets/admin/js/shared/formatters.js`
- Create: `assets/admin/js/__tests__/formatters.test.js`
- Modify: `assets/admin/js/shared/index.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/formatters.test.js`:

```js
import { formatEntityType, formatSourceType, getStatusChipClasses } from '../shared/formatters.js';

describe('formatters', () => {
  describe('formatEntityType', () => {
    it.each([
      ['post', 'Post'],
      ['user', 'User'],
      ['term', 'Term'],
      ['something-else', 'something-else'],
    ])('formats %s as %s', (input, expected) => {
      expect(formatEntityType(input)).toBe(expected);
    });
  });

  describe('formatSourceType', () => {
    it.each([
      ['api', 'API'],
      ['file', 'File'],
      ['xml', 'XML'],
      ['csv', 'CSV'],
    ])('formats %s as %s', (input, expected) => {
      expect(formatSourceType(input)).toBe(expected);
    });
  });

  describe('getStatusChipClasses', () => {
    it.each([
      ['draft', 'bg-yellow-50 text-yellow-600'],
      ['published', 'bg-green-50 text-green-600'],
      ['archived', 'bg-blue-50 text-blue-600'],
      ['error', 'bg-red-50 text-red-600'],
      ['unknown', 'bg-gray-50 text-gray-600'],
    ])('maps %s to the right palette', (status, expected) => {
      expect(getStatusChipClasses(status)).toBe(expected);
    });
  });
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- formatters 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `formatters.js`**

Add `"@wordpress/i18n": "^5.0.0"` to `package.json` `devDependencies` (same pattern as Task 8's `@wordpress/element`) and re-run `nvm use 20 && npm install 2>&1 | tail -5`. `DependencyExtractionWebpackPlugin` externalizes `@wordpress/i18n` to `wp.i18n` at build time, but Jest needs a local copy to resolve the import.

`assets/admin/js/shared/formatters.js`:

```js
import { __ } from '@wordpress/i18n';

const ENTITY_LABELS = {
  post: () => __('Post', 'flux-importer'),
  user: () => __('User', 'flux-importer'),
  term: () => __('Term', 'flux-importer'),
};

const SOURCE_LABELS = {
  api:  () => __('API', 'flux-importer'),
  file: () => __('File', 'flux-importer'),
  xml:  () => __('XML', 'flux-importer'),
  csv:  () => __('CSV', 'flux-importer'),
};

const STATUS_CLASSES = {
  draft:     'bg-yellow-50 text-yellow-600',
  published: 'bg-green-50 text-green-600',
  archived:  'bg-blue-50 text-blue-600',
  error:     'bg-red-50 text-red-600',
};

export function formatEntityType(type) {
  const label = ENTITY_LABELS[type];
  return label ? label() : type;
}

export function formatSourceType(type) {
  const label = SOURCE_LABELS[type];
  return label ? label() : type;
}

export function getStatusChipClasses(status) {
  return STATUS_CLASSES[status] || 'bg-gray-50 text-gray-600';
}
```

Append to `assets/admin/js/shared/index.js`:

```js
export { formatEntityType, formatSourceType, getStatusChipClasses } from './formatters.js';
```

- [ ] **Step 4: Run to verify passes**

Run: `npm test -- formatters 2>&1 | tail -10`
Expected: all 13 cases pass.

- [ ] **Step 5: Lint**

Run: `npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add formatters for entity/source labels and status chips

Pretty labels for post/user/term and api/file/xml/csv, plus a status
status-class map that lines up with the §14 UI rules (green/red/yellow/
blue 50/600 pairs). Unknown values pass through unchanged so the UI
doesn't blank when a future entity type lands.
```

```bash
git add assets/admin/js/shared/formatters.js assets/admin/js/shared/index.js assets/admin/js/__tests__/formatters.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: `MainPage` shell + entry — TDD

Mount point: `main/index.js` finds `#flux-importer-main` and renders `<MainPage />` inside `<div class="flux-importer-app">`. `MainPage.jsx` composes the header + list + notices area but the inner pieces are still stubs at this point — they fill in via Tasks 11–13.

**Files:**
- Modify: `assets/admin/js/main/index.js`
- Create: `assets/admin/js/main/MainPage.jsx`
- Create: `assets/admin/js/__tests__/MainPage.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/MainPage.test.jsx`:

```js
jest.mock('../shared/useImporters.js', () => ({
  __esModule: true,
  useImporters: jest.fn(),
}));

import { render, screen } from '@testing-library/react';
import { useImporters } from '../shared/useImporters.js';
import { MainPage } from '../main/MainPage.jsx';

describe('MainPage', () => {
  it('shows a loading state', () => {
    useImporters.mockReturnValue({ importers: [], isLoading: true, error: null, deleteImporter: jest.fn() });
    render(<MainPage />);
    expect(screen.getByText(/loading/i)).toBeInTheDocument();
  });

  it('shows an error state with the message', () => {
    useImporters.mockReturnValue({
      importers: [],
      isLoading: false,
      error: { code: 'fail', message: 'boom', status: 500 },
      deleteImporter: jest.fn(),
    });
    render(<MainPage />);
    expect(screen.getByText(/boom/i)).toBeInTheDocument();
  });

  it('shows the empty state with zero importers', () => {
    useImporters.mockReturnValue({ importers: [], isLoading: false, error: null, deleteImporter: jest.fn() });
    render(<MainPage />);
    expect(screen.getByText(/no importers/i)).toBeInTheDocument();
  });

  it('shows the page header on every state', () => {
    useImporters.mockReturnValue({ importers: [], isLoading: true, error: null, deleteImporter: jest.fn() });
    render(<MainPage />);
    expect(screen.getByRole('heading', { level: 1, name: /flux importer/i })).toBeInTheDocument();
  });
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- MainPage 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `MainPage` (with inline placeholder children for now)**

`assets/admin/js/main/MainPage.jsx`:

```jsx
import { useImporters } from '../shared/useImporters.js';
import { PageHeader } from './components/PageHeader.jsx';
import { ImporterList } from './components/ImporterList.jsx';

export function MainPage() {
  const { importers, isLoading, error, deleteImporter, refetch } = useImporters();

  return (
    <div className="p-6">
      <PageHeader />
      <ImporterList
        importers={importers}
        isLoading={isLoading}
        error={error}
        onDelete={deleteImporter}
        onRetry={refetch}
      />
    </div>
  );
}
```

`assets/admin/js/main/components/PageHeader.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function PageHeader() {
  return (
    <header className="mb-6 flex items-center justify-between">
      <h1 className="text-2xl font-semibold">{__('Flux Importer', 'flux-importer')}</h1>
      <a
        href="admin.php?page=flux-importer-create"
        className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
      >
        {__('Create new importer', 'flux-importer')}
      </a>
    </header>
  );
}
```

`assets/admin/js/main/components/ImporterList.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';

// eslint-disable-next-line no-unused-vars
export function ImporterList({ importers, isLoading, error, onDelete, onRetry }) {
  // `onDelete` is plumbed through here but not consumed until Task 12 wires it
  // into the populated branch. The eslint-disable above keeps lint:js silent
  // for this transient state.

  if (isLoading) {
    return <p>{__('Loading importers…', 'flux-importer')}</p>;
  }
  if (error) {
    return (
      <div role="alert" className="rounded border border-red-200 bg-red-50 p-4 text-red-700">
        {/* translators: %s: error message returned by the REST API. */}
        <p>{sprintf(__('Could not load importers: %s', 'flux-importer'), error.message)}</p>
        <button type="button" onClick={onRetry} className="mt-2 underline">
          {__('Retry', 'flux-importer')}
        </button>
      </div>
    );
  }
  if (importers.length === 0) {
    return <p>{__('No importers yet — create your first one.', 'flux-importer')}</p>;
  }
  return (
    <ul>
      {importers.map((importer) => (
        <li key={importer.id}>{importer.name}</li>
      ))}
    </ul>
  );
}
```

Update `assets/admin/js/main/index.js` (note: `'../../css/main.css'`, two levels up — `assets/admin/js/main/index.js` → `assets/admin/css/main.css`):

```js
import { createRoot } from '@wordpress/element';
import { MainPage } from './MainPage.jsx';
import '../../css/main.css';

const root = document.getElementById('flux-importer-main');
if (root) {
  createRoot(root).render(<MainPage />);
}
```

(Tailwind CSS is referenced via the CSS imports, not the JS, but `@wordpress/scripts` bundles CSS imported from a JS entry into `build/<name>.css`. The `import '../../css/main.css'` line ensures `build/main.css` gets produced.)

**Also (one-time test infrastructure):** the four `MainPage.test.jsx` assertions use `.toBeInTheDocument()` which lives in `@testing-library/jest-dom`. wp-scripts' Jest preset doesn't include it by default, so add it now:

1. Install: add `"@testing-library/jest-dom": "^6.9.0"` to `package.json` `devDependencies` and re-run `nvm use 20 && npm install 2>&1 | tail -5`.
2. Create `jest.config.js` at repo root:

```js
const path = require( 'path' );
const wpPreset = require( '@wordpress/jest-preset-default/jest-preset.js' );

module.exports = {
    ...wpPreset,
    setupFilesAfterEnv: [
        ...( wpPreset.setupFilesAfterEnv || [] ),
        '<rootDir>/jest.setup.js',
    ],
    transform: {
        '\\.[jt]sx?$': path.join(
            path.dirname( require.resolve( '@wordpress/scripts/package.json' ) ),
            'config',
            'babel-transform.js'
        ),
    },
};
```

3. Create `jest.setup.js` at repo root:

```js
require( '@testing-library/jest-dom' );
```

The `transform` block preserves wp-scripts' babel transform so `.jsx` files still compile under Jest. Without this config, the wp-scripts default doesn't load the setup file and `.toBeInTheDocument()` throws `TypeError: not a function`.

- [ ] **Step 4: Run to verify the four assertions pass**

Run: `npm test -- MainPage 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

Also rerun the full Jest suite to confirm prior tests still pass:
Run: `npm test 2>&1 | tail -10` → all green.

- [ ] **Step 5: Lint + build**

Run: `npm run lint:js 2>&1 | tail -5` → silent.
Run: `npm run build 2>&1 | tail -10` → `build/main.{js,css,asset.php}` present, no errors.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add MainPage shell, PageHeader, ImporterList branches

MainPage composes the header above a loading / error / empty / list
view, all driven by the useImporters hook. The main bundle now imports
Tailwind so build/main.css is emitted. Components for the populated
list state and the delete dialog land in the next two tasks.
```

```bash
git add assets/admin/js/main/index.js assets/admin/js/main/MainPage.jsx assets/admin/js/main/components/PageHeader.jsx assets/admin/js/main/components/ImporterList.jsx assets/admin/js/__tests__/MainPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: `EmptyState` + integration into `ImporterList` — TDD

Replace the inline "No importers yet" `<p>` with a dedicated `<EmptyState />` component with a CTA button.

**Files:**
- Create: `assets/admin/js/main/components/EmptyState.jsx`
- Modify: `assets/admin/js/main/components/ImporterList.jsx`
- Create: `assets/admin/js/__tests__/EmptyState.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/EmptyState.test.jsx`:

```js
import { render, screen } from '@testing-library/react';
import { EmptyState } from '../main/components/EmptyState.jsx';

describe('EmptyState', () => {
  it('renders a headline and a create CTA pointing at the wizard slug', () => {
    render(<EmptyState />);
    expect(screen.getByRole('heading', { name: /no importers yet/i })).toBeInTheDocument();
    const cta = screen.getByRole('link', { name: /create your first importer/i });
    expect(cta).toHaveAttribute('href', 'admin.php?page=flux-importer-create');
  });
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- EmptyState 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `EmptyState`**

`assets/admin/js/main/components/EmptyState.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function EmptyState() {
  return (
    <section className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
      <h2 className="mb-2 text-lg font-semibold">{__('No importers yet', 'flux-importer')}</h2>
      <p className="mb-4 text-gray-600">
        {__('Set up your first importer to bring data from APIs or files into WordPress.', 'flux-importer')}
      </p>
      <a
        href="admin.php?page=flux-importer-create"
        className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
      >
        {__('Create your first importer', 'flux-importer')}
      </a>
    </section>
  );
}
```

Update `assets/admin/js/main/components/ImporterList.jsx` — replace the `importers.length === 0` branch:

```jsx
import { __, sprintf } from '@wordpress/i18n';
import { EmptyState } from './EmptyState.jsx';

export function ImporterList({ importers, isLoading, error, onDelete, onRetry }) {
  if (isLoading) {
    return <p>{__('Loading importers…', 'flux-importer')}</p>;
  }
  if (error) {
    return (
      <div role="alert" className="rounded border border-red-200 bg-red-50 p-4 text-red-700">
        <p>{sprintf(__('Could not load importers: %s', 'flux-importer'), error.message)}</p>
        <button type="button" onClick={onRetry} className="mt-2 underline">
          {__('Retry', 'flux-importer')}
        </button>
      </div>
    );
  }
  if (importers.length === 0) {
    return <EmptyState />;
  }
  return (
    <ul>
      {importers.map((importer) => (
        <li key={importer.id}>{importer.name}</li>
      ))}
    </ul>
  );
}
```

- [ ] **Step 4: Run to verify the new test passes**

Run: `npm test -- EmptyState 2>&1 | tail -10`
Expected: `Tests: 1 passed`.

Re-run the full suite to confirm the MainPage empty assertion still passes (it looked for the regex `/no importers/i`, which still matches "No importers yet"):
Run: `npm test 2>&1 | tail -10` → all green.

- [ ] **Step 5: Lint**

Run: `npm run lint:js 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add EmptyState with a create-importer CTA

ImporterList now renders the EmptyState card in place of the plain
"no importers" paragraph when the list is empty. CTA links to the
wizard slug (flux-importer-create) which 404s until that slice lands.
```

```bash
git add assets/admin/js/main/components/EmptyState.jsx assets/admin/js/main/components/ImporterList.jsx assets/admin/js/__tests__/EmptyState.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 12: `ImporterTable` + `ImporterRow` — TDD

Render the populated list state as a real table with name + chips + action buttons.

**Files:**
- Create: `assets/admin/js/main/components/ImporterTable.jsx`
- Create: `assets/admin/js/main/components/ImporterRow.jsx`
- Modify: `assets/admin/js/main/components/ImporterList.jsx`
- Create: `assets/admin/js/__tests__/ImporterRow.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/ImporterRow.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { ImporterRow } from '../main/components/ImporterRow.jsx';

const SAMPLE = {
  id: 'imp-1',
  name: 'Products',
  description: 'Pulls products from the legacy API',
  source_type: 'api',
  entity_type: 'post',
  status: 'published',
};

// React's validateDOMNesting warns when a <tr> mounts outside a <table>, and
// @wordpress/jest-console upgrades that warning to a test failure. Wrap each
// row render in <table><tbody> so jsdom is happy.
function renderRow(ui) {
  return render(<table><tbody>{ui}</tbody></table>);
}

describe('ImporterRow', () => {
  it('renders the name and description', () => {
    renderRow(<ImporterRow importer={SAMPLE} onDelete={jest.fn()} />);
    expect(screen.getByText('Products')).toBeInTheDocument();
    expect(screen.getByText(/legacy api/i)).toBeInTheDocument();
  });

  it('renders source / entity / status chips with formatted labels', () => {
    renderRow(<ImporterRow importer={SAMPLE} onDelete={jest.fn()} />);
    expect(screen.getByText('API')).toBeInTheDocument();
    expect(screen.getByText('Post')).toBeInTheDocument();
    expect(screen.getByText(/published/i)).toBeInTheDocument();
  });

  it('renders Run and Edit links targeting the respective stub slugs', () => {
    renderRow(<ImporterRow importer={SAMPLE} onDelete={jest.fn()} />);
    expect(screen.getByRole('link', { name: /run/i })).toHaveAttribute('href', 'admin.php?page=flux-importer-run&importer_id=imp-1');
    expect(screen.getByRole('link', { name: /edit/i })).toHaveAttribute('href', 'admin.php?page=flux-importer-edit&importer_id=imp-1');
  });

  it('invokes onDelete with the full importer record when Delete is clicked', () => {
    const onDelete = jest.fn();
    renderRow(<ImporterRow importer={SAMPLE} onDelete={onDelete} />);
    fireEvent.click(screen.getByRole('button', { name: /delete/i }));
    expect(onDelete).toHaveBeenCalledWith(SAMPLE);
  });
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- ImporterRow 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `ImporterRow` and `ImporterTable`**

`assets/admin/js/main/components/ImporterRow.jsx`:

```jsx
import { __ } from '@wordpress/i18n';
import { formatEntityType, formatSourceType, getStatusChipClasses } from '../../shared/formatters.js';

export function ImporterRow({ importer, onDelete }) {
  const runHref  = `admin.php?page=flux-importer-run&importer_id=${encodeURIComponent(importer.id)}`;
  const editHref = `admin.php?page=flux-importer-edit&importer_id=${encodeURIComponent(importer.id)}`;

  return (
    <tr className="border-b border-gray-200">
      <td className="px-4 py-3">
        <div className="font-medium text-gray-900">{importer.name}</div>
        {importer.description && (
          <div className="text-sm text-gray-500">{importer.description}</div>
        )}
      </td>
      <td className="px-4 py-3"><Chip>{formatSourceType(importer.source_type)}</Chip></td>
      <td className="px-4 py-3"><Chip>{formatEntityType(importer.entity_type)}</Chip></td>
      <td className="px-4 py-3">
        <span className={`inline-flex rounded px-2 py-1 text-xs font-medium ${getStatusChipClasses(importer.status)}`}>
          {importer.status}
        </span>
      </td>
      <td className="px-4 py-3 text-right">
        <a href={runHref}  className="mr-3 text-blue-600 hover:underline">{__('Run', 'flux-importer')}</a>
        <a href={editHref} className="mr-3 text-blue-600 hover:underline">{__('Edit', 'flux-importer')}</a>
        <button type="button" onClick={() => onDelete(importer)} className="text-red-600 hover:underline">
          {__('Delete', 'flux-importer')}
        </button>
      </td>
    </tr>
  );
}

function Chip({ children }) {
  return (
    <span className="inline-flex rounded bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700">
      {children}
    </span>
  );
}
```

`assets/admin/js/main/components/ImporterTable.jsx`:

```jsx
import { __ } from '@wordpress/i18n';
import { ImporterRow } from './ImporterRow.jsx';

export function ImporterTable({ importers, onDelete }) {
  return (
    <table className="min-w-full border-collapse rounded-lg bg-white shadow-sm">
      <thead className="border-b border-gray-200 text-left text-sm text-gray-600">
        <tr>
          <th className="px-4 py-3 font-medium">{__('Name', 'flux-importer')}</th>
          <th className="px-4 py-3 font-medium">{__('Source', 'flux-importer')}</th>
          <th className="px-4 py-3 font-medium">{__('Destination', 'flux-importer')}</th>
          <th className="px-4 py-3 font-medium">{__('Status', 'flux-importer')}</th>
          <th className="px-4 py-3 font-medium text-right">{__('Actions', 'flux-importer')}</th>
        </tr>
      </thead>
      <tbody>
        {importers.map((importer) => (
          <ImporterRow key={importer.id} importer={importer} onDelete={onDelete} />
        ))}
      </tbody>
    </table>
  );
}
```

Update the populated branch of `assets/admin/js/main/components/ImporterList.jsx`:

```jsx
import { __, sprintf } from '@wordpress/i18n';
import { EmptyState } from './EmptyState.jsx';
import { ImporterTable } from './ImporterTable.jsx';

export function ImporterList({ importers, isLoading, error, onDelete, onRetry }) {
  if (isLoading) {
    return <p>{__('Loading importers…', 'flux-importer')}</p>;
  }
  if (error) {
    return (
      <div role="alert" className="rounded border border-red-200 bg-red-50 p-4 text-red-700">
        <p>{sprintf(__('Could not load importers: %s', 'flux-importer'), error.message)}</p>
        <button type="button" onClick={onRetry} className="mt-2 underline">
          {__('Retry', 'flux-importer')}
        </button>
      </div>
    );
  }
  if (importers.length === 0) {
    return <EmptyState />;
  }
  return <ImporterTable importers={importers} onDelete={onDelete} />;
}
```

- [ ] **Step 4: Run to verify the four ImporterRow tests pass**

Run: `npm test -- ImporterRow 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

Run the full suite:
Run: `npm test 2>&1 | tail -10` → all green.

- [ ] **Step 5: Lint + build**

Run: `npm run lint:js 2>&1 | tail -5` → silent.
Run: `npm run build 2>&1 | tail -10` → emits all artifacts.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add ImporterTable + ImporterRow with action buttons

The populated branch of ImporterList now renders a table with name,
source/entity/status chips, Run and Edit stub links, and a Delete
button that hands the full importer record to the parent onDelete
callback for the confirmation dialog (added in the next task).
```

```bash
git add assets/admin/js/main/components/ImporterTable.jsx assets/admin/js/main/components/ImporterRow.jsx assets/admin/js/main/components/ImporterList.jsx assets/admin/js/__tests__/ImporterRow.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 13: `DeleteConfirmDialog` + snackbars wired into `MainPage` — TDD

Delete clicks now open a modal that requires typing the importer name; on confirm, `deleteImporter` runs and a `@wordpress/notices` snackbar fires.

**Files:**
- Create: `assets/admin/js/main/components/DeleteConfirmDialog.jsx`
- Modify: `assets/admin/js/main/MainPage.jsx`
- Create: `assets/admin/js/__tests__/DeleteConfirmDialog.test.jsx`
- Modify: `assets/admin/js/__tests__/MainPage.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/DeleteConfirmDialog.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { DeleteConfirmDialog } from '../main/components/DeleteConfirmDialog.jsx';

const TARGET = { id: 'imp-1', name: 'Products' };

describe('DeleteConfirmDialog', () => {
  it('renders nothing when target is null', () => {
    const { container } = render(<DeleteConfirmDialog target={null} onConfirm={jest.fn()} onCancel={jest.fn()} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('disables Confirm until the name matches', () => {
    render(<DeleteConfirmDialog target={TARGET} onConfirm={jest.fn()} onCancel={jest.fn()} />);
    const confirm = screen.getByRole('button', { name: /^delete$/i });
    expect(confirm).toBeDisabled();

    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Products' } });
    expect(confirm).toBeEnabled();
  });

  it('calls onConfirm when the name matches and Confirm is clicked', () => {
    const onConfirm = jest.fn();
    render(<DeleteConfirmDialog target={TARGET} onConfirm={onConfirm} onCancel={jest.fn()} />);
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Products' } });
    fireEvent.click(screen.getByRole('button', { name: /^delete$/i }));
    expect(onConfirm).toHaveBeenCalledWith(TARGET);
  });

  it('calls onCancel when Cancel is clicked', () => {
    const onCancel = jest.fn();
    render(<DeleteConfirmDialog target={TARGET} onConfirm={jest.fn()} onCancel={onCancel} />);
    fireEvent.click(screen.getByRole('button', { name: /cancel/i }));
    expect(onCancel).toHaveBeenCalled();
  });
});
```

First, extend the top-of-file imports of `MainPage.test.jsx` to include `fireEvent` and `within` (you'll need `within` to scope the second Delete-button query to the dialog, since the row's Delete button is also visible at that point):

```js
import { render, screen, fireEvent, within } from '@testing-library/react';
```

Then append to `assets/admin/js/__tests__/MainPage.test.jsx` (inside the existing `describe('MainPage', ...)` block):

```js
it('opens the delete dialog when a row Delete button is clicked, and calls deleteImporter on confirm', async () => {
  const deleteImporter = jest.fn().mockResolvedValue(undefined);
  useImporters.mockReturnValue({
    importers: [{ id: 'imp-1', name: 'Products', source_type: 'api', entity_type: 'post', status: 'published' }],
    isLoading: false,
    error: null,
    deleteImporter,
    refetch: jest.fn(),
  });

  render(<MainPage />);

  // Open the dialog via the row's Delete button.
  fireEvent.click(screen.getByRole('button', { name: /delete/i }));

  // Scope the textbox + Confirm-button queries to the dialog: the row's
  // Delete button is still in the tree and would otherwise match the same
  // /^delete$/i regex, producing an ambiguous-match error.
  const dialog = screen.getByRole('dialog');
  fireEvent.change(within(dialog).getByRole('textbox'), { target: { value: 'Products' } });
  fireEvent.click(within(dialog).getByRole('button', { name: /^delete$/i }));

  expect(deleteImporter).toHaveBeenCalledWith('imp-1');
});
```

- [ ] **Step 2: Run to verify failure**

Run: `npm test -- DeleteConfirmDialog 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `DeleteConfirmDialog`**

`assets/admin/js/main/components/DeleteConfirmDialog.jsx`:

```jsx
import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

export function DeleteConfirmDialog({ target, onConfirm, onCancel }) {
  const [typed, setTyped] = useState('');

  useEffect(() => {
    setTyped('');
  }, [target]);

  if (! target) {
    return null;
  }

  const matches = typed === target.name;

  return (
    <div role="dialog" aria-modal="true" className="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
      <div className="w-full max-w-md rounded-lg bg-white p-6 shadow-xl">
        <h2 className="text-lg font-semibold">{__('Delete importer', 'flux-importer')}</h2>
        <p className="mt-2 text-sm text-gray-600">
          {sprintf(
            __('Type the importer name (%s) to confirm. This cannot be undone.', 'flux-importer'),
            target.name,
          )}
        </p>
        <input
          type="text"
          aria-label={__('Importer name confirmation', 'flux-importer')}
          value={typed}
          onChange={(e) => setTyped(e.target.value)}
          className="mt-3 w-full rounded border border-gray-300 px-3 py-2"
        />
        <div className="mt-4 flex justify-end gap-2">
          <button type="button" onClick={onCancel} className="rounded border border-gray-300 px-4 py-2">
            {__('Cancel', 'flux-importer')}
          </button>
          <button
            type="button"
            disabled={! matches}
            onClick={() => onConfirm(target)}
            className="rounded bg-red-600 px-4 py-2 text-white disabled:opacity-50"
          >
            {__('Delete', 'flux-importer')}
          </button>
        </div>
      </div>
    </div>
  );
}
```

Update `assets/admin/js/main/MainPage.jsx` to manage the dialog state and wire `@wordpress/notices`:

```jsx
import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { __, sprintf } from '@wordpress/i18n';
import { useImporters } from '../shared/useImporters.js';
import { PageHeader } from './components/PageHeader.jsx';
import { ImporterList } from './components/ImporterList.jsx';
import { DeleteConfirmDialog } from './components/DeleteConfirmDialog.jsx';

export function MainPage() {
  const { importers, isLoading, error, deleteImporter, refetch } = useImporters();
  const [deleteTarget, setDeleteTarget] = useState(null);
  const { createSuccessNotice, createErrorNotice } = useDispatch(noticesStore);

  const handleConfirm = async (target) => {
    setDeleteTarget(null);
    try {
      await deleteImporter(target.id);
      createSuccessNotice(
        sprintf(__('Deleted "%s".', 'flux-importer'), target.name),
        { type: 'snackbar' },
      );
    } catch (err) {
      createErrorNotice(
        sprintf(__('Could not delete "%s": %s', 'flux-importer'), target.name, err.message),
        { type: 'snackbar' },
      );
    }
  };

  return (
    <div className="p-6">
      <PageHeader />
      <ImporterList
        importers={importers}
        isLoading={isLoading}
        error={error}
        onDelete={setDeleteTarget}
        onRetry={refetch}
      />
      <DeleteConfirmDialog
        target={deleteTarget}
        onConfirm={handleConfirm}
        onCancel={() => setDeleteTarget(null)}
      />
    </div>
  );
}
```

The `useDispatch` import requires `@wordpress/data` to be on the asset.php dep list — webpack picks it up automatically because we imported it. Add both packages to `package.json` `devDependencies` (same pattern as Task 8/9's `@wordpress/element`/`@wordpress/i18n`) so Jest can resolve the mocked specifiers without relying on transitive resolution:

```
"@wordpress/data": "^9.28.0",
"@wordpress/notices": "^4.26.0"
```

Then run `nvm use 20 && npm install 2>&1 | tail -5`. At build time `DependencyExtractionWebpackPlugin` externalizes both packages to `wp.data` and `wp.notices`; the devDep status keeps the production bundle slim.

The MainPage test file should also mock `@wordpress/data` and `@wordpress/notices` to keep the test isolated. Update the top of `assets/admin/js/__tests__/MainPage.test.jsx`:

```js
jest.mock('@wordpress/data', () => ({
  __esModule: true,
  useDispatch: () => ({ createSuccessNotice: jest.fn(), createErrorNotice: jest.fn() }),
}));
jest.mock('@wordpress/notices', () => ({ __esModule: true, store: 'notices' }));
jest.mock('../shared/useImporters.js', () => ({ __esModule: true, useImporters: jest.fn() }));
```

- [ ] **Step 4: Run to verify all dialog + MainPage tests pass**

Run: `npm test 2>&1 | tail -10`
Expected: all green.

- [ ] **Step 5: Lint + build**

Run: `npm run lint:js 2>&1 | tail -5` → silent.
Run: `npm run build 2>&1 | tail -15` → emits all artifacts.
Run: `npm run lint:css 2>&1 | tail -5` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-f): add DeleteConfirmDialog and wire snackbar notifications

Delete clicks on a row open a modal that requires typing the importer
name to confirm. On confirm, deleteImporter runs and a snackbar fires
via @wordpress/notices (success or failure). The hook's optimistic
rollback covers the failure path; the snackbar surfaces the error to
the user.
```

```bash
git add assets/admin/js/main/components/DeleteConfirmDialog.jsx assets/admin/js/main/MainPage.jsx assets/admin/js/__tests__/DeleteConfirmDialog.test.jsx assets/admin/js/__tests__/MainPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 14: Final gate + PR

- [ ] **Step 1: Run the full PHP suite**

Run: `composer test 2>&1 | tail -5`
Expected: green — slice E was at 388 tests; Slice F adds ~9–12 PHP unit tests (PluginTest +2, MenuRegistrarTest +2, MainPageControllerTest +2, AssetEnqueuerTest +4, wpStubsAdminTest +5). Anticipate ~403–404.

- [ ] **Step 2: Run PHPStan + PHPCS**

Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 3: Run the full JS suite**

Run: `npm test 2>&1 | tail -10` → all green (~30+ assertions across restClient, useImporters, formatters, MainPage, EmptyState, ImporterRow, DeleteConfirmDialog).

- [ ] **Step 4: Run JS lints**

Run: `npm run lint:js 2>&1 | tail -5` → silent.
Run: `npm run lint:css 2>&1 | tail -5` → silent.

- [ ] **Step 5: Run the production build**

Run: `npm run build 2>&1 | tail -15`
Expected: `build/main.js`, `build/main.css`, `build/main.asset.php`, `build/shared.js`, `build/shared.css`, `build/shared.asset.php`. No errors.

Verify the asset files contain the expected dependencies:
Run: `cat build/main.asset.php`
Expected: array includes at least `wp-element`, `wp-i18n`, `wp-api-fetch`, `wp-data`, `wp-notices`.

- [ ] **Step 6: Spot-check that Tailwind utilities are present in the CSS**

Run: `grep -c "\.bg-blue-600" build/main.css || true`
Expected: `>= 1` (the create-button class is in PageHeader.jsx, EmptyState.jsx, etc.).

Run: `grep -c "\.flux-importer-app" build/main.css || true`
Expected: `>= 1` (every utility class is prefixed because `important: '.flux-importer-app'` is set, so Tailwind generates rules like `.flux-importer-app .bg-blue-600`).

- [ ] **Step 7: If any gate fails**

Fix inline, re-run only the failing gate, then re-run the suite that depends on it. Commit each fix as its own `fix(slice-f): <what>` commit. Never amend an earlier commit.

- [ ] **Step 8: Push branch and open PR**

```bash
git push -u origin slice-f-admin-foundation-mainpage
```

Write `/tmp/flux-pr-body.md`:

```markdown
## Summary

- Adds `src/Admin/` namespace with three small classes: `MenuRegistrar` (registers the single `flux-importer` top-level menu), `AssetEnqueuer` (loads compiled JS/CSS + localizes `fluxImporterMain` only on our screen), `MainPageController` (renders the React mount + no-JS fallback).
- Stands up the frontend toolchain: `package.json` + `@wordpress/scripts` ^27 + Tailwind v3 via PostCSS, scoped to `.flux-importer-app` so it can't bleed into wp-admin chrome. Multi-entry webpack (`main` + `shared`).
- Adds a shared layer (`restClient.js` wrapping `@wordpress/api-fetch`, `useImporters` hook with optimistic delete, `formatters.js` for labels + status colors).
- Ships MainPage as: PageHeader with "Create new" CTA, branching ImporterList (loading / error / empty / table), `EmptyState` card, `ImporterTable` + `ImporterRow` with chips + Run/Edit stub links + Delete button, `DeleteConfirmDialog` that requires re-typing the importer name, and `@wordpress/notices` snackbars on success and failure.
- Test stubs added: `add_menu_page`, `add_submenu_page`, `wp_enqueue_script`, `wp_enqueue_style`, `wp_register_script`, `wp_register_style`, `wp_localize_script`, `wp_set_script_translations`, `rest_url`, `wp_create_nonce`, `get_current_screen`.

## Test plan

- [x] `composer test` — ~403 PHP tests green
- [x] `composer phpstan` — level 8 clean
- [x] `composer style:check` — Itineris clean
- [x] `npm test` — Jest green (restClient, useImporters, formatters, MainPage, EmptyState, ImporterRow, DeleteConfirmDialog)
- [x] `npm run lint:js` — silent
- [x] `npm run lint:css` — silent
- [x] `npm run build` — emits both bundles + `*.asset.php` with the expected deps
- [x] Tailwind utilities present in compiled CSS, scoped to `.flux-importer-app`
- [x] No existing post-importer functionality regresses — Slice D integration tests pass unchanged
```

```bash
gh pr create --base main --title "Slice F: Admin Frontend Foundation + MainPage" --body-file /tmp/flux-pr-body.md
```

(Per global rule: the PR body has no "Generated with Claude Code" footer.)

---

## Summary

14 tasks. The slice stands up:

- 3 new PHP files (`src/Admin/MenuRegistrar.php`, `AssetEnqueuer.php`, `MainPageController.php`) + Plugin wiring
- 1 modified PHP file (`src/Plugin.php`) + 1 test-stub extension
- 4 new PHP test files (admin classes + wp-stub smoke) + 1 modified (PluginTest)
- The entire JavaScript toolchain (package.json, webpack/postcss/tailwind/eslint/stylelint configs)
- 3 shared JS modules (restClient, useImporters, formatters) + their Jest specs
- 7 React components (entry, MainPage, PageHeader, ImporterList, EmptyState, ImporterTable, ImporterRow, DeleteConfirmDialog) + 4 Jest spec files
- ~9–12 new PHP tests + ~25–30 new Jest assertions
- Suite progression: PHP 388 → ~400; Jest 0 → ~25

## Self-Review Notes

- **Spec coverage:** Every bullet in the spec's "New files" / "Modified" lists maps to at least one task. Build chain → Task 6. PHP classes → Tasks 2–4. Plugin wiring → Task 5. Shared JS → Tasks 7–9. MainPage shell → Task 10. EmptyState → Task 11. Table + row → Task 12. Delete dialog + snackbars → Task 13. Stubs → Task 1. Final gate + PR → Task 14.
- **Type consistency:** `ImporterRow`'s `onDelete(importer)` (full record) matches `MainPage`'s `setDeleteTarget` (which takes the full importer object). `DeleteConfirmDialog`'s `onConfirm(target)` calls `MainPage`'s `handleConfirm(target)` which then calls `deleteImporter(target.id)` (the hook takes the id). `restClient`'s normalized error shape `{code, message, status}` is the same shape `useImporters.error`, `MainPage`'s error handler, and `ImporterList`'s error branch all consume.
- **No placeholders:** Every step has either a complete code block or an exact shell command + expected output. No "TODO" / "TBD" / "implement later" entries.
- **Ordering rationale:** Test stubs land first (Task 1) so the admin PHP classes (Tasks 2–4) can be unit-tested via the `wp_test_calls` recorder. The PHP wiring (Task 5) lands after the classes but before the JS work so the PHP suite stays green throughout. The JS toolchain (Task 6) lands before any JS code so subsequent tasks can `npm test`. The shared layer (7–9) precedes the UI (10–13) so components have utilities to import. EmptyState (11) precedes ImporterTable (12) only for narrative clarity — they're independent of each other; either order works. DeleteConfirmDialog (13) lands last because it's the only component that touches every other piece (`MainPage` state + `useImporters` delete + `@wordpress/notices`).
- **Risks acknowledged:** Tailwind preflight collision mitigated by `important: '.flux-importer-app'` (Task 6). REST nonce expiry on long sessions is documented in the spec as a future-slice concern. The list payload size is acceptable for now. JSX file extension is consistent across all components.
