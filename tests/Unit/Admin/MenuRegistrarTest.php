<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\CreateImportPageController;
use FluxImporter\Admin\EditImportPageController;
use FluxImporter\Admin\ImportsPageController;
use FluxImporter\Admin\MenuRegistrar;
use FluxImporter\Admin\RunImportPageController;
use FluxImporter\Admin\SettingsPageController;
use PHPUnit\Framework\TestCase;

final class MenuRegistrarTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_register_invokes_add_menu_page_with_expected_args(): void
    {
        $main   = new ImportsPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $edit   = new EditImportPageController();
        $settings = new SettingsPageController();
        $registrar = new MenuRegistrar($main, $create, $run, $edit, $settings);

        $registrar->register();

        self::assertArrayHasKey('add_menu_page', $GLOBALS['wp_test_calls']);
        $call = $GLOBALS['wp_test_calls']['add_menu_page'][0];

        self::assertSame('Imports', $call['page_title']);
        self::assertSame('Flux Importer', $call['menu_title']);
        self::assertSame('manage_options', $call['capability']);
        self::assertSame('flux-importer', $call['menu_slug']);
        self::assertSame('dashicons-download', $call['icon_url']);
        self::assertSame(25, $call['position']);
        self::assertSame([$main, 'render'], $call['callback']);
    }

    public function test_register_names_the_first_submenu_imports(): void
    {
        $imports = new ImportsPageController();
        (new MenuRegistrar(
            $imports,
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        ))->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][0];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Imports', $submenu['page_title']);
        self::assertSame('Imports', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer', $submenu['menu_slug']);
        self::assertSame([$imports, 'render'], $submenu['callback']);
    }

    public function test_register_invokes_add_submenu_page_for_wizard(): void
    {
        $main   = new ImportsPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $edit   = new EditImportPageController();
        $settings = new SettingsPageController();
        $registrar = new MenuRegistrar($main, $create, $run, $edit, $settings);

        $registrar->register();

        self::assertArrayHasKey('add_submenu_page', $GLOBALS['wp_test_calls']);
        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][1];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Create Import', $submenu['page_title']);
        self::assertSame('Create Import', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-create', $submenu['menu_slug']);
        self::assertSame([$create, 'render'], $submenu['callback']);
    }

    public function test_register_invokes_add_submenu_page_for_run(): void
    {
        $main   = new ImportsPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $edit   = new EditImportPageController();
        $settings = new SettingsPageController();
        $registrar = new MenuRegistrar($main, $create, $run, $edit, $settings);

        $registrar->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][2];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Run Import', $submenu['page_title']);
        self::assertSame('Run Import', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-run', $submenu['menu_slug']);
        self::assertSame([$run, 'render'], $submenu['callback']);
    }

    public function test_register_adds_the_edit_page(): void
    {
        $main   = new ImportsPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $edit   = new EditImportPageController();
        $settings = new SettingsPageController();
        (new MenuRegistrar($main, $create, $run, $edit, $settings))->register();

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

    public function test_register_does_not_remove_the_edit_page_yet(): void
    {
        // remove_submenu_page() during admin_menu does not merely hide the page: it
        // empties $submenu, and user_can_access_admin_page() derives the hookname it
        // looks up in $_registered_pages from $submenu. Removing this early makes the
        // page answer 403. Verified in a browser against a real install.
        (new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        ))->register();

        self::assertArrayNotHasKey('remove_submenu_page', $GLOBALS['wp_test_calls']);
    }

    public function test_register_defers_hiding_the_edit_page_to_admin_head(): void
    {
        $registrar = new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        );
        $registrar->register();

        $hooks = array_column($GLOBALS['wp_test_calls']['add_action'], 'hook');
        self::assertContains('admin_head', $hooks);

        $call = array_values(array_filter(
            $GLOBALS['wp_test_calls']['add_action'],
            static fn (array $c): bool => 'admin_head' === $c['hook'],
        ))[0];
        self::assertSame([$registrar, 'hideEditFromMenu'], $call['callback']);
    }

    public function test_hide_edit_from_menu_removes_only_the_edit_page(): void
    {
        $registrar = new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        );

        $registrar->hideEditFromMenu();

        self::assertSame(
            [['menu_slug' => 'flux-importer', 'submenu_slug' => 'flux-importer-edit']],
            $GLOBALS['wp_test_calls']['remove_submenu_page'],
        );
    }

    public function test_create_and_run_pages_stay_visible(): void
    {
        $registrar = new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        );
        $registrar->register();
        $registrar->hideEditFromMenu();

        $removed = array_column($GLOBALS['wp_test_calls']['remove_submenu_page'], 'submenu_slug');
        self::assertNotContains('flux-importer-create', $removed);
        self::assertNotContains('flux-importer-run', $removed);
    }

    public function test_register_adds_settings_after_run_import(): void
    {
        $settings = new SettingsPageController();
        (new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            $settings,
        ))->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][3];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Settings', $submenu['page_title']);
        self::assertSame('Settings', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-settings', $submenu['menu_slug']);
        self::assertSame([$settings, 'render'], $submenu['callback']);
    }

    public function test_settings_stays_visible_when_edit_is_hidden(): void
    {
        $registrar = new MenuRegistrar(
            new ImportsPageController(),
            new CreateImportPageController(),
            new RunImportPageController(),
            new EditImportPageController(),
            new SettingsPageController(),
        );
        $registrar->register();
        $registrar->hideEditFromMenu();

        $removed = array_column($GLOBALS['wp_test_calls']['remove_submenu_page'], 'submenu_slug');
        self::assertNotContains('flux-importer-settings', $removed);
    }
}
