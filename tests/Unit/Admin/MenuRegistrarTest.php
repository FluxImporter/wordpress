<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\ImportsPageController;
use FluxImporter\Admin\MenuRegistrar;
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
        $main = new ImportsPageController();
        (new MenuRegistrar($main, new SettingsPageController()))->register();

        self::assertArrayHasKey('add_menu_page', $GLOBALS['wp_test_calls']);
        $call = $GLOBALS['wp_test_calls']['add_menu_page'][0];

        self::assertSame('Imports', $call['page_title']);
        self::assertSame('Flux Importer', $call['menu_title']);
        self::assertSame('manage_options', $call['capability']);
        self::assertSame('flux-importer', $call['menu_slug']);
        self::assertSame('dashicons-download', $call['icon_url']);
        self::assertNull($call['position'], 'no position: WordPress lists the menu after its own items');
        self::assertSame([$main, 'render'], $call['callback']);
    }

    public function test_register_names_the_first_submenu_imports(): void
    {
        $imports = new ImportsPageController();
        (new MenuRegistrar($imports, new SettingsPageController()))->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][0];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Imports', $submenu['page_title']);
        self::assertSame('Imports', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer', $submenu['menu_slug']);
        self::assertSame([$imports, 'render'], $submenu['callback']);
    }

    public function test_register_adds_settings_after_imports(): void
    {
        $settings = new SettingsPageController();
        (new MenuRegistrar(new ImportsPageController(), $settings))->register();

        $submenu = $GLOBALS['wp_test_calls']['add_submenu_page'][1];

        self::assertSame('flux-importer', $submenu['parent_slug']);
        self::assertSame('Settings', $submenu['page_title']);
        self::assertSame('Settings', $submenu['menu_title']);
        self::assertSame('manage_options', $submenu['capability']);
        self::assertSame('flux-importer-settings', $submenu['menu_slug']);
        self::assertSame([$settings, 'render'], $submenu['callback']);
    }

    public function test_the_retired_screens_are_gone(): void
    {
        (new MenuRegistrar(new ImportsPageController(), new SettingsPageController()))->register();

        $slugs = array_column($GLOBALS['wp_test_calls']['add_submenu_page'], 'menu_slug');
        self::assertSame(['flux-importer', 'flux-importer-settings'], $slugs);
        self::assertArrayNotHasKey('remove_submenu_page', $GLOBALS['wp_test_calls']);
    }
}
