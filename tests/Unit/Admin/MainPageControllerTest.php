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
