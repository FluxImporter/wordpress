<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\AssetEnqueuer;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class AssetEnqueuerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
    }

    private function store(): SettingsStore
    {
        return new SettingsStore(new SettingsSchema());
    }

    public function test_enqueue_is_noop_on_other_screens(): void
    {
        $enqueuer = new AssetEnqueuer(buildDir: '/tmp/flux/build/', buildUrl: 'https://example.test/build/', settings: $this->store());

        $enqueuer->enqueue('edit.php');
        $enqueuer->enqueue('plugins.php');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);
    }

    public function test_imports_screen_loads_only_the_native_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];");
        file_put_contents($buildDir . 'imports.asset.php', "<?php return ['dependencies' => ['wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n'], 'version' => 'imp-v1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(1, $scripts);
        self::assertSame('flux-importer-imports', $scripts[0]['handle']);
        self::assertSame('https://example.test/build/imports.js', $scripts[0]['src']);
        self::assertContains('wp-api-fetch', $scripts[0]['deps']);
        self::assertNotContains('flux-importer-shared', $scripts[0]['deps']);
        self::assertSame('imp-v1', $scripts[0]['ver']);
        self::assertTrue($scripts[0]['in_footer']);

        // Core's component styles back the native controls; Tailwind's preflight never loads here.
        $styles = $GLOBALS['wp_test_calls']['wp_enqueue_style'];
        self::assertCount(1, $styles);
        self::assertSame('flux-importer-imports', $styles[0]['handle']);
        self::assertSame('https://example.test/build/imports.css', $styles[0]['src']);
        self::assertSame(['wp-components'], $styles[0]['deps']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports.asset.php');
        rmdir($buildDir);
    }

    public function test_imports_screen_loads_its_script_translations(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'imports.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $calls = $GLOBALS['wp_test_calls']['wp_set_script_translations'];
        self::assertCount(1, $calls);
        self::assertSame('flux-importer-imports', $calls[0]['handle']);
        self::assertSame('flux-importer', $calls[0]['domain']);

        unlink($buildDir . 'imports.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_localizes_flux_importer_main_with_expected_keys(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'imports.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-imports', $localize[0]['handle']);
        self::assertSame('fluxImporterMain', $localize[0]['object_name']);

        $data = $localize[0]['data'];
        self::assertSame('https://example.test/wp-json/flux-importer/v1/', $data['restUrl']);
        self::assertSame('test-nonce-wp_rest', $data['restNonce']);
        self::assertIsBool($data['isDev']);

        unlink($buildDir . 'imports.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_skips_silently_if_build_files_missing(): void
    {
        $enqueuer = new AssetEnqueuer(buildDir: '/tmp/nonexistent-flux-build/', buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
    }

    public function test_enqueue_loads_create_import_bundle_on_wizard_screen(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => ['wp-element', 'wp-i18n', 'flux-importer-shared'], 'version' => 'wiz-v1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(2, $scripts);
        self::assertSame('flux-importer-shared', $scripts[0]['handle']);
        self::assertSame('flux-importer-create-import', $scripts[1]['handle']);
        self::assertSame('https://example.test/build/create-import.js', $scripts[1]['src']);

        // The Imports home's entry is not loaded on the wizard screen.
        foreach ($scripts as $script) {
            self::assertNotSame('flux-importer-imports', $script['handle']);
        }

        // Localize lands on the create-import handle with the same fluxImporterMain global.
        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-create-import', $localize[0]['handle']);
        self::assertSame('fluxImporterMain', $localize[0]['object_name']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'create-import.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_does_not_load_create_import_on_imports_screen(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'imports.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        foreach ($scripts as $script) {
            self::assertNotSame('flux-importer-create-import', $script['handle']);
        }

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports.asset.php');
        unlink($buildDir . 'create-import.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_loads_run_import_bundle_on_run_screen(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'run-import.asset.php', "<?php return ['dependencies' => ['wp-element', 'wp-i18n', 'flux-importer-shared'], 'version' => 'run-v1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-run');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(2, $scripts);
        self::assertSame('flux-importer-shared', $scripts[0]['handle']);
        self::assertSame('flux-importer-run-import', $scripts[1]['handle']);
        self::assertSame('https://example.test/build/run-import.js', $scripts[1]['src']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'run-import.asset.php');
        rmdir($buildDir);
    }

    public function test_edit_screen_serves_the_create_import_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents(
            $buildDir . 'shared.asset.php',
            "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];",
        );
        file_put_contents(
            $buildDir . 'create-import.asset.php',
            "<?php return ['dependencies' => ['wp-element', 'flux-importer-shared'], 'version' => 'ci-v1'];",
        );

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-edit');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(2, $scripts);
        self::assertSame('flux-importer-shared', $scripts[0]['handle']);
        self::assertSame('flux-importer-create-import', $scripts[1]['handle']);
        self::assertSame('https://example.test/build/create-import.js', $scripts[1]['src']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'create-import.asset.php');
        rmdir($buildDir);
    }

    public function test_settings_screen_loads_only_the_native_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents(
            $buildDir . 'shared.asset.php',
            "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];",
        );
        file_put_contents(
            $buildDir . 'settings.asset.php',
            "<?php return ['dependencies' => ['wp-components', 'wp-element', 'wp-i18n'], 'version' => 'set-v1'];",
        );

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(1, $scripts);
        self::assertSame('flux-importer-settings', $scripts[0]['handle']);
        self::assertSame('https://example.test/build/settings.js', $scripts[0]['src']);
        self::assertContains('wp-components', $scripts[0]['deps']);
        self::assertNotContains('flux-importer-shared', $scripts[0]['deps']);
        self::assertSame('set-v1', $scripts[0]['ver']);

        $styles = $GLOBALS['wp_test_calls']['wp_enqueue_style'];
        self::assertCount(1, $styles);
        self::assertSame('flux-importer-settings', $styles[0]['handle']);
        self::assertSame('https://example.test/build/settings.css', $styles[0]['src']);
        // Core's component styles, and not the Tailwind stylesheet, back the native controls.
        self::assertSame(['wp-components'], $styles[0]['deps']);

        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-settings', $localize[0]['handle']);
        self::assertSame('fluxImporterMain', $localize[0]['object_name']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }

    public function test_settings_screen_skips_when_its_build_file_is_missing(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);

        unlink($buildDir . 'shared.asset.php');
        rmdir($buildDir);
    }

    public function test_imports_screen_does_not_load_the_settings_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'imports.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'settings.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $handles = array_column($GLOBALS['wp_test_calls']['wp_enqueue_script'], 'handle');
        self::assertSame(['flux-importer-imports'], $handles);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports.asset.php');
        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }

    public function test_localizes_whether_ai_is_configured(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');
        self::assertFalse($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai', 'api_key' => 'sk']];
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');
        self::assertTrue($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'create-import.asset.php');
        rmdir($buildDir);
    }
}
