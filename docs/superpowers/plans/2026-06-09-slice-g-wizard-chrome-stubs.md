# Slice G — Wizard Chrome + 5 Step Stubs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stand up the `flux-importer-create` admin page with full wizard chrome — header (editable importer name + status chip + Save buttons), `StepIndicator` left rail, `StepNavigation` bottom bar, and 5 step components rendered as "Coming soon" placeholders — driven by a central `useCreateImport` hook. Save-as-Draft POSTs to `/importers` and redirects back to MainPage; Save-and-Run is a disabled button until later slices fill in the steps.

**Architecture:** New `src/Admin/CreateImportPageController.php` mirrors Slice F's `MainPageController`. `MenuRegistrar` is extended to accept both controllers and register the wizard as a visible submenu under `flux-importer`. `AssetEnqueuer` generalizes its single `SCREEN_ID` constant into a `SCREENS` map so a new screen → bundle-name lookup loads the right entry. Webpack picks up a third entry, `create-import`, producing `build/create-import.{js,css,asset.php}`. The React wizard lives under `assets/admin/js/create-import/` with `hooks/useCreateImport.js` as the single source of state.

**Tech Stack:** PHP 8.1+, `declare(strict_types=1)`, PHPUnit 10.5.63, PHPStan level 8, Itineris PHPCS. JS toolchain established in Slice F: `@wordpress/scripts` ^27, Tailwind v3, Jest with `@testing-library/react` ^14 + `@testing-library/jest-dom` ^6 + `@wordpress/{element,i18n,data,notices}` ^5/4 as devDeps for Jest resolution.

**Reference spec:** `docs/superpowers/specs/2026-06-09-slice-g-wizard-chrome-stubs-design.md`

**Prerequisite:** Slice F (PR #8) must merge to `main` before this plan can execute. This slice extends Slice F's `MenuRegistrar` and `AssetEnqueuer` classes and adds a third webpack entry to the toolchain Slice F established. If you start on `slice-g-wizard-chrome-stubs` while Slice F is still open, you will need to either rebase onto F or wait. Rebase is preferred — execute `git fetch origin && git rebase origin/main` after F merges, then run the gates again to confirm nothing drifted.

**Important global rules for every commit in this plan:**
- **Never** add `Co-Authored-By: Claude` or any AI-attribution trailer to commits.
- **Never** add a `Generated with Claude Code` footer to PR bodies.
- Use the Write tool to create `/tmp/flux-commit-msg.txt` for every commit message — HEREDOC corrupts commits with `cat -n` line-number prefixes in this environment. Then `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`.
- Always `nvm use 20` before any `npm` command (system Node 16 fails @wordpress/scripts engine constraint).

---

## File Structure

### Created — source tree

| Path | Responsibility |
|------|---------------|
| `src/Admin/CreateImportPageController.php` | `add_submenu_page` render callback for `flux-importer-create`; echoes the React mount + no-JS fallback |

### Created — PHP tests

| Path | Responsibility |
|------|---------------|
| `tests/Unit/Admin/CreateImportPageControllerTest.php` | Render output asserts mount div + `.flux-importer-app` wrapper + `<noscript>` fallback |

### Created — JS source

| Path | Responsibility |
|------|---------------|
| `assets/admin/css/create-import.css` | Tailwind input (same body as `main.css`/`shared.css`) |
| `assets/admin/js/create-import/index.js` | Entry — mounts `<CreateImportPage />` |
| `assets/admin/js/create-import/CreateImportPage.jsx` | Top-level wizard component |
| `assets/admin/js/create-import/hooks/useCreateImport.js` | Central wizard state hook |
| `assets/admin/js/create-import/components/PageHeader.jsx` | Editable name + status chip + Save-as-Draft + disabled Save-and-Run |
| `assets/admin/js/create-import/components/WizardLayout.jsx` | Two-column shell (indicator + content) |
| `assets/admin/js/create-import/components/StepIndicator.jsx` | Left rail with current/completed/upcoming states |
| `assets/admin/js/create-import/components/StepNavigation.jsx` | Bottom bar with Prev/Next |
| `assets/admin/js/create-import/steps/ChooseSourceStep.jsx` | "Coming soon" placeholder |
| `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` | Placeholder |
| `assets/admin/js/create-import/steps/FiltersStep.jsx` | Placeholder |
| `assets/admin/js/create-import/steps/DestinationStep.jsx` | Placeholder |
| `assets/admin/js/create-import/steps/MappingStep.jsx` | Placeholder |

### Created — Jest tests

| Path | Responsibility |
|------|---------------|
| `assets/admin/js/__tests__/useCreateImport.test.js` | Initial state, setName, goToStep, saveAsDraft success/failure |
| `assets/admin/js/__tests__/StepIndicator.test.jsx` | Renders 5 steps with correct states; click triggers `onGoToStep` |
| `assets/admin/js/__tests__/StepNavigation.test.jsx` | Prev disabled at step 0, Next disabled at step 4, callbacks fire |
| `assets/admin/js/__tests__/CreateImportPage.test.jsx` | Header + indicator + step body + nav integration; Save-as-Draft flow |

### Modified

| Path | Change |
|------|--------|
| `src/Admin/MenuRegistrar.php` | Constructor accepts BOTH `MainPageController` and `CreateImportPageController`. `register()` adds `add_submenu_page` for the wizard. |
| `src/Admin/AssetEnqueuer.php` | `SCREEN_ID` constant becomes `SCREENS` map; `enqueue()` looks up entry name; localize handle derived per entry |
| `src/Plugin.php` | Bind `CreateImportPageController` in `registerCoreServices`; pass it as 2nd ctor arg to `MenuRegistrar` factory |
| `tests/Unit/Admin/MenuRegistrarTest.php` | Add `test_register_invokes_add_submenu_page_for_wizard`; update constructor calls to pass both controllers |
| `tests/Unit/Admin/AssetEnqueuerTest.php` | Add `test_enqueue_loads_create_import_bundle_on_wizard_screen` and `test_enqueue_does_not_load_main_on_wizard_screen` (and vice versa); update existing tests where needed |
| `tests/Unit/PluginTest.php` | Add `test_container_resolves_create_import_page_controller` and verify `MenuRegistrar` resolves with two controllers wired |
| `webpack.config.js` | Add `'create-import': path.resolve(__dirname, 'assets/admin/js/create-import/index.js')` to entry map |

---

## Task 1: `CreateImportPageController` — TDD

Mirror Slice F's `MainPageController`. Render outputs a React mount div + no-JS fallback inside `.flux-importer-app`.

**Files:**
- Create: `src/Admin/CreateImportPageController.php`
- Create: `tests/Unit/Admin/CreateImportPageControllerTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\CreateImportPageController;
use PHPUnit\Framework\TestCase;

final class CreateImportPageControllerTest extends TestCase
{
    public function test_render_outputs_react_mount_div_and_no_js_fallback(): void
    {
        $controller = new CreateImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('id="flux-importer-create"', $html);
        self::assertStringContainsString('flux-importer-app', $html);
        self::assertStringContainsString('<noscript>', $html);
    }

    public function test_render_escapes_no_js_message(): void
    {
        $controller = new CreateImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertMatchesRegularExpression('#<noscript>[^<]+</noscript>#', $html);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/Admin/CreateImportPageControllerTest.php 2>&1 | tail -10`
Expected: `Class "FluxImporter\Admin\CreateImportPageController" not found`.

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class CreateImportPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-create"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
```

- [ ] **Step 4: Run to verify passes**

Run: `vendor/bin/phpunit tests/Unit/Admin/CreateImportPageControllerTest.php 2>&1 | tail -10`
Expected: `OK (2 tests, ...)`.

- [ ] **Step 5: Gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): add CreateImportPageController render

Echoes the React mount point (#flux-importer-create) and a noscript
fallback inside the .flux-importer-app wrapper Tailwind is scoped to.
Mirror of MainPageController for the wizard screen.
```

```bash
git add src/Admin/CreateImportPageController.php tests/Unit/Admin/CreateImportPageControllerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 2: `MenuRegistrar` — extend for the wizard submenu — TDD

Constructor now takes both controllers. `register()` keeps the top-level `add_menu_page` call AND adds an `add_submenu_page` for `flux-importer-create`.

**Files:**
- Modify: `src/Admin/MenuRegistrar.php`
- Modify: `tests/Unit/Admin/MenuRegistrarTest.php`

- [ ] **Step 1: Extend the existing test class with a failing test**

Replace `tests/Unit/Admin/MenuRegistrarTest.php` with the version below. Slice F's two tests collapse into one (the callback-identity assertion folds into `test_register_invokes_add_menu_page_with_expected_args` via `self::assertSame([$main, 'render'], $call['callback'])`), and a brand-new `test_register_invokes_add_submenu_page_for_wizard` is added — two tests total:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\CreateImportPageController;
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
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $registrar = new MenuRegistrar($main, $create);

        $registrar->register();

        self::assertArrayHasKey('add_menu_page', $GLOBALS['wp_test_calls']);
        $call = $GLOBALS['wp_test_calls']['add_menu_page'][0];

        self::assertSame('Flux Importer', $call['page_title']);
        self::assertSame('Flux Importer', $call['menu_title']);
        self::assertSame('manage_options', $call['capability']);
        self::assertSame('flux-importer', $call['menu_slug']);
        self::assertSame('dashicons-download', $call['icon_url']);
        self::assertSame(25, $call['position']);
        self::assertSame([$main, 'render'], $call['callback']);
    }

    public function test_register_invokes_add_submenu_page_for_wizard(): void
    {
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $registrar = new MenuRegistrar($main, $create);

        $registrar->register();

        self::assertArrayHasKey('add_submenu_page', $GLOBALS['wp_test_calls']);
        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][0];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Create Import', $submenu['page_title']);
        self::assertSame('Create Import', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-create', $submenu['menu_slug']);
        self::assertSame([$create, 'render'], $submenu['callback']);
    }
}
```

- [ ] **Step 2: Run to verify the new test fails**

Run: `vendor/bin/phpunit tests/Unit/Admin/MenuRegistrarTest.php 2>&1 | tail -15`
Expected: a TypeError on the constructor (it currently only takes one arg) OR the new test fails because `add_submenu_page` isn't called yet.

- [ ] **Step 3: Update `src/Admin/MenuRegistrar.php`**

Replace the file body with:

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(
        private readonly MainPageController $mainController,
        private readonly CreateImportPageController $createController
    ) {
    }

    public function register(): void
    {
        add_menu_page(
            __('Flux Importer', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->mainController, 'render'],
            'dashicons-download',
            25,
        );

        add_submenu_page(
            'flux-importer',
            __('Create Import', 'flux-importer'),
            __('Create Import', 'flux-importer'),
            'manage_options',
            'flux-importer-create',
            [$this->createController, 'render'],
        );
    }
}
```

Note: no trailing comma after `$createController` in the constructor signature (project convention via `SlevomatCodingStandard.Functions.DisallowTrailingCommaInDeclaration`, as established in Slice F Task 4's refactor).

- [ ] **Step 4: Run to verify all three tests pass**

Run: `vendor/bin/phpunit tests/Unit/Admin/MenuRegistrarTest.php 2>&1 | tail -10`
Expected: `OK (2 tests, ...)`.

- [ ] **Step 5: Gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): MenuRegistrar registers flux-importer-create submenu

Constructor now takes both MainPageController and CreateImportPage-
Controller. register() keeps the top-level add_menu_page and adds an
add_submenu_page for the wizard, surfacing "Create Import" in the
admin sidebar under Flux Importer.
```

```bash
git add src/Admin/MenuRegistrar.php tests/Unit/Admin/MenuRegistrarTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 3: `AssetEnqueuer` — generalize to a screen → entry map — TDD

Replace the single `SCREEN_ID` constant with a `SCREENS` lookup map. The bundle name and localize handle are derived per call.

**Files:**
- Modify: `src/Admin/AssetEnqueuer.php`
- Modify: `tests/Unit/Admin/AssetEnqueuerTest.php`

- [ ] **Step 1: Extend the existing test class with two new failing tests**

Append to `tests/Unit/Admin/AssetEnqueuerTest.php` (inside the existing class):

```php
public function test_enqueue_loads_create_import_bundle_on_wizard_screen(): void
{
    $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
    mkdir($buildDir);
    file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
    file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => ['wp-element', 'wp-i18n', 'flux-importer-shared'], 'version' => 'wiz-v1'];");

    $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
    $enqueuer->enqueue('flux-importer_page_flux-importer-create');

    $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
    self::assertCount(2, $scripts);
    self::assertSame('flux-importer-shared', $scripts[0]['handle']);
    self::assertSame('flux-importer-create-import', $scripts[1]['handle']);
    self::assertSame('https://example.test/build/create-import.js', $scripts[1]['src']);

    // Main entry not loaded on the wizard screen.
    foreach ($scripts as $script) {
        self::assertNotSame('flux-importer-main', $script['handle']);
    }

    // Localize lands on the create-import handle with the same fluxImporterMain global.
    $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
    self::assertCount(1, $localize);
    self::assertSame('flux-importer-create-import', $localize[0]['handle']);
    self::assertSame('fluxImporterMain', $localize[0]['object_name']);

    unlink($buildDir . 'shared.asset.php');
    unlink($buildDir . 'create-import.asset.php');
    rmdir($buildDir);
}

public function test_enqueue_does_not_load_create_import_on_main_screen(): void
{
    $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
    mkdir($buildDir);
    file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
    file_put_contents($buildDir . 'main.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
    file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

    $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
    $enqueuer->enqueue('toplevel_page_flux-importer');

    $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
    foreach ($scripts as $script) {
        self::assertNotSame('flux-importer-create-import', $script['handle']);
    }

    unlink($buildDir . 'shared.asset.php');
    unlink($buildDir . 'main.asset.php');
    unlink($buildDir . 'create-import.asset.php');
    rmdir($buildDir);
}
```

- [ ] **Step 2: Run to verify the new tests fail**

Run: `vendor/bin/phpunit tests/Unit/Admin/AssetEnqueuerTest.php 2>&1 | tail -15`
Expected: the existing 4 tests still pass; the 2 new ones fail (no create-import handling).

- [ ] **Step 3: Refactor `src/Admin/AssetEnqueuer.php`**

Replace the file with:

```php
<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

final class AssetEnqueuer
{
    private const SHARED_HANDLE = 'flux-importer-shared';
    private const LOCALIZE_VAR  = 'fluxImporterMain';

    /**
     * Map of WordPress admin screen hook suffix to webpack entry name.
     *
     * @var array<string, string>
     */
    private const SCREENS = [
        'toplevel_page_flux-importer'            => 'main',
        'flux-importer_page_flux-importer-create' => 'create-import',
    ];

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

        $shared = $this->readAsset('shared');
        $entry  = $this->readAsset($entryName);
        if (null === $shared || null === $entry) {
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

        $entryHandle = 'flux-importer-' . $entryName;

        wp_enqueue_script(
            $entryHandle,
            $this->buildUrl . $entryName . '.js',
            array_values(array_unique(array_merge($entry['dependencies'], [self::SHARED_HANDLE]))),
            $entry['version'],
            true,
        );
        wp_enqueue_style(
            $entryHandle,
            $this->buildUrl . $entryName . '.css',
            [self::SHARED_HANDLE],
            $entry['version'],
        );

        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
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

The four existing tests will continue to pass because the main screen still goes through the same enqueue path — only the constants moved. The two new tests now exercise the wizard screen branch.

- [ ] **Step 4: Run to verify all six tests pass**

Run: `vendor/bin/phpunit tests/Unit/Admin/AssetEnqueuerTest.php 2>&1 | tail -10`
Expected: `OK (6 tests, ...)`.

- [ ] **Step 5: Gates**

Run: `vendor/bin/phpstan analyse 2>&1 | tail -3` → `[OK] No errors`.
Run: `vendor/bin/phpcs 2>&1 | tail -3` → clean.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): AssetEnqueuer loads entry per screen via SCREENS map

The single SCREEN_ID + MAIN_HANDLE constants generalize into a
SCREENS array<string, string> mapping admin screen hook suffix to
webpack entry name. The localize handle and bundle URLs derive from
that entry, so the wizard screen loads create-import.{js,css} with
the flux-importer-create-import handle while the main screen behaves
exactly as before. No regression on the four prior tests.
```

```bash
git add src/Admin/AssetEnqueuer.php tests/Unit/Admin/AssetEnqueuerTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 4: Plugin DI wiring for `CreateImportPageController` — TDD-light

Bind the new controller and update the `MenuRegistrar` factory to pull both controllers.

**Files:**
- Modify: `src/Plugin.php`
- Modify: `tests/Unit/PluginTest.php`

- [ ] **Step 1: Add the failing assertion**

Append inside `tests/Unit/PluginTest.php`'s existing class:

```php
public function test_container_resolves_create_import_page_controller(): void
{
    $container = \FluxImporter\Plugin::getInstance()->container();
    self::assertInstanceOf(
        \FluxImporter\Admin\CreateImportPageController::class,
        $container->get(\FluxImporter\Admin\CreateImportPageController::class),
    );
}
```

- [ ] **Step 2: Run to verify failure**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -10`
Expected: `Service ... not bound`.

- [ ] **Step 3: Update `src/Plugin.php`**

In `registerCoreServices()`, locate the existing `MenuRegistrar` binding and add a `CreateImportPageController` binding right before it. Update the `MenuRegistrar` factory closure to pull both controllers.

Add this binding before the `MenuRegistrar` one:

```php
$this->container->set(
    \FluxImporter\Admin\CreateImportPageController::class,
    static fn (): \FluxImporter\Admin\CreateImportPageController =>
        new \FluxImporter\Admin\CreateImportPageController(),
);
```

Update the existing `MenuRegistrar` closure to:

```php
$this->container->set(
    \FluxImporter\Admin\MenuRegistrar::class,
    static fn (Container $c): \FluxImporter\Admin\MenuRegistrar =>
        new \FluxImporter\Admin\MenuRegistrar(
            $c->get(\FluxImporter\Admin\MainPageController::class),
            $c->get(\FluxImporter\Admin\CreateImportPageController::class),
        ),
);
```

- [ ] **Step 4: Run to verify the test passes + no regression**

Run: `vendor/bin/phpunit tests/Unit/PluginTest.php 2>&1 | tail -10`
Expected: `OK (X tests, ...)`.

Run the full suite to confirm no regression: `composer test 2>&1 | tail -5` → green.

- [ ] **Step 5: Gates**

Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): bind CreateImportPageController in the container

Adds the controller binding and updates the MenuRegistrar factory to
pull both MainPageController and CreateImportPageController via the
container. boot()'s admin_menu hook stays wired to the same
registerAdminMenu wrapper method.
```

```bash
git add src/Plugin.php tests/Unit/PluginTest.php
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 5: Add `create-import` webpack entry + CSS input + entry stub

Stand up the third webpack entry so the JS work in later tasks has a build to target.

**Files:**
- Modify: `webpack.config.js`
- Create: `assets/admin/css/create-import.css`
- Create: `assets/admin/js/create-import/index.js` (stub)

- [ ] **Step 1: Modify `webpack.config.js`**

Replace the file with:

```js
/** @type {import('webpack').Configuration} */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		shared: path.resolve( __dirname, 'assets/admin/js/shared/index.js' ),
		main: path.resolve( __dirname, 'assets/admin/js/main/index.js' ),
		'create-import': path.resolve( __dirname, 'assets/admin/js/create-import/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
```

- [ ] **Step 2: Create `assets/admin/css/create-import.css`**

```css
@tailwind base;
@tailwind components;
@tailwind utilities;
```

- [ ] **Step 3: Create the entry stub at `assets/admin/js/create-import/index.js`**

```js
import '../../css/create-import.css';
// Wizard entry — populated in Task 10.
```

- [ ] **Step 4: Verify the build emits the new bundle**

Run: `nvm use 20 && npm run build 2>&1 | tail -15`
Expected: webpack compiles successfully, `build/create-import.{js,css,asset.php}` exist alongside `build/main.{js,css,asset.php}` and `build/shared.{js,css,asset.php}`.

Run: `ls -1 build/create-import.*`
Expected: three files (js, css, asset.php).

- [ ] **Step 5: Verify no test regression**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 37 tests still pass (Slice F's count).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
build(slice-g): add create-import webpack entry + Tailwind input

Third webpack entry produces build/create-import.{js,css,asset.php}
alongside Slice F's main and shared. The wizard JS lands in Task 10;
this commit reserves the entry path so PHP gates can verify the
AssetEnqueuer screen mapping works end-to-end.
```

```bash
git add webpack.config.js assets/admin/css/create-import.css assets/admin/js/create-import/index.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 6: `useCreateImport` hook — TDD

Central wizard state hook. Returns `{name, description, currentStep, status, isSaving, error, setName, setDescription, goToStep, saveAsDraft}`. The Save-and-Run callback is omitted; later slices add it.

**Files:**
- Create: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Create: `assets/admin/js/__tests__/useCreateImport.test.js`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/useCreateImport.test.js`:

```js
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';

describe( 'useCreateImport', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'initializes with empty state on step 0', () => {
		const { result } = renderHook( () => useCreateImport() );
		expect( result.current.name ).toBe( '' );
		expect( result.current.description ).toBe( '' );
		expect( result.current.currentStep ).toBe( 0 );
		expect( result.current.status ).toBe( 'draft' );
		expect( result.current.isSaving ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'setName updates state', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setName( 'Products' ) );
		expect( result.current.name ).toBe( 'Products' );
	} );

	it( 'setDescription updates state', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setDescription( 'Legacy API products' ) );
		expect( result.current.description ).toBe( 'Legacy API products' );
	} );

	it( 'goToStep clamps to the 0..4 range', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.goToStep( 3 ) );
		expect( result.current.currentStep ).toBe( 3 );
		act( () => result.current.goToStep( 99 ) );
		expect( result.current.currentStep ).toBe( 4 );
		act( () => result.current.goToStep( -1 ) );
		expect( result.current.currentStep ).toBe( 0 );
	} );

	it( 'saveAsDraft POSTs to importers and resolves with the new id', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new', name: 'Products', status: 'draft' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'Products' ) );
		act( () => result.current.setDescription( 'Legacy API products' ) );

		let savedId;
		await act( async () => {
			savedId = await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'Products',
			description: 'Legacy API products',
			status: 'draft',
			entity_type: 'post',
		} );
		expect( savedId ).toBe( 'imp-new' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'saveAsDraft surfaces errors and clears isSaving', async () => {
		restClient.post.mockRejectedValue( { code: 'rest_invalid', message: 'Name required', status: 400 } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( '' ) );

		await act( async () => {
			try {
				await result.current.saveAsDraft();
			} catch ( e ) {
				// expected
			}
		} );

		expect( result.current.error ).toEqual( { code: 'rest_invalid', message: 'Name required', status: 400 } );
		expect( result.current.isSaving ).toBe( false );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -10`
Expected: `Cannot find module`.

- [ ] **Step 3: Implement the hook**

`assets/admin/js/create-import/hooks/useCreateImport.js`:

```js
import { useCallback, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

const FIRST_STEP = 0;
const LAST_STEP  = 4;

export function useCreateImport() {
	const [ name, setName ] = useState( '' );
	const [ description, setDescription ] = useState( '' );
	const [ currentStep, setCurrentStep ] = useState( FIRST_STEP );
	const [ status ] = useState( 'draft' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	const goToStep = useCallback( ( target ) => {
		const clamped = Math.min( LAST_STEP, Math.max( FIRST_STEP, Number( target ) ) );
		setCurrentStep( clamped );
	}, [] );

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		try {
			const created = await restClient.post( 'importers', {
				name,
				description,
				status: 'draft',
				entity_type: 'post',
			} );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ name, description ] );

	return {
		name,
		description,
		currentStep,
		status,
		isSaving,
		error,
		setName,
		setDescription,
		goToStep,
		saveAsDraft,
	};
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- useCreateImport 2>&1 | tail -10`
Expected: `Tests: 6 passed`.

- [ ] **Step 5: Full Jest suite + lint**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → expect 43 passed (37 prior + 6 new).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (run with `-- --fix` if Prettier complains; logic unchanged).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): add useCreateImport wizard state hook

Central hook exposing {name, description, currentStep, status,
isSaving, error, setName, setDescription, goToStep, saveAsDraft}.
goToStep clamps to 0..4 so step indicator clicks can't push outside
the wizard. saveAsDraft POSTs to /importers with status=draft and
entity_type=post and re-throws on failure so the page-level handler
can fire an error snackbar.
```

```bash
git add assets/admin/js/create-import/hooks/useCreateImport.js assets/admin/js/__tests__/useCreateImport.test.js
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 7: `StepIndicator` — TDD

5-step left rail with current/completed/upcoming visual states; click triggers `onGoToStep(n)`.

**Files:**
- Create: `assets/admin/js/create-import/components/StepIndicator.jsx`
- Create: `assets/admin/js/__tests__/StepIndicator.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/StepIndicator.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { StepIndicator } from '../create-import/components/StepIndicator.jsx';

const STEPS = [
	{ id: 'source',      label: 'Choose data source' },
	{ id: 'configure',   label: 'Configure source' },
	{ id: 'filters',     label: 'Filters' },
	{ id: 'destination', label: 'Set destination' },
	{ id: 'mapping',     label: 'Map fields' },
];

describe( 'StepIndicator', () => {
	it( 'renders all five step labels', () => {
		render( <StepIndicator steps={ STEPS } currentStep={ 0 } onGoToStep={ jest.fn() } /> );
		for ( const step of STEPS ) {
			expect( screen.getByText( step.label ) ).toBeInTheDocument();
		}
	} );

	it( 'marks the current step with aria-current="step"', () => {
		render( <StepIndicator steps={ STEPS } currentStep={ 2 } onGoToStep={ jest.fn() } /> );
		const current = screen.getByText( 'Filters' ).closest( 'button' );
		expect( current ).toHaveAttribute( 'aria-current', 'step' );
	} );

	it( 'click calls onGoToStep with the target index', () => {
		const onGoToStep = jest.fn();
		render( <StepIndicator steps={ STEPS } currentStep={ 0 } onGoToStep={ onGoToStep } /> );
		fireEvent.click( screen.getByText( 'Map fields' ) );
		expect( onGoToStep ).toHaveBeenCalledWith( 4 );
	} );

	it( 'steps before currentStep render with the completed state', () => {
		render( <StepIndicator steps={ STEPS } currentStep={ 3 } onGoToStep={ jest.fn() } /> );
		const completed = screen.getByText( 'Filters' ).closest( 'button' );
		expect( completed ).toHaveAttribute( 'data-state', 'completed' );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- StepIndicator 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement**

`assets/admin/js/create-import/components/StepIndicator.jsx`:

```jsx
export function StepIndicator( { steps, currentStep, onGoToStep } ) {
	return (
		<nav aria-label="Wizard steps" className="flex flex-col gap-2">
			{ steps.map( ( step, index ) => {
				const state = stepState( index, currentStep );
				return (
					<button
						key={ step.id }
						type="button"
						onClick={ () => onGoToStep( index ) }
						aria-current={ state === 'current' ? 'step' : undefined }
						data-state={ state }
						className={ buttonClasses( state ) }
					>
						<span className="mr-2 text-xs text-gray-500">{ index + 1 }.</span>
						<span>{ step.label }</span>
					</button>
				);
			} ) }
		</nav>
	);
}

function stepState( index, currentStep ) {
	if ( index === currentStep ) {
		return 'current';
	}
	if ( index < currentStep ) {
		return 'completed';
	}
	return 'upcoming';
}

function buttonClasses( state ) {
	const base = 'flex items-center rounded px-3 py-2 text-left text-sm';
	if ( state === 'current' ) {
		return `${ base } bg-blue-50 font-semibold text-blue-700`;
	}
	if ( state === 'completed' ) {
		return `${ base } text-gray-700 hover:bg-gray-100`;
	}
	return `${ base } text-gray-500 hover:bg-gray-50`;
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- StepIndicator 2>&1 | tail -10`
Expected: `Tests: 4 passed`.

- [ ] **Step 5: Lint + full suite**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm test 2>&1 | tail -10` → 47 passed.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): add StepIndicator left rail with three visual states

5-step list with current / completed / upcoming variants signalled
via data-state attribute and Tailwind classes. Clicks call onGoToStep
with the target index; the parent hook clamps. aria-current="step"
marks the active row for screen readers.
```

```bash
git add assets/admin/js/create-import/components/StepIndicator.jsx assets/admin/js/__tests__/StepIndicator.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 8: `StepNavigation` — TDD

Bottom bar with Previous + Next. Prev disabled on step 0; Next disabled on step 4. No Save-as-Draft button here — that lives in the wizard header.

**Files:**
- Create: `assets/admin/js/create-import/components/StepNavigation.jsx`
- Create: `assets/admin/js/__tests__/StepNavigation.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/StepNavigation.test.jsx`:

```js
import { render, screen, fireEvent } from '@testing-library/react';
import { StepNavigation } from '../create-import/components/StepNavigation.jsx';

describe( 'StepNavigation', () => {
	it( 'disables Previous on the first step', () => {
		render( <StepNavigation currentStep={ 0 } lastStep={ 4 } onPrev={ jest.fn() } onNext={ jest.fn() } /> );
		expect( screen.getByRole( 'button', { name: /previous/i } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: /next/i } ) ).toBeEnabled();
	} );

	it( 'disables Next on the last step', () => {
		render( <StepNavigation currentStep={ 4 } lastStep={ 4 } onPrev={ jest.fn() } onNext={ jest.fn() } /> );
		expect( screen.getByRole( 'button', { name: /next/i } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: /previous/i } ) ).toBeEnabled();
	} );

	it( 'click handlers fire on intermediate steps', () => {
		const onPrev = jest.fn();
		const onNext = jest.fn();
		render( <StepNavigation currentStep={ 2 } lastStep={ 4 } onPrev={ onPrev } onNext={ onNext } /> );
		fireEvent.click( screen.getByRole( 'button', { name: /previous/i } ) );
		fireEvent.click( screen.getByRole( 'button', { name: /next/i } ) );
		expect( onPrev ).toHaveBeenCalledTimes( 1 );
		expect( onNext ).toHaveBeenCalledTimes( 1 );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- StepNavigation 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement**

`assets/admin/js/create-import/components/StepNavigation.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function StepNavigation( { currentStep, lastStep, onPrev, onNext } ) {
	const isFirst = currentStep <= 0;
	const isLast = currentStep >= lastStep;
	return (
		<div className="mt-6 flex items-center justify-between border-t border-gray-200 pt-4">
			<button
				type="button"
				onClick={ onPrev }
				disabled={ isFirst }
				className="rounded border border-gray-300 px-4 py-2 text-sm disabled:opacity-50"
			>
				{ __( 'Previous', 'flux-importer' ) }
			</button>
			<button
				type="button"
				onClick={ onNext }
				disabled={ isLast }
				className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
			>
				{ __( 'Next', 'flux-importer' ) }
			</button>
		</div>
	);
}
```

- [ ] **Step 4: Run to verify passes**

Run: `nvm use 20 && npm test -- StepNavigation 2>&1 | tail -10`
Expected: `Tests: 3 passed`.

- [ ] **Step 5: Lint + full suite**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm test 2>&1 | tail -10` → 50 passed.

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): add StepNavigation bottom bar with prev/next gating

Previous disabled on step 0, Next disabled on the last step. Clicks
fire the parent-supplied handlers; the parent hook owns the actual
step transition logic. Save-as-Draft is intentionally NOT here -- it
lives in the wizard header so users can save from any step.
```

```bash
git add assets/admin/js/create-import/components/StepNavigation.jsx assets/admin/js/__tests__/StepNavigation.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 9: `PageHeader` (wizard) + 5 step stubs

`PageHeader.jsx` for the wizard renders the editable name input, status chip, Save-as-Draft button (enabled when name non-empty + not currently saving), and disabled Save-and-Run button. The 5 step stub components are tiny — each is a card with a title and a "Coming soon" body. No new Jest tests for these — coverage comes via `CreateImportPage.test.jsx` in Task 10.

**Files:**
- Create: `assets/admin/js/create-import/components/PageHeader.jsx`
- Create: `assets/admin/js/create-import/components/WizardLayout.jsx`
- Create: `assets/admin/js/create-import/steps/ChooseSourceStep.jsx`
- Create: `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx`
- Create: `assets/admin/js/create-import/steps/FiltersStep.jsx`
- Create: `assets/admin/js/create-import/steps/DestinationStep.jsx`
- Create: `assets/admin/js/create-import/steps/MappingStep.jsx`

- [ ] **Step 1: Write `PageHeader.jsx`**

```jsx
import { __ } from '@wordpress/i18n';

export function PageHeader( { name, description, status, isSaving, onNameChange, onDescriptionChange, onSaveDraft } ) {
	const canSave = name.trim().length > 0 && ! isSaving;
	return (
		<header className="mb-6 flex flex-col gap-3 border-b border-gray-200 pb-4">
			<div className="flex items-center gap-3">
				<input
					type="text"
					aria-label={ __( 'Importer name', 'flux-importer' ) }
					value={ name }
					onChange={ ( e ) => onNameChange( e.target.value ) }
					placeholder={ __( 'Untitled importer', 'flux-importer' ) }
					className="flex-1 rounded border border-gray-300 px-3 py-2 text-lg font-semibold"
				/>
				<span className="rounded bg-yellow-50 px-2 py-1 text-xs font-medium text-yellow-600">
					{ status }
				</span>
			</div>
			<textarea
				aria-label={ __( 'Description', 'flux-importer' ) }
				value={ description }
				onChange={ ( e ) => onDescriptionChange( e.target.value ) }
				placeholder={ __( 'Optional description', 'flux-importer' ) }
				rows={ 2 }
				className="rounded border border-gray-300 px-3 py-2 text-sm"
			/>
			<div className="flex items-center justify-end gap-2">
				<button
					type="button"
					disabled
					title={ __( 'Complete all steps before publishing', 'flux-importer' ) }
					className="rounded border border-gray-300 px-4 py-2 text-sm disabled:opacity-50"
				>
					{ __( 'Save & run', 'flux-importer' ) }
				</button>
				<button
					type="button"
					onClick={ onSaveDraft }
					disabled={ ! canSave }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
				>
					{ isSaving ? __( 'Saving…', 'flux-importer' ) : __( 'Save as draft', 'flux-importer' ) }
				</button>
			</div>
		</header>
	);
}
```

- [ ] **Step 2: Write `WizardLayout.jsx`**

```jsx
export function WizardLayout( { indicator, content } ) {
	return (
		<div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,16rem)_1fr]">
			<aside className="rounded-lg border border-gray-200 bg-gray-50 p-4">{ indicator }</aside>
			<section className="rounded-lg border border-gray-200 bg-white p-6">{ content }</section>
		</div>
	);
}
```

- [ ] **Step 3: Write the 5 step stub components**

`assets/admin/js/create-import/steps/ChooseSourceStep.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function ChooseSourceStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">{ __( 'Choose data source', 'flux-importer' ) }</h2>
			<p className="text-gray-600">
				{ __( 'Coming soon — pick where your records live (API, file, XML, CSV).', 'flux-importer' ) }
			</p>
		</div>
	);
}
```

`assets/admin/js/create-import/steps/ConfigureSourceStep.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function ConfigureSourceStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">{ __( 'Configure source', 'flux-importer' ) }</h2>
			<p className="text-gray-600">
				{ __( 'Coming soon — test the connection or upload a file.', 'flux-importer' ) }
			</p>
		</div>
	);
}
```

`assets/admin/js/create-import/steps/FiltersStep.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function FiltersStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">{ __( 'Filters', 'flux-importer' ) }</h2>
			<p className="text-gray-600">
				{ __( 'Coming soon — narrow records before they reach the destination.', 'flux-importer' ) }
			</p>
		</div>
	);
}
```

`assets/admin/js/create-import/steps/DestinationStep.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function DestinationStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">{ __( 'Set destination', 'flux-importer' ) }</h2>
			<p className="text-gray-600">
				{ __( 'Coming soon — pick post, user, or term as the destination type.', 'flux-importer' ) }
			</p>
		</div>
	);
}
```

`assets/admin/js/create-import/steps/MappingStep.jsx`:

```jsx
import { __ } from '@wordpress/i18n';

export function MappingStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">{ __( 'Map fields', 'flux-importer' ) }</h2>
			<p className="text-gray-600">
				{ __( 'Coming soon — wire source fields to destination fields.', 'flux-importer' ) }
			</p>
		</div>
	);
}
```

- [ ] **Step 4: Lint + build**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (with `-- --fix` if Prettier complains).
Run: `nvm use 20 && npm run build 2>&1 | tail -10` → successful.

- [ ] **Step 5: Run the existing suite**

Run: `nvm use 20 && npm test 2>&1 | tail -5` → 50 still passing (these new files have no specs yet — Task 10 covers them via the integration test).

- [ ] **Step 6: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): add wizard PageHeader, WizardLayout, and 5 step stubs

PageHeader holds the editable name + description inputs, a status
chip ("draft" for now), a disabled "Save & run" button with an
explanatory tooltip, and the active "Save as draft" button.
WizardLayout is the two-column shell (indicator left, content
right). The five step components each render a heading and a
"Coming soon" paragraph; the actual step bodies land in later
slices.
```

```bash
git add assets/admin/js/create-import/components/PageHeader.jsx assets/admin/js/create-import/components/WizardLayout.jsx assets/admin/js/create-import/steps/*.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 10: `CreateImportPage` integration + entry mount — TDD

The top-level component composes everything: useCreateImport state → PageHeader + WizardLayout(StepIndicator, currentStepComponent) + StepNavigation. The entry file mounts it. Integration tests cover the happy path.

**Files:**
- Create: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/create-import/index.js` (replace the stub)
- Create: `assets/admin/js/__tests__/CreateImportPage.test.jsx`

- [ ] **Step 1: Write the failing test**

`assets/admin/js/__tests__/CreateImportPage.test.jsx`:

```js
jest.mock( '../create-import/hooks/useCreateImport.js', () => ( {
	__esModule: true,
	useCreateImport: jest.fn(),
} ) );

import { render, screen, fireEvent, within } from '@testing-library/react';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';
import { CreateImportPage } from '../create-import/CreateImportPage.jsx';

function mockHook( overrides = {} ) {
	useCreateImport.mockReturnValue( {
		name: '',
		description: '',
		currentStep: 0,
		status: 'draft',
		isSaving: false,
		error: null,
		setName: jest.fn(),
		setDescription: jest.fn(),
		goToStep: jest.fn(),
		saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
		...overrides,
	} );
}

describe( 'CreateImportPage', () => {
	// JSDOM throws "Not implemented: navigation" when code assigns to
	// window.location.href, and @wordpress/jest-console upgrades that warning
	// to a test failure. Swap a writable stub in for tests that exercise the
	// Save-as-Draft redirect.
	let originalLocation;
	beforeEach( () => {
		useCreateImport.mockReset();
		originalLocation = window.location;
		delete window.location;
		window.location = { href: '' };
	} );
	afterEach( () => {
		window.location = originalLocation;
	} );

	it( 'renders the header, all five step labels, and the navigation', () => {
		mockHook();
		render( <CreateImportPage /> );
		expect( screen.getByRole( 'textbox', { name: /importer name/i } ) ).toBeInTheDocument();

		// Scope label assertions to the indicator nav — otherwise the active
		// step body's heading collides with the indicator entry of the same
		// name (e.g. "Choose data source" appears in BOTH the rail and the
		// step body when currentStep is 0).
		const indicator = within( screen.getByRole( 'navigation', { name: /wizard steps/i } ) );
		expect( indicator.getByText( /choose data source/i ) ).toBeInTheDocument();
		expect( indicator.getByText( /configure source/i ) ).toBeInTheDocument();
		expect( indicator.getByText( /filters/i ) ).toBeInTheDocument();
		expect( indicator.getByText( /set destination/i ) ).toBeInTheDocument();
		expect( indicator.getByText( /map fields/i ) ).toBeInTheDocument();

		expect( screen.getByRole( 'button', { name: /previous/i } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: /next/i } ) ).toBeInTheDocument();
	} );

	it( 'renders the current step body based on hook state', () => {
		mockHook( { currentStep: 3 } );
		render( <CreateImportPage /> );
		// Step 3 (zero-indexed) is DestinationStep — its body mentions "post, user, or term".
		expect( screen.getByText( /post, user, or term/i ) ).toBeInTheDocument();
	} );

	it( 'Save-as-Draft is disabled when name is empty', () => {
		mockHook( { name: '' } );
		render( <CreateImportPage /> );
		expect( screen.getByRole( 'button', { name: /save as draft/i } ) ).toBeDisabled();
	} );

	it( 'Save-as-Draft is enabled when name is non-empty', () => {
		mockHook( { name: 'Products' } );
		render( <CreateImportPage /> );
		expect( screen.getByRole( 'button', { name: /save as draft/i } ) ).toBeEnabled();
	} );

	it( 'clicking Save-as-Draft calls saveAsDraft on the hook', async () => {
		const saveAsDraft = jest.fn().mockResolvedValue( 'imp-new' );
		mockHook( { name: 'Products', saveAsDraft } );

		render( <CreateImportPage /> );
		fireEvent.click( screen.getByRole( 'button', { name: /save as draft/i } ) );

		expect( saveAsDraft ).toHaveBeenCalled();
	} );

	it( 'Save-and-Run button is rendered as disabled with a tooltip', () => {
		mockHook( { name: 'Products' } );
		render( <CreateImportPage /> );
		const button = screen.getByRole( 'button', { name: /save & run/i } );
		expect( button ).toBeDisabled();
		expect( button ).toHaveAttribute( 'title', expect.stringMatching( /complete all steps/i ) );
	} );
} );
```

- [ ] **Step 2: Run to verify failure**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -10`
Expected: missing module.

- [ ] **Step 3: Implement `CreateImportPage.jsx`**

```jsx
import { __ } from '@wordpress/i18n';
import { useCreateImport } from './hooks/useCreateImport.js';
import { PageHeader } from './components/PageHeader.jsx';
import { WizardLayout } from './components/WizardLayout.jsx';
import { StepIndicator } from './components/StepIndicator.jsx';
import { StepNavigation } from './components/StepNavigation.jsx';
import { ChooseSourceStep } from './steps/ChooseSourceStep.jsx';
import { ConfigureSourceStep } from './steps/ConfigureSourceStep.jsx';
import { FiltersStep } from './steps/FiltersStep.jsx';
import { DestinationStep } from './steps/DestinationStep.jsx';
import { MappingStep } from './steps/MappingStep.jsx';

const STEPS = [
	{ id: 'source',      label: __( 'Choose data source', 'flux-importer' ), component: ChooseSourceStep },
	{ id: 'configure',   label: __( 'Configure source', 'flux-importer' ),   component: ConfigureSourceStep },
	{ id: 'filters',     label: __( 'Filters', 'flux-importer' ),            component: FiltersStep },
	{ id: 'destination', label: __( 'Set destination', 'flux-importer' ),    component: DestinationStep },
	{ id: 'mapping',     label: __( 'Map fields', 'flux-importer' ),         component: MappingStep },
];

const LAST_STEP = STEPS.length - 1;

export function CreateImportPage() {
	const wizard = useCreateImport();
	const ActiveStep = STEPS[ wizard.currentStep ].component;

	const handleSaveDraft = async () => {
		try {
			const id = await wizard.saveAsDraft();
			if ( id ) {
				window.location.href = 'admin.php?page=flux-importer&created=' + encodeURIComponent( id );
			}
		} catch ( err ) {
			// Error surfaced via wizard.error; redirect skipped.
		}
	};

	return (
		<div className="p-6">
			<PageHeader
				name={ wizard.name }
				description={ wizard.description }
				status={ wizard.status }
				isSaving={ wizard.isSaving }
				onNameChange={ wizard.setName }
				onDescriptionChange={ wizard.setDescription }
				onSaveDraft={ handleSaveDraft }
			/>
			<WizardLayout
				indicator={
					<StepIndicator
						steps={ STEPS }
						currentStep={ wizard.currentStep }
						onGoToStep={ wizard.goToStep }
					/>
				}
				content={
					<>
						<ActiveStep />
						<StepNavigation
							currentStep={ wizard.currentStep }
							lastStep={ LAST_STEP }
							onPrev={ () => wizard.goToStep( wizard.currentStep - 1 ) }
							onNext={ () => wizard.goToStep( wizard.currentStep + 1 ) }
						/>
					</>
				}
			/>
		</div>
	);
}
```

- [ ] **Step 4: Replace the entry stub at `assets/admin/js/create-import/index.js`**

```js
import { createRoot } from '@wordpress/element';
import { CreateImportPage } from './CreateImportPage.jsx';
import '../../css/create-import.css';

const root = document.getElementById( 'flux-importer-create' );
if ( root ) {
	createRoot( root ).render( <CreateImportPage /> );
}
```

- [ ] **Step 5: Run to verify the six new tests pass**

Run: `nvm use 20 && npm test -- CreateImportPage 2>&1 | tail -10`
Expected: `Tests: 6 passed`.

- [ ] **Step 6: Full suite + lint + build**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → 56 passed (50 prior + 6 new).
Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent (with `-- --fix` if Prettier complains).
Run: `nvm use 20 && npm run build 2>&1 | tail -10` → successful.
Run: `cat build/create-import.asset.php` → deps include at minimum `wp-element`, `wp-i18n`.

- [ ] **Step 7: Commit**

Write `/tmp/flux-commit-msg.txt`:

```
feat(slice-g): wire CreateImportPage and mount the wizard entry

Top-level component composes useCreateImport's state with the header,
layout, indicator, current-step body, and bottom navigation. The
Save-as-Draft handler awaits the hook, then redirects to MainPage
with ?created=<id> so the new draft is visible immediately (the
snackbar wiring on MainPage is a future-slice concern). The entry
file mounts the page inside the .flux-importer-app wrapper.
```

```bash
git add assets/admin/js/create-import/CreateImportPage.jsx assets/admin/js/create-import/index.js assets/admin/js/__tests__/CreateImportPage.test.jsx
git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt
```

---

## Task 11: Final gate + PR

- [ ] **Step 1: Run the full PHP suite**

Run: `composer test 2>&1 | tail -5`
Expected: green — Slice F was at ~403 tests; Slice G adds CreateImportPageController (2) + MenuRegistrar (+1) + AssetEnqueuer (+2) + PluginTest (+1) = ~409 tests.

- [ ] **Step 2: Run PHPStan + PHPCS**

Run: `composer phpstan 2>&1 | tail -3` → `[OK] No errors`.
Run: `composer style:check 2>&1 | tail -3` → silent.

- [ ] **Step 3: Run the full Jest suite**

Run: `nvm use 20 && npm test 2>&1 | tail -10` → expect 56 passed across 12 suites (the new ones: useCreateImport, StepIndicator, StepNavigation, CreateImportPage).

- [ ] **Step 4: JS lints + build**

Run: `nvm use 20 && npm run lint:js 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run lint:css 2>&1 | tail -5` → silent.
Run: `nvm use 20 && npm run build 2>&1 | tail -15` → emits `build/main.{js,css,asset.php}`, `build/shared.{js,css,asset.php}`, `build/create-import.{js,css,asset.php}`.

- [ ] **Step 5: Verify the wizard asset deps**

Run: `cat build/create-import.asset.php`
Expected: array containing at minimum `wp-element`, `wp-i18n`, `wp-api-fetch` (api-fetch transitively via the shared restClient).

- [ ] **Step 6: Tailwind sanity**

Run: `grep -c "\.flux-importer-app" build/create-import.css || true` → expect `>= 1` (every utility scoped via `important: '.flux-importer-app'`).
Run: `grep -c "\.bg-blue-600" build/create-import.css || true` → expect `>= 1` (the Save buttons and indicator current state use blue-600).

- [ ] **Step 7: If any gate fails**

Fix inline, re-run only the failing gate, then re-run the suite that depends on it. Commit each fix as its own `fix(slice-g): <what>` commit. Never amend an earlier commit.

- [ ] **Step 8: Push branch and open PR**

```bash
git push -u origin slice-g-wizard-chrome-stubs 2>&1 | tail -10
```

Write `/tmp/flux-pr-body.md` via the Write tool with this body (NO `Generated with Claude Code` footer per global rule):

```markdown
## Summary

- Adds `src/Admin/CreateImportPageController.php` — render callback for the `flux-importer-create` submenu, echoes the React mount + no-JS fallback.
- Extends `MenuRegistrar` to accept both `MainPageController` and `CreateImportPageController`, registering a visible "Create Import" submenu under Flux Importer.
- Generalizes `AssetEnqueuer` from a single `SCREEN_ID` constant to a `SCREENS` lookup map so a third entry (`create-import`) loads on the wizard screen with its own bundle handle (`flux-importer-create-import`).
- Adds a third webpack entry (`create-import`) producing `build/create-import.{js,css,asset.php}`.
- Ships the wizard chrome: editable name + description inputs in the header, a status chip, a disabled Save-and-Run button with a tooltip, and an active Save-as-Draft button; a 5-step `StepIndicator` left rail with current/completed/upcoming states; a `StepNavigation` bottom bar (Prev/Next); five "Coming soon" step components (ChooseSource, ConfigureSource, Filters, Destination, Mapping).
- Adds `useCreateImport` central state hook with `setName`, `setDescription`, `goToStep` (0..4 clamp), and `saveAsDraft` (POSTs to `/importers` with `status=draft`, `entity_type=post`).
- After Save-as-Draft succeeds, the wizard redirects to MainPage; the new draft importer appears in the list.

## Test plan

- [x] `composer test` — ~409 PHP tests green
- [x] `composer phpstan` — level 8 clean
- [x] `composer style:check` — Itineris clean
- [x] `npm test` — Jest 56 tests green
- [x] `npm run lint:js` / `lint:css` — silent
- [x] `npm run build` — emits main, shared, AND create-import bundles
- [x] `build/create-import.asset.php` includes `wp-element` and `wp-i18n`
- [x] Tailwind utilities scoped to `.flux-importer-app` in the new bundle
- [x] No regression: Slice F MainPage tests + Slice D/E integration tests pass unchanged
```

```bash
gh pr create --base main --title "Slice G: Wizard Chrome + 5 Step Stubs" --body-file /tmp/flux-pr-body.md 2>&1
```

(Per global rule: PR body has no "Generated with Claude Code" footer.)

---

## Summary

11 tasks. The slice stands up:

- 1 new PHP file (`src/Admin/CreateImportPageController.php`)
- 3 modified PHP files (`MenuRegistrar.php`, `AssetEnqueuer.php`, `Plugin.php`)
- 3 new PHP test files / extended test files (CreateImportPageControllerTest, MenuRegistrarTest +1 test, AssetEnqueuerTest +2 tests, PluginTest +1 test)
- 1 modified webpack config + 1 new CSS input
- 11 new JS source files (entry + page + hook + 4 chrome components + 5 step stubs)
- 4 new Jest spec files
- Suite progression: PHP ~403 → ~409; Jest 37 → 56

## Self-Review Notes

- **Spec coverage:** Every bullet in the spec's "New files" / "Modified" lists maps to at least one task. CreateImportPageController → Task 1. MenuRegistrar refactor → Task 2. AssetEnqueuer refactor → Task 3. Plugin wiring → Task 4. Webpack entry + CSS + stub → Task 5. useCreateImport hook → Task 6. StepIndicator → Task 7. StepNavigation → Task 8. PageHeader + WizardLayout + 5 step stubs → Task 9. CreateImportPage + entry mount → Task 10. Final gate + PR → Task 11.
- **Type consistency:** `useCreateImport`'s return shape matches what `CreateImportPage` consumes. `PageHeader`'s prop names (`onNameChange`, `onDescriptionChange`, `onSaveDraft`) match `CreateImportPage`'s pass-through. `StepIndicator` takes `steps`, `currentStep`, `onGoToStep` consistently across Task 7's test, Task 7's implementation, and Task 10's integration. `StepNavigation` takes `currentStep`, `lastStep`, `onPrev`, `onNext`.
- **No placeholders:** Every step has either a complete code block or an exact shell command + expected output. No "TODO" / "TBD" / "implement later" entries.
- **Ordering rationale:** PHP work lands first (Tasks 1–4) so the PHP suite stays green throughout. The webpack entry + CSS + entry stub (Task 5) lands before any JS source so the build chain is verified before substantial code lands. The hook (Task 6) precedes the components that depend on its shape (Tasks 7–10). Chrome components (Tasks 7, 8) precede the page (Task 10) that composes them. Step stubs + header + layout (Task 9) land before the page integration (Task 10). Final gate (Task 11) ships the PR.
- **Risks acknowledged:** Slice F is a prerequisite (PR #8). The MenuRegistrar constructor signature change (one ctor arg → two) is a breaking change for any other consumer; in practice only `Plugin.php` constructs it, and Task 4 updates that. The AssetEnqueuer screen-list refactor preserves the existing main-screen behavior bit-for-bit (the four prior tests don't change).
