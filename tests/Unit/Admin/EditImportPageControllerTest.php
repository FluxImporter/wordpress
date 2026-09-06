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
