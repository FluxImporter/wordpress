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
