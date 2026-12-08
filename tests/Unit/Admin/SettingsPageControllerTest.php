<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\SettingsPageController;
use PHPUnit\Framework\TestCase;

final class SettingsPageControllerTest extends TestCase
{
    private function render(): string
    {
        ob_start();
        (new SettingsPageController())->render();
        return (string) ob_get_clean();
    }

    public function test_render_outputs_the_settings_mount_point(): void
    {
        self::assertStringContainsString('id="flux-importer-settings"', $this->render());
    }

    public function test_render_uses_the_native_wrap_and_heading_without_the_tailwind_scope(): void
    {
        $html = $this->render();

        self::assertStringContainsString('class="wrap flux-admin"', $html);
        self::assertStringContainsString('<h1 class="flux-admin__title">Settings</h1>', $html);
        self::assertStringContainsString('<hr class="wp-header-end">', $html);
        // Native components page: the Tailwind scope class must not wrap it.
        self::assertStringNotContainsString('flux-importer-app', $html);
    }

    public function test_render_includes_a_noscript_fallback(): void
    {
        self::assertStringContainsString('<noscript>', $this->render());
    }
}
