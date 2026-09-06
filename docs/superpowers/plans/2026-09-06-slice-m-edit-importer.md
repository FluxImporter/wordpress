# Slice M — Edit Importer Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the Edit button on every importer row open a working editor that round-trips a stored importer through the existing five-step wizard.

**Architecture:** Register a hidden `flux-importer-edit` admin page that serves the existing `create-import` bundle. `CreateImportPage` takes an optional `importerId`; when present, `useImporterDraft` loads the row and seeds `useCreateImport`, and saving becomes a `PATCH` instead of a `POST`. No new REST endpoints — `GET`/`PATCH importers/{id}` already exist.

**Tech Stack:** PHP 8.1, PHPUnit 10.5, PHPStan level 8, Itineris PHPCS; `@wordpress/scripts` 27, Jest + `@testing-library/react` 14, `@wordpress/element`.

**Spec:** `docs/superpowers/specs/2026-09-06-slice-m-edit-importer-design.md`

---

## Conventions for every task

- **TDD.** Write the failing test, run it, see it fail for the stated reason, then implement.
- **Commit message file:** write `/tmp/flux-commit-msg.txt` with the **Write tool**, never a heredoc or `cat >` — this environment injects `cat -n` line-number prefixes into shell-redirected content. Verify with `grep -cE '^ *[0-9]+\t' /tmp/flux-commit-msg.txt` → must print `0`. After committing, `git log -1 --format=%B | grep -cE '^ *[0-9]+\t'` → must print `0`.
- **Commit with:** `git -c commit.gpgsign=false commit -F /tmp/flux-commit-msg.txt`
- **No AI attribution.** No `Co-Authored-By`, no "Generated with Claude Code", in commits or PR bodies. Verify: `git log -1 --format=%B | grep -ci "co-authored-by\|generated with"` → `0`.
- **Node:** run `source ~/.nvm/nvm.sh && nvm use 20` before any `npm` command. System Node 16 fails the `@wordpress/scripts` engine constraint.
- **Gates before each commit:** `composer test`, `composer phpstan`, `composer style:check` for PHP tasks; `npm test`, `npm run lint:js` for JS tasks.

---

## Task 1: `remove_submenu_page` test stub

`MenuRegistrar` will call `remove_submenu_page()` to hide the edit page. The harness has no such stub, so the call would fatal in tests.

**Files:**
- Modify: `tests/wp-functions.php` (next to `add_submenu_page`, around line 787)
- Test: `tests/Unit/Support/MenuStubsTest.php` *(new)*

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class MenuStubsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_remove_submenu_page_records_the_call(): void
    {
        $result = remove_submenu_page('flux-importer', 'flux-importer-edit');

        self::assertTrue($result);
        self::assertSame(
            [['menu_slug' => 'flux-importer', 'submenu_slug' => 'flux-importer-edit']],
            $GLOBALS['wp_test_calls']['remove_submenu_page'],
        );
    }
}
```

- [ ] **Step 2: Run it and watch it fail**

Run: `./vendor/bin/phpunit --filter MenuStubsTest`
Expected: `Error: Call to undefined function ...remove_submenu_page()`

- [ ] **Step 3: Add the stub**

In `tests/wp-functions.php`, directly after the `add_submenu_page` block:

```php
if (! function_exists('remove_submenu_page')) {
    function remove_submenu_page(string $menu_slug, string $submenu_slug): bool
    {
        $GLOBALS['wp_test_calls']['remove_submenu_page'][] = compact('menu_slug', 'submenu_slug');
        return true;
    }
}
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit --filter MenuStubsTest` → PASS
Run: `./vendor/bin/phpunit` → all green

- [ ] **Step 5: Commit**

Message: `test(slice-m): add a remove_submenu_page stub`

---

## Task 2: `EditImportPageController`

**Files:**
- Create: `src/Admin/EditImportPageController.php`
- Test: `tests/Unit/Admin/EditImportPageControllerTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\EditImportPageController;
use PHPUnit\Framework\TestCase;

final class EditImportPageControllerTest extends TestCase
{
    public function test_render_outputs_the_mount_point(): void
    {
        ob_start();
        (new EditImportPageController())->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<div class="wrap">', $html);
        self::assertStringContainsString('class="flux-importer-app"', $html);
        self::assertStringContainsString('id="flux-importer-edit"', $html);
    }

    public function test_render_includes_a_noscript_fallback(): void
    {
        ob_start();
        (new EditImportPageController())->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<noscript>', $html);
        self::assertStringContainsString('requires JavaScript', $html);
    }
}
```

- [ ] **Step 2: Run it and watch it fail**

Run: `./vendor/bin/phpunit --filter EditImportPageControllerTest`
Expected: `Error: Class "FluxImporter\Admin\EditImportPageController" not found`

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class EditImportPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-edit"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit --filter EditImportPageControllerTest` → PASS

- [ ] **Step 5: Commit**

Message: `feat(slice-m): add EditImportPageController`

---

## Task 3: register the edit page and hide it from the menu

**Files:**
- Modify: `src/Admin/MenuRegistrar.php`
- Test: `tests/Unit/Admin/MenuRegistrarTest.php`

Every existing test constructs `new MenuRegistrar($main, $create, $run)`; all of them need the fourth argument.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Unit/Admin/MenuRegistrarTest.php` (and add `use FluxImporter\Admin\EditImportPageController;` at the top):

```php
    public function test_register_adds_the_edit_page(): void
    {
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $edit   = new EditImportPageController();
        (new MenuRegistrar($main, $create, $run, $edit))->register();

        $slugs = array_column($GLOBALS['wp_test_calls']['add_submenu_page'], 'menu_slug');
        self::assertContains('flux-importer-edit', $slugs);

        $call = array_values(array_filter(
            $GLOBALS['wp_test_calls']['add_submenu_page'],
            static fn (array $c): bool => 'flux-importer-edit' === $c['menu_slug'],
        ))[0];
        self::assertSame('flux-importer', $call['parent_slug']);
        self::assertSame('manage_options', $call['capability']);
        self::assertSame([$edit, 'render'], $call['callback']);
    }

    public function test_edit_page_is_removed_from_the_visible_menu(): void
    {
        (new MenuRegistrar(
            new MainPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
        ))->register();

        self::assertSame(
            [['menu_slug' => 'flux-importer', 'submenu_slug' => 'flux-importer-edit']],
            $GLOBALS['wp_test_calls']['remove_submenu_page'],
        );
    }

    public function test_create_and_run_pages_stay_visible(): void
    {
        (new MenuRegistrar(
            new MainPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
        ))->register();

        $removed = array_column($GLOBALS['wp_test_calls']['remove_submenu_page'], 'submenu_slug');
        self::assertNotContains('flux-importer-create', $removed);
        self::assertNotContains('flux-importer-run', $removed);
    }
```

Then update every existing `new MenuRegistrar(...)` in the file to pass `new EditImportPageController()` as the fourth argument.

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter MenuRegistrarTest`
Expected: `ArgumentCountError` / too few arguments.

- [ ] **Step 3: Implement**

In `src/Admin/MenuRegistrar.php`, add the promoted parameter:

```php
    public function __construct(
        private readonly MainPageController $mainController,
        private readonly CreateImportPageController $createController,
        private readonly RunImportPageController $runController,
        private readonly EditImportPageController $editController
    ) {
    }
```

and append to `register()`, after the Run Import block:

```php
        // Registered so the screen and its capability check exist, then hidden: Edit is
        // reached from a row in the list, and a menu item for it would have nothing to
        // edit. Passing null as the parent is deprecated under PHP 8.1, so remove it
        // from the menu instead.
        add_submenu_page(
            'flux-importer',
            __('Edit Import', 'flux-importer'),
            __('Edit Import', 'flux-importer'),
            'manage_options',
            'flux-importer-edit',
            [$this->editController, 'render'],
        );
        remove_submenu_page('flux-importer', 'flux-importer-edit');
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit --filter MenuRegistrarTest` → PASS

- [ ] **Step 5: Commit**

Message: `feat(slice-m): register the edit page and hide it from the menu`

---

## Task 4: enqueue the wizard bundle on the edit screen

**Files:**
- Modify: `src/Admin/AssetEnqueuer.php` (the `SCREENS` map)
- Test: `tests/Unit/Admin/AssetEnqueuerTest.php`

- [ ] **Step 1: Write the failing test**

The file has no fixture helper; every test builds its own temp build dir inline and uses named constructor arguments. Follow that exactly:

```php
    public function test_edit_screen_serves_the_create_import_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents(
            $buildDir . 'shared.asset.php',
            "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];",
        );
        file_put_contents(
            $buildDir . 'create-import.asset.php',
            "<?php return ['dependencies' => ['wp-element', 'flux-importer-shared'], 'version' => 'ci-v1'];",
        );

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/');
        $enqueuer->enqueue('flux-importer_page_flux-importer-edit');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(2, $scripts);
        self::assertSame('flux-importer-shared', $scripts[0]['handle']);
        self::assertSame('flux-importer-create-import', $scripts[1]['handle']);
        self::assertSame('https://example.test/build/create-import.js', $scripts[1]['src']);
    }
```

- [ ] **Step 2: Run and watch it fail**

Run: `./vendor/bin/phpunit --filter AssetEnqueuerTest`
Expected: the assertion fails because the hook suffix is not in `SCREENS`, so `enqueue()` returns early and no script is enqueued.

- [ ] **Step 3: Implement**

```php
    private const SCREENS = [
        'toplevel_page_flux-importer'             => 'main',
        'flux-importer_page_flux-importer-create' => 'create-import',
        'flux-importer_page_flux-importer-run'    => 'run-import',
        // Edit reuses the wizard bundle; CreateImportPage switches on the mount point.
        'flux-importer_page_flux-importer-edit'   => 'create-import',
    ];
```

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit --filter AssetEnqueuerTest` → PASS

- [ ] **Step 5: Commit**

Message: `feat(slice-m): serve the wizard bundle on the edit screen`

---

## Task 5: container wiring

**Files:**
- Modify: `src/Plugin.php`
- Test: `tests/Unit/PluginTest.php` (or wherever container entries are asserted — follow the existing pattern for `RunImportPageController`)

- [ ] **Step 1: Write the failing test**

`PluginTest` resolves through `Plugin::getInstance()->container()` and asserts with `assertInstanceOf`. Add to `tests/Unit/PluginTest.php`:

```php
    public function test_container_provides_the_edit_page_controller(): void
    {
        $c = Plugin::getInstance()->container();

        self::assertInstanceOf(
            \FluxImporter\Admin\EditImportPageController::class,
            $c->get(\FluxImporter\Admin\EditImportPageController::class),
        );
    }
```

- [ ] **Step 2: Run and watch it fail**

Expected: the container has no entry for `EditImportPageController`.

- [ ] **Step 3: Implement**

In `src/Plugin.php`, next to the `RunImportPageController` entry (around line 413):

```php
        $this->container->set(
            \FluxImporter\Admin\EditImportPageController::class,
            static fn (): \FluxImporter\Admin\EditImportPageController
                => new \FluxImporter\Admin\EditImportPageController(),
        );
```

and add the fourth argument to the `MenuRegistrar` factory (around line 418):

```php
                    $c->get(\FluxImporter\Admin\RunImportPageController::class),
                    $c->get(\FluxImporter\Admin\EditImportPageController::class),
```

The surrounding entries all use `$this->container->set( <class>, <static fn> )`; match that shape.

- [ ] **Step 4: Verify green**

Run: `./vendor/bin/phpunit` → all green
Run: `./vendor/bin/phpstan analyse` → `[OK]`
Run: `./vendor/bin/phpcs` → clean

- [ ] **Step 5: Commit**

Message: `feat(slice-m): wire the edit page into the container`

---

## Task 6: move `toValidationList` to shared

Both the publish gate and the edit save need it. Slice L's import must keep working.

**Files:**
- Create: `assets/admin/js/shared/toValidationList.js`
- Modify: `assets/admin/js/run-import/hooks/useImportRun.js`
- Test: `assets/admin/js/__tests__/toValidationList.test.js` *(new)*

- [ ] **Step 1: Write the failing test**

```js
import { toValidationList } from '../shared/toValidationList.js';

describe( 'toValidationList', () => {
	it( 'renders the field-keyed object the server actually sends', () => {
		expect(
			toValidationList( { unique_field: 'required', post_type: 'required' } )
		).toEqual( [ 'unique_field: required', 'post_type: required' ] );
	} );

	it( 'passes an array of reasons through as strings', () => {
		expect( toValidationList( [ 'a', 2 ] ) ).toEqual( [ 'a', '2' ] );
	} );

	it( 'returns an empty list for null and undefined', () => {
		expect( toValidationList( null ) ).toEqual( [] );
		expect( toValidationList( undefined ) ).toEqual( [] );
	} );
} );
```

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest toValidationList`
Expected: `Cannot find module '../shared/toValidationList.js'`

- [ ] **Step 3: Implement**

`assets/admin/js/shared/toValidationList.js`:

```js
/**
 * Normalises the validation payload the REST API returns on a 422.
 *
 * ImporterValidator::validateForPublish() returns a field-keyed map, so `errors`
 * arrives as a JSON object, not a list. Arrays are still accepted because other
 * endpoints send plain reason lists.
 *
 * @param {Object|Array|null} errors Raw `data.errors` from the response.
 * @return {string[]} One human-readable line per problem.
 */
export function toValidationList( errors ) {
	if ( Array.isArray( errors ) ) {
		return errors.map( ( reason ) => String( reason ) );
	}
	if ( errors && 'object' === typeof errors ) {
		return Object.entries( errors ).map(
			( [ field, reason ] ) => `${ field }: ${ reason }`
		);
	}
	return [];
}
```

In `useImportRun.js`, delete the local definition and re-export so existing importers are untouched:

```js
import { toValidationList } from '../../shared/toValidationList.js';

export { toValidationList };
```

- [ ] **Step 4: Verify green**

Run: `npx jest toValidationList useImportRun` → PASS
Run: `npm test` → all green

- [ ] **Step 5: Commit**

Message: `refactor(slice-m): move toValidationList to shared`

---

## Task 7: move `readImporterId` to shared

**Files:**
- Create: `assets/admin/js/shared/readImporterId.js`
- Modify: `assets/admin/js/run-import/RunImportPage.jsx`
- Test: `assets/admin/js/__tests__/readImporterId.test.js` *(new)*

- [ ] **Step 1: Write the failing test**

```js
import { readImporterId } from '../shared/readImporterId.js';

describe( 'readImporterId', () => {
	const original = window.location;

	afterEach( () => {
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: original,
		} );
	} );

	function setSearch( search ) {
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: { search },
		} );
	}

	it( 'reads importer_id from the query string', () => {
		setSearch( '?page=flux-importer-edit&importer_id=abc-123' );
		expect( readImporterId() ).toBe( 'abc-123' );
	} );

	it( 'returns an empty string when absent', () => {
		setSearch( '?page=flux-importer-edit' );
		expect( readImporterId() ).toBe( '' );
	} );
} );
```

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest readImporterId`
Expected: module not found.

- [ ] **Step 3: Implement**

`assets/admin/js/shared/readImporterId.js`:

```js
/**
 * Reads the importer id the admin page was opened with.
 *
 * @return {string} The id, or an empty string when the page was opened without one.
 */
export function readImporterId() {
	return (
		new URLSearchParams( window.location.search ).get( 'importer_id' ) || ''
	);
}
```

In `RunImportPage.jsx`, delete the local `readImporterId` function and import it instead:

```js
import { readImporterId } from '../shared/readImporterId.js';
```

- [ ] **Step 4: Verify green**

Run: `npx jest readImporterId RunImportPage` → PASS

- [ ] **Step 5: Commit**

Message: `refactor(slice-m): move readImporterId to shared`

---

## Task 8: stop dropping reserved mapping keys

**This is the data-loss fix. The regression test must be red against current code.**

`MappingStep` declares eight `RESERVED_KEYS`. `mappingToRules()` skips all eight so none render as bogus rules, but `pickReservedFromMapping()` preserves only three — so `rulesToMapping( rules, reserved )` drops `filters`, `filter_logic`, `post_type`, `unique_field` and `importer_id` as soon as a rule changes.

**Files:**
- Modify: `assets/admin/js/create-import/steps/MappingStep.jsx`
- Test: `assets/admin/js/__tests__/MappingStep.test.jsx` (existing)

- [ ] **Step 1: Write the failing test**

`pickReservedFromMapping` is module-private, so drive it through the component: render `MappingStep` with a mapping that carries all eight reserved keys, change a rule, and assert the reserved keys survive in the emitted mapping.

```jsx
it( 'keeps every reserved key when a mapping rule changes', async () => {
	const updateMapping = jest.fn();
	const mapping = {
		title_source: 'name',
		content_template: '{{body}}',
		unique_fields: [ 'sku' ],
		filters: [ { field: 'category', operator: 'is', value: 'Lighting' } ],
		filter_logic: 'AND',
		post_type: 'post',
		unique_field: 'sku',
		importer_id: 'imp-1',
		sku: { field: 'meta:sku' },
	};

	render(
		<MappingStep
			sourceConfig={ { type: 'api', url: 'https://api.test/x' } }
			filters={ [] }
			filterLogic="AND"
			destinationType="post"
			postType="post"
			taxonomy=""
			mapping={ mapping }
			updateMapping={ updateMapping }
		/>
	);

	await userEvent.click(
		screen.getByRole( 'button', { name: /add mapping/i } )
	);

	expect( updateMapping ).toHaveBeenCalled();
	const next = updateMapping.mock.calls.at( -1 )[ 0 ];
	expect( next.filters ).toEqual( mapping.filters );
	expect( next.filter_logic ).toBe( 'AND' );
	expect( next.post_type ).toBe( 'post' );
	expect( next.unique_field ).toBe( 'sku' );
	expect( next.importer_id ).toBe( 'imp-1' );
	expect( next.title_source ).toBe( 'name' );
	expect( next.content_template ).toBe( '{{body}}' );
	expect( next.unique_fields ).toEqual( [ 'sku' ] );
} );
```

Match the existing file's imports and render helpers. If "Add mapping" does not itself emit, use whichever interaction the existing tests use to trigger `updateMapping`.

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest MappingStep`
Expected: `expect(received).toEqual(expected)` on `next.filters` — received `undefined`. **Confirm the failure names the dropped keys; that is the bug.**

- [ ] **Step 3: Implement**

Replace `pickReservedFromMapping` with one driven by the same `RESERVED_KEYS` set that `mappingToRules` uses, so the two can never disagree again:

```js
/**
 * Pulls the reserved keys out of a mapping so rulesToMapping() can put them back.
 *
 * Driven by RESERVED_KEYS rather than a hand-written list: mappingToRules() skips
 * every reserved key, so anything this misses is silently dropped the next time a
 * rule changes — which in the edit flow means losing the user's filters.
 *
 * @param {Object} mapping Stored field mapping.
 * @return {Object} Just the reserved entries that are present.
 */
function pickReservedFromMapping( mapping ) {
	const out = {};
	if ( ! mapping || typeof mapping !== 'object' ) {
		return out;
	}
	RESERVED_KEYS.forEach( ( key ) => {
		if ( undefined !== mapping[ key ] ) {
			out[ key ] = mapping[ key ];
		}
	} );
	return out;
}
```

- [ ] **Step 4: Verify green**

Run: `npx jest MappingStep` → PASS
Run: `npm test` → all green

- [ ] **Step 5: Verify the test is not vacuous**

Temporarily restore the three-key version, re-run, confirm the new test fails, then restore the fix. Record the observed failure in the commit body.

- [ ] **Step 6: Commit**

Message: `fix(slice-m): stop dropping reserved keys from the field mapping`

---

## Task 9: `useImporterDraft`

**Files:**
- Create: `assets/admin/js/create-import/hooks/useImporterDraft.js`
- Test: `assets/admin/js/__tests__/useImporterDraft.test.js` *(new)*

Phases: `loading → ready | not_found | error`. Returns `{ phase, seed, error, reload }`.

- [ ] **Step 1: Write the failing tests**

Cover: a successful load produces a seed with `sourceConfig.type` merged from `source_type`; `filters` and `filter_logic` are lifted out of `field_mapping` and the rest becomes `mapping`; `settings.taxonomy` becomes `taxonomy`; a 404 yields `not_found`; any other failure yields `error`; unmounting mid-flight sets no state (assert `restClient.get` is called exactly once and no act() warning path — follow the observable-assertion pattern from `useImportRun.test.js`, not a `console.error` spy).

```js
import { renderHook, waitFor } from '@testing-library/react';
import { useImporterDraft } from '../create-import/hooks/useImporterDraft.js';
import { restClient } from '../shared/restClient.js';

jest.mock( '../shared/restClient.js', () => ( {
	restClient: { get: jest.fn() },
} ) );

const ROW = {
	id: 'imp-1',
	name: 'Products',
	description: 'from the feed',
	status: 'published',
	source_type: 'api',
	source_config: { url: 'https://api.test/x' },
	entity_type: 'post',
	post_type: 'post',
	settings: { taxonomy: '' },
	field_mapping: {
		title_source: 'name',
		unique_fields: [ 'sku' ],
		filters: [ { field: 'category', operator: 'is', value: 'Lighting' } ],
		filter_logic: 'OR',
		sku: { field: 'meta:sku' },
	},
};

describe( 'useImporterDraft', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'merges source_type back into sourceConfig', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( result.current.seed.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://api.test/x',
		} );
	} );

	it( 'lifts filters out of the field mapping', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( result.current.seed.filters ).toEqual( ROW.field_mapping.filters );
		expect( result.current.seed.filterLogic ).toBe( 'OR' );
		expect( result.current.seed.mapping.filters ).toBeUndefined();
		expect( result.current.seed.mapping.filter_logic ).toBeUndefined();
		expect( result.current.seed.mapping.sku ).toEqual( { field: 'meta:sku' } );
		expect( result.current.seed.mapping.title_source ).toBe( 'name' );
	} );

	it( 'reports not_found for a 404', async () => {
		restClient.get.mockRejectedValue( { code: 'not_found', status: 404 } );
		const { result } = renderHook( () => useImporterDraft( 'gone' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'not_found' ) );
	} );

	it( 'reports error for anything else', async () => {
		restClient.get.mockRejectedValue( { code: 'server_error', status: 500 } );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'error' ) );
		expect( result.current.error ).toEqual( { code: 'server_error', status: 500 } );
	} );

	it( 'does not fetch without an id', async () => {
		const { result } = renderHook( () => useImporterDraft( '' ) );

		expect( restClient.get ).not.toHaveBeenCalled();
		expect( result.current.phase ).toBe( 'not_found' );
	} );

	it( 'fetches once even if the caller unmounts immediately', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { unmount } = renderHook( () => useImporterDraft( 'imp-1' ) );
		unmount();

		await waitFor( () => expect( restClient.get ).toHaveBeenCalledTimes( 1 ) );
	} );
} );
```

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest useImporterDraft`
Expected: module not found.

- [ ] **Step 3: Implement**

```js
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

export const DRAFT_PHASES = {
	LOADING: 'loading',
	READY: 'ready',
	NOT_FOUND: 'not_found',
	ERROR: 'error',
};

/**
 * Turns a stored importer row into wizard state.
 *
 * Two things the row does not store the way the wizard holds them: the source type
 * lives in its own column rather than inside source_config, and the filters live
 * inside field_mapping. Both have to be moved back or Step 2 falls through to its
 * unsupported-type branch and Step 3 comes up empty.
 *
 * @param {Object} row Importer row from the REST API.
 * @return {Object} Seed for useCreateImport.
 */
export function seedFromRow( row ) {
	const sourceConfig = {
		...( row.source_config && 'object' === typeof row.source_config
			? row.source_config
			: {} ),
		type: row.source_type || '',
	};

	const stored =
		row.field_mapping && 'object' === typeof row.field_mapping
			? row.field_mapping
			: {};
	const { filters, filter_logic: filterLogic, ...mapping } = stored;

	const settings =
		row.settings && 'object' === typeof row.settings ? row.settings : {};

	return {
		name: row.name || '',
		description: row.description || '',
		status: row.status || 'draft',
		sourceConfig,
		filters: Array.isArray( filters ) ? filters : [],
		filterLogic: filterLogic || 'AND',
		mapping,
		destinationType: row.entity_type || 'post',
		postType: row.post_type || '',
		taxonomy: settings.taxonomy || '',
	};
}

export function useImporterDraft( importerId ) {
	const [ phase, setPhase ] = useState(
		importerId ? DRAFT_PHASES.LOADING : DRAFT_PHASES.NOT_FOUND
	);
	const [ seed, setSeed ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	useEffect( () => {
		if ( ! importerId ) {
			setPhase( DRAFT_PHASES.NOT_FOUND );
			return;
		}
		setPhase( DRAFT_PHASES.LOADING );
		setError( null );

		restClient
			.get( `importers/${ importerId }` )
			.then( ( row ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setSeed( seedFromRow( row || {} ) );
				setPhase( DRAFT_PHASES.READY );
			} )
			.catch( ( err ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setError( err );
				setPhase(
					404 === err?.status || 'not_found' === err?.code
						? DRAFT_PHASES.NOT_FOUND
						: DRAFT_PHASES.ERROR
				);
			} );
	}, [ importerId, attempt ] );

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	return { phase, seed, error, reload };
}
```

- [ ] **Step 4: Verify green**

Run: `npx jest useImporterDraft` → PASS

- [ ] **Step 5: Commit**

Message: `feat(slice-m): add useImporterDraft`

---

## Task 10: seed `useCreateImport` and add `saveChanges`

**Files:**
- Modify: `assets/admin/js/create-import/hooks/useCreateImport.js`
- Test: `assets/admin/js/__tests__/useCreateImport.test.js` (existing)

- [ ] **Step 1: Write the failing tests**

```js
it( 'starts from a seed when one is given', () => {
	const { result } = renderHook( () =>
		useCreateImport( {
			name: 'Products',
			status: 'published',
			sourceConfig: { type: 'api', url: 'https://api.test/x' },
			filters: [ { field: 'a', operator: 'is', value: 'b' } ],
			filterLogic: 'OR',
			mapping: { sku: { field: 'meta:sku' } },
			destinationType: 'post',
			postType: 'post',
			taxonomy: '',
			description: '',
		} )
	);

	expect( result.current.name ).toBe( 'Products' );
	expect( result.current.status ).toBe( 'published' );
	expect( result.current.sourceConfig.type ).toBe( 'api' );
	expect( result.current.filterLogic ).toBe( 'OR' );
} );

it( 'saveChanges PATCHes the importer and leaves status alone', async () => {
	restClient.patch.mockResolvedValue( { id: 'imp-1' } );
	const { result } = renderHook( () =>
		useCreateImport( { name: 'Products', status: 'published' }, 'imp-1' )
	);

	await act( async () => {
		await result.current.saveChanges();
	} );

	expect( restClient.patch ).toHaveBeenCalledTimes( 1 );
	const [ path, payload ] = restClient.patch.mock.calls[ 0 ];
	expect( path ).toBe( 'importers/imp-1' );
	expect( payload ).not.toHaveProperty( 'status' );
	expect( payload.name ).toBe( 'Products' );
} );

it( 'surfaces a 422 from saveChanges as validation errors', async () => {
	restClient.patch.mockRejectedValue( {
		code: 'validation_failed',
		status: 422,
		data: { errors: { unique_field: 'required' } },
	} );
	const { result } = renderHook( () =>
		useCreateImport( { name: 'Products' }, 'imp-1' )
	);

	await act( async () => {
		await expect( result.current.saveChanges() ).rejects.toBeDefined();
	} );

	expect( result.current.validationErrors ).toEqual( [
		'unique_field: required',
	] );
} );
```

Add `patch: jest.fn()` to the existing `restClient` mock in that file.

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest useCreateImport`
Expected: `result.current.name` is `''` (seed ignored) and `saveChanges is not a function`.

- [ ] **Step 3: Implement**

Signature becomes `useCreateImport( seed = null, importerId = '' )`. Initialise each piece of state from the seed, add `validationErrors`, and factor the payload out so both save verbs share it:

```js
import { useCallback, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';
import { toValidationList } from '../../shared/toValidationList.js';

const FIRST_STEP = 0;
const LAST_STEP = 4;

export function useCreateImport( seed = null, importerId = '' ) {
	const [ name, setName ] = useState( seed?.name ?? '' );
	const [ description, setDescription ] = useState( seed?.description ?? '' );
	const [ currentStep, setCurrentStep ] = useState( FIRST_STEP );
	const [ status ] = useState( seed?.status ?? 'draft' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ sourceConfig, setSourceConfig ] = useState(
		seed?.sourceConfig ?? { type: '' }
	);
	const [ destinationType, setDestinationType ] = useState(
		seed?.destinationType ?? ''
	);
	const [ postType, setPostType ] = useState( seed?.postType ?? '' );
	const [ taxonomy, setTaxonomy ] = useState( seed?.taxonomy ?? '' );
	const [ filters, setFilters ] = useState( seed?.filters ?? [] );
	const [ filterLogic, setFilterLogic ] = useState( seed?.filterLogic ?? 'AND' );
	const [ mapping, setMapping ] = useState( seed?.mapping ?? {} );
```

Keep `goToStep`, `setSourceType`, `updateSourceConfig`, `updateFilters`, `updateMapping` exactly as they are. Then:

```js
	const buildPayload = useCallback( () => {
		const entityType = destinationType || 'post';
		return {
			name,
			description,
			source_type: sourceConfig.type || '',
			source_config: sourceConfig,
			entity_type: entityType,
			post_type: 'post' === entityType ? postType || '' : '',
			field_mapping: {
				...( mapping !== null && typeof mapping === 'object' ? mapping : {} ),
				filters,
				filter_logic: filterLogic,
			},
			settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
		};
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

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		setValidationErrors( [] );
		try {
			// unique_field is the legacy singular column; identity now travels in
			// field_mapping.unique_fields and UniqueFieldResolver prefers it.
			const created = await restClient.post( 'importers', {
				...buildPayload(),
				status: 'draft',
				unique_field: '',
			} );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ buildPayload ] );

	/**
	 * Saves an existing importer. status is deliberately absent from the payload:
	 * update() re-validates a published row and never changes status itself, so a
	 * published importer stays published and an edit cannot silently unpublish it.
	 */
	const saveChanges = useCallback( async () => {
		if ( ! importerId ) {
			return null;
		}
		setIsSaving( true );
		setError( null );
		setValidationErrors( [] );
		try {
			const saved = await restClient.patch(
				`importers/${ importerId }`,
				buildPayload()
			);
			return saved?.id ?? importerId;
		} catch ( err ) {
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ buildPayload, importerId ] );
```

Add `validationErrors` and `saveChanges` to the returned object, keeping every existing key.

If `restClient` has no `patch` method, add one next to `post` following the file's existing shape, and cover it in `restClient.test.js`.

- [ ] **Step 4: Verify green**

Run: `npx jest useCreateImport restClient` → PASS
Run: `npm test` → all green (`CreateImportPage.test.jsx` still calls `useCreateImport()` with no args — the defaults must keep that working)

- [ ] **Step 5: Commit**

Message: `feat(slice-m): seed the wizard and add saveChanges`

---

## Task 11: `PageHeader` edit mode

**Files:**
- Modify: `assets/admin/js/create-import/components/PageHeader.jsx`
- Test: `assets/admin/js/__tests__/PageHeader.test.jsx` (existing or new)

- [ ] **Step 1: Write the failing tests**

```jsx
it( 'offers "Save changes" in edit mode', () => {
	render(
		<PageHeader
			name="Products"
			description=""
			status="published"
			isSaving={ false }
			isEditing
			validationErrors={ [] }
			onNameChange={ () => {} }
			onDescriptionChange={ () => {} }
			onSave={ () => {} }
		/>
	);

	expect(
		screen.getByRole( 'button', { name: 'Save changes' } )
	).toBeInTheDocument();
	expect( screen.queryByRole( 'button', { name: 'Save as draft' } ) ).toBeNull();
} );

it( 'lists validation errors returned by the server', () => {
	render(
		<PageHeader
			name="Products"
			description=""
			status="published"
			isSaving={ false }
			isEditing
			validationErrors={ [ 'unique_field: required', 'post_type: required' ] }
			onNameChange={ () => {} }
			onDescriptionChange={ () => {} }
			onSave={ () => {} }
		/>
	);

	const alert = screen.getByRole( 'alert' );
	expect( alert ).toHaveTextContent( 'unique_field: required' );
	expect( alert ).toHaveTextContent( 'post_type: required' );
} );
```

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest PageHeader`
Expected: no "Save changes" button; no element with role `alert`.

- [ ] **Step 3: Implement**

Rename the save prop to `onSave` (update `CreateImportPage` in Task 12), add `isEditing` and `validationErrors`, and render the list. Keep `Save & run` disabled as it is today.

```jsx
export function PageHeader( {
	name,
	description,
	status,
	isSaving,
	isEditing = false,
	validationErrors = [],
	onNameChange,
	onDescriptionChange,
	onSave,
} ) {
	const canSave = name.trim().length > 0 && ! isSaving;
	const saveLabel = isEditing
		? __( 'Save changes', 'flux-importer' )
		: __( 'Save as draft', 'flux-importer' );
```

and inside the header, above the button row:

```jsx
			{ validationErrors.length > 0 && (
				<div
					role="alert"
					className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					<p className="mb-1 font-medium">
						{ __( 'Fix these before saving:', 'flux-importer' ) }
					</p>
					<ul className="list-inside list-disc">
						{ validationErrors.map( ( line ) => (
							<li key={ line }>{ line }</li>
						) ) }
					</ul>
				</div>
			) }
```

with the save button becoming:

```jsx
				<button
					type="button"
					onClick={ onSave }
					disabled={ ! canSave }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white disabled:opacity-50"
				>
					{ isSaving ? __( 'Saving…', 'flux-importer' ) : saveLabel }
				</button>
```

- [ ] **Step 4: Verify green**

Run: `npx jest PageHeader` → PASS

- [ ] **Step 5: Commit**

Message: `feat(slice-m): add edit mode and a validation list to PageHeader`

---

## Task 12: wire the page and mount on both roots

**Files:**
- Modify: `assets/admin/js/create-import/CreateImportPage.jsx`
- Modify: `assets/admin/js/create-import/index.js`
- Test: `assets/admin/js/__tests__/CreateImportPage.test.jsx` (existing)

- [ ] **Step 1: Write the failing tests**

Cover: with no `importerId` the wizard renders as today; with one it shows a loading state, then the wizard seeded from the row; a 404 renders the not-found message and the picker; another failure renders a Retry; saving in edit mode calls `saveChanges` and not `saveAsDraft`.

```jsx
it( 'shows a loading state before the importer arrives', () => {
	restClient.get.mockReturnValue( new Promise( () => {} ) );
	render( <CreateImportPage importerId="imp-1" /> );

	expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	expect( screen.queryByLabelText( 'Importer name' ) ).toBeNull();
} );

it( 'seeds the wizard from the loaded importer', async () => {
	restClient.get.mockResolvedValue( ROW );
	render( <CreateImportPage importerId="imp-1" /> );

	expect( await screen.findByDisplayValue( 'Products' ) ).toBeInTheDocument();
} );

it( 'explains a missing importer instead of dead-ending', async () => {
	restClient.get.mockRejectedValue( { code: 'not_found', status: 404 } );
	render( <CreateImportPage importerId="gone" /> );

	expect(
		await screen.findByText( /no longer exists/i )
	).toBeInTheDocument();
} );
```

- [ ] **Step 2: Run and watch it fail**

Run: `npx jest CreateImportPage`
Expected: the component ignores `importerId` and renders the empty wizard immediately.

- [ ] **Step 3: Implement**

Add the imports first:

```js
import {
	DRAFT_PHASES,
	useImporterDraft,
} from './hooks/useImporterDraft.js';
```

```jsx
export function CreateImportPage( { importerId = '' } ) {
	const isEditing = '' !== importerId;
	const draft = useImporterDraft( importerId );

	if ( isEditing && DRAFT_PHASES.LOADING === draft.phase ) {
		return (
			<div className="p-6">
				<p className="text-gray-600">
					{ __( 'Loading importer…', 'flux-importer' ) }
				</p>
			</div>
		);
	}

	if ( isEditing && DRAFT_PHASES.NOT_FOUND === draft.phase ) {
		return (
			<div className="p-6">
				<p role="alert" className="mb-3 text-gray-800">
					{ __( 'That importer no longer exists.', 'flux-importer' ) }
				</p>
				<a
					href="admin.php?page=flux-importer"
					className="text-blue-600 hover:underline"
				>
					{ __( 'Back to all importers', 'flux-importer' ) }
				</a>
			</div>
		);
	}

	if ( isEditing && DRAFT_PHASES.ERROR === draft.phase ) {
		return (
			<div className="p-6">
				<p role="alert" className="mb-3 text-red-700">
					{ draft.error?.message ??
						__( 'Could not load this importer.', 'flux-importer' ) }
				</p>
				<button
					type="button"
					onClick={ draft.reload }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white"
				>
					{ __( 'Retry', 'flux-importer' ) }
				</button>
			</div>
		);
	}

	return (
		<WizardScreen
			importerId={ importerId }
			isEditing={ isEditing }
			seed={ draft.seed }
		/>
	);
}
```

`WizardScreen` holds everything the current `CreateImportPage` body does, calling `useCreateImport( seed, importerId )`. It must be a separate component so the hook is never called before the seed exists — mounting the wizard first and repopulating it later would flash the wrong step. `handleSave` picks the verb:

```jsx
	const handleSave = async () => {
		try {
			if ( isEditing ) {
				await wizard.saveChanges();
				return;
			}
			const id = await wizard.saveAsDraft();
			if ( id ) {
				window.location.href =
					'admin.php?page=flux-importer&created=' + encodeURIComponent( id );
			}
		} catch ( err ) {
			// Surfaced through wizard.error / wizard.validationErrors.
		}
	};
```

`index.js` mounts on whichever root is present:

```js
import { createRoot } from '@wordpress/element';
import { CreateImportPage } from './CreateImportPage.jsx';
import { readImporterId } from '../shared/readImporterId.js';
import '../../css/create-import.css';

const createRootEl = document.getElementById( 'flux-importer-create' );
if ( createRootEl ) {
	createRoot( createRootEl ).render( <CreateImportPage /> );
}

const editRootEl = document.getElementById( 'flux-importer-edit' );
if ( editRootEl ) {
	createRoot( editRootEl ).render(
		<CreateImportPage importerId={ readImporterId() } />
	);
}
```

- [ ] **Step 4: Verify green**

Run: `npm test` → all green
Run: `npm run lint:js && npm run lint:css` → silent
Run: `npm run build` → succeeds

- [ ] **Step 5: Commit**

Message: `feat(slice-m): load and save an existing importer from the wizard`

---

## Task 13: browser round-trip

The unit tests cannot prove the reserved-key fix survives a real save/reload. Extend the Playwright walk used for the Slice L verification.

**Files:**
- Modify: the e2e script (create → edit → save → reload)

- [ ] **Step 1: Extend the walk**

After the existing create-and-run flow, add: open the row's **Edit** link; assert the wizard is seeded (name matches, Step 1 shows the source selected, Step 3 lists the filters that were saved); change the name; add a filter; click **Save changes**; reload the page; assert the new name *and* the filter are both still there.

- [ ] **Step 2: Run it**

Setup, verbatim, from the Slice L verification:

```bash
# link the plugin, swap the conflicting predecessor out
ln -sfn /home/dan/Code/misc/fluximporter \
  /home/dan/Code/wordpress/test/wp-content/plugins/flux-importer-dev
cd /home/dan/Code/wordpress/test
wp plugin deactivate flux-importer && wp plugin activate flux-importer-dev
wp user create e2ebot e2ebot@test.test --role=administrator --user_pass='E2eBot!Pass123'

# chromium needs a libasound copy and a host mapping; no sudo, no /etc/hosts edit
LD_LIBRARY_PATH=<dir containing libasound.so.2> node run.mjs
```

Chromium launch options: `executablePath` at
`~/.cache/ms-playwright/chromium_headless_shell-1234/chrome-headless-shell-linux64/chrome-headless-shell`,
`args: [ '--host-resolver-rules=MAP test.test 127.0.0.1' ]`, context `ignoreHTTPSErrors: true`.

**Scope every locator to `#flux-importer-create` / `#flux-importer-edit` / `#flux-importer-main`.** Unscoped text matches hit the WordPress admin sidebar — `text=Post` navigates to the posts list and silently invalidates the rest of the run.

- [ ] **Step 3: Restore the environment**

```bash
cd /home/dan/Code/wordpress/test
wp plugin deactivate flux-importer-dev && wp plugin activate flux-importer
rm -f wp-content/plugins/flux-importer-dev
wp user delete <id> --yes
```

Then delete the importers, posts, uploaded rows and files the run created, and confirm counts are zero.

- [ ] **Step 4: Commit**

Message: `test(slice-m): cover the edit round trip in the browser walk`

---

## Final review

- [ ] `composer test` — green; 40-seed random-order sweep — 0 failures
- [ ] `composer phpstan` — `[OK]`; `composer style:check` — clean
- [ ] `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build` — green
- [ ] `build/create-import.asset.php` still declares its dependencies; Tailwind `.flux-importer-app` scoping intact
- [ ] No commit contains `cat -n` prefixes: `git log main..HEAD --format=%B | grep -cE '^ *[0-9]+\t'` → `0`
- [ ] No attribution: `git log main..HEAD --format=%B | grep -ci "co-authored-by\|generated with"` → `0`
- [ ] Dispatch a whole-branch reviewer before opening the PR
