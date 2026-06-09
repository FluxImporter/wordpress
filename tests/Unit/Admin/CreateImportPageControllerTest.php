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
