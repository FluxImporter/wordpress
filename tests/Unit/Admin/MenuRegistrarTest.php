<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\CreateImportPageController;
use FluxImporter\Admin\MainPageController;
use FluxImporter\Admin\MenuRegistrar;
use FluxImporter\Admin\RunImportPageController;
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
        $run    = new RunImportPageController();
        $registrar = new MenuRegistrar($main, $create, $run);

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
        $run    = new RunImportPageController();
        $registrar = new MenuRegistrar($main, $create, $run);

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

    public function test_register_invokes_add_submenu_page_for_run(): void
    {
        $main   = new MainPageController();
        $create = new CreateImportPageController();
        $run    = new RunImportPageController();
        $registrar = new MenuRegistrar($main, $create, $run);

        $registrar->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][1];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Run Import', $submenu['page_title']);
        self::assertSame('Run Import', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-run', $submenu['menu_slug']);
        self::assertSame([$run, 'render'], $submenu['callback']);
    }
}
