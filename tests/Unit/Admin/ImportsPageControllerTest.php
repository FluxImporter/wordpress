<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\ImportsPageController;
use PHPUnit\Framework\TestCase;

final class ImportsPageControllerTest extends TestCase
{
    public function test_render_outputs_the_imports_mount_point(): void
    {
        $html = $this->render();

        self::assertStringContainsString('<div class="wrap flux-admin">', $html);
        self::assertStringContainsString('id="flux-importer-imports"', $html);
    }

    public function test_render_marks_the_new_import_view(): void
    {
        self::assertStringContainsString('data-view="home"', $this->render());

        $_GET['view'] = 'new';
        try {
            self::assertStringContainsString('data-view="new"', $this->render());
            $_GET['view'] = '<script>';
            self::assertStringContainsString('data-view="home"', $this->render());
        } finally {
            unset($_GET['view']);
        }
    }

    public function test_render_does_not_use_the_tailwind_scope(): void
    {
        // The Imports home is native WordPress: the `.flux-importer-app` scope belongs
        // to the old screens' Tailwind bundle.
        self::assertStringNotContainsString('flux-importer-app', $this->render());
    }

    public function test_render_escapes_the_no_js_message(): void
    {
        self::assertMatchesRegularExpression('#<noscript>[^<]+</noscript>#', $this->render());
    }

    private function render(): string
    {
        ob_start();
        (new ImportsPageController())->render();
        return (string) ob_get_clean();
    }
}
