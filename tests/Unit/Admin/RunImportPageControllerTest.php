<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\RunImportPageController;
use PHPUnit\Framework\TestCase;

final class RunImportPageControllerTest extends TestCase
{
    public function test_render_outputs_the_run_mount_point(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('id="flux-importer-run"', $html);
    }

    public function test_render_wraps_output_in_the_tailwind_scope_class(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('class="wrap"', $html);
        self::assertStringContainsString('flux-importer-app', $html);
    }

    public function test_render_includes_a_noscript_fallback(): void
    {
        $controller = new RunImportPageController();

        ob_start();
        $controller->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<noscript>', $html);
    }
}
