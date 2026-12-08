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

        $enqueuer->enqueue('index.php');
        $enqueuer->enqueue('plugins.php');
        $enqueuer->enqueue('upload.php');
        $enqueuer->enqueue('options-general.php');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);
    }

    public function test_post_screens_get_only_the_scoped_rules_of_the_import_box_and_column(): void
    {
        $enqueuer = new AssetEnqueuer(
            buildDir: '/tmp/flux/build/',
            buildUrl: 'https://example.test/build/',
            settings: $this->store(),
            themeUrl: 'https://example.test/assets/admin/css/theme.css',
        );

        foreach (['edit.php', 'post.php', 'post-new.php'] as $screen) {
            $enqueuer->enqueue($screen);
        }

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
        $styles = array_column($GLOBALS['wp_test_calls']['wp_enqueue_style'], 'handle');
        self::assertSame(array_fill(0, 3, AssetEnqueuer::POST_INFO_HANDLE), $styles);
        foreach ($GLOBALS['wp_test_calls']['wp_add_inline_style'] as $inline) {
            // Every rule is scoped to the pill, the box or the column: nothing else on the screen changes.
            foreach (explode('}', rtrim($inline['data'], '}')) as $rule) {
                self::assertMatchesRegularExpression('/^(\.flux-importer-status|#flux-importer-import )/', $rule);
            }
        }
    }

    public function test_post_screens_get_nothing_for_those_who_cannot_manage_the_importer(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        try {
            (new AssetEnqueuer(buildDir: '/tmp/flux/build/', buildUrl: 'https://example.test/build/', settings: $this->store()))
                ->enqueue('edit.php');
        } finally {
            unset($GLOBALS['wp_test_current_user_can']);
        }

        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls']);
    }

    public function test_the_theme_is_registered_on_every_screen_and_the_screens_depend_on_it(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'settings.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        $enqueuer = new AssetEnqueuer(
            buildDir: $buildDir,
            buildUrl: 'https://example.test/build/',
            settings: $this->store(),
            themeUrl: 'https://example.test/assets/admin/css/theme.css',
            themeVersion: '1.2.3',
        );

        $enqueuer->enqueue('plugins.php');
        $registered = $GLOBALS['wp_test_calls']['wp_register_style'];
        self::assertCount(1, $registered);
        self::assertSame(AssetEnqueuer::THEME_HANDLE, $registered[0]['handle']);
        self::assertSame('flux-importer-admin-theme', $registered[0]['handle'], 'Flux Importer Pro depends on this name');
        self::assertSame('https://example.test/assets/admin/css/theme.css', $registered[0]['src']);
        self::assertSame(['wp-components'], $registered[0]['deps']);
        self::assertSame('1.2.3', $registered[0]['ver']);
        self::assertArrayNotHasKey('wp_enqueue_style', $GLOBALS['wp_test_calls'], 'registered, not loaded');

        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');
        self::assertSame(
            ['wp-components', AssetEnqueuer::THEME_HANDLE],
            $GLOBALS['wp_test_calls']['wp_enqueue_style'][0]['deps'],
        );

        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }

    public function test_the_wizard_view_loads_the_wizard_bundle_under_the_same_handle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => [], 'version' => 'home'];");
        file_put_contents($buildDir . 'imports-wizard.asset.php', "<?php return ['dependencies' => [], 'version' => 'wiz'];");

        $_GET['view'] = 'new';
        try {
            (new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store()))
                ->enqueue('toplevel_page_flux-importer');
        } finally {
            unset($_GET['view']);
        }

        $script = $GLOBALS['wp_test_calls']['wp_enqueue_script'][0];
        self::assertSame('flux-importer-imports', $script['handle']);
        self::assertSame('https://example.test/build/imports-wizard.js', $script['src']);
        self::assertSame('wiz', $script['ver']);
        self::assertSame(
            'https://example.test/build/imports-wizard.css',
            $GLOBALS['wp_test_calls']['wp_enqueue_style'][0]['src'],
        );
        self::assertSame('fluxImporterImports', $GLOBALS['wp_test_calls']['wp_localize_script'][0]['object_name']);

        unlink($buildDir . 'imports-home.asset.php');
        unlink($buildDir . 'imports-wizard.asset.php');
        rmdir($buildDir);
    }

    public function test_imports_screen_loads_only_the_native_bundle(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => ['wp-element'], 'version' => 'shared-v1'];");
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => ['wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n'], 'version' => 'imp-v1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $scripts = $GLOBALS['wp_test_calls']['wp_enqueue_script'];
        self::assertCount(1, $scripts);
        self::assertSame('flux-importer-imports', $scripts[0]['handle']);
        self::assertSame('https://example.test/build/imports-home.js', $scripts[0]['src']);
        self::assertContains('wp-api-fetch', $scripts[0]['deps']);
        self::assertNotContains('flux-importer-shared', $scripts[0]['deps']);
        self::assertSame('imp-v1', $scripts[0]['ver']);
        self::assertTrue($scripts[0]['in_footer']);

        // Core's component styles back the native controls; Tailwind's preflight never loads here.
        $styles = $GLOBALS['wp_test_calls']['wp_enqueue_style'];
        self::assertCount(1, $styles);
        self::assertSame('flux-importer-imports', $styles[0]['handle']);
        self::assertSame('https://example.test/build/imports-home.css', $styles[0]['src']);
        self::assertSame(['wp-components'], $styles[0]['deps']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports-home.asset.php');
        rmdir($buildDir);
    }

    public function test_imports_screen_loads_its_script_translations(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $calls = $GLOBALS['wp_test_calls']['wp_set_script_translations'];
        self::assertCount(1, $calls);
        self::assertSame('flux-importer-imports', $calls[0]['handle']);
        self::assertSame('flux-importer', $calls[0]['domain']);

        unlink($buildDir . 'imports-home.asset.php');
        rmdir($buildDir);
    }

    public function test_imports_screen_localizes_what_the_wizard_needs_and_no_rest_config(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $localize = $GLOBALS['wp_test_calls']['wp_localize_script'];
        self::assertCount(1, $localize);
        self::assertSame('flux-importer-imports', $localize[0]['handle']);
        self::assertSame('fluxImporterImports', $localize[0]['object_name']);

        // Core's wp-api-fetch carries the REST root and nonce; the bundle never read fluxImporterMain (Task 14).
        $data = $localize[0]['data'];
        self::assertSame(['aiConfigured', 'maxUploadBytes', 'trashOn', 'acf'], array_keys($data));
        self::assertSame(wp_max_upload_size(), $data['maxUploadBytes']);
        self::assertTrue($data['trashOn']);
        self::assertFalse($data['acf']);

        unlink($buildDir . 'imports-home.asset.php');
        rmdir($buildDir);
    }

    public function test_enqueue_skips_silently_if_build_files_missing(): void
    {
        $enqueuer = new AssetEnqueuer(buildDir: '/tmp/nonexistent-flux-build/', buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);
    }

    public function test_the_retired_screens_load_nothing(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'create-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'run-import.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-create');
        $enqueuer->enqueue('flux-importer_page_flux-importer-run');
        $enqueuer->enqueue('flux-importer_page_flux-importer-edit');

        self::assertArrayNotHasKey('wp_enqueue_script', $GLOBALS['wp_test_calls']);

        unlink($buildDir . 'create-import.asset.php');
        unlink($buildDir . 'run-import.asset.php');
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
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'settings.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');

        $handles = array_column($GLOBALS['wp_test_calls']['wp_enqueue_script'], 'handle');
        self::assertSame(['flux-importer-imports'], $handles);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports-home.asset.php');
        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }

    public function test_localizes_whether_ai_is_configured(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'shared.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        file_put_contents($buildDir . 'imports-home.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('toplevel_page_flux-importer');
        self::assertFalse($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['ai' => ['provider' => 'openai', 'api_key' => 'sk']];
        $enqueuer->enqueue('toplevel_page_flux-importer');
        self::assertTrue($GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['aiConfigured']);

        unlink($buildDir . 'shared.asset.php');
        unlink($buildDir . 'imports-home.asset.php');
        rmdir($buildDir);
    }

    public function test_settings_screen_lists_the_post_types_a_list_can_show_the_column_for(): void
    {
        $buildDir = sys_get_temp_dir() . '/flux-' . uniqid('', true) . '/';
        mkdir($buildDir);
        file_put_contents($buildDir . 'settings.asset.php', "<?php return ['dependencies' => [], 'version' => '1'];");
        $GLOBALS['wp_test_post_types'] = [
            ['name' => 'post', 'show_ui' => true, 'labels' => (object) ['name' => 'Posts']],
            ['name' => 'page', 'show_ui' => true, 'labels' => (object) ['name' => 'Pages']],
            ['name' => 'attachment', 'show_ui' => true, 'labels' => (object) ['name' => 'Media']],
            ['name' => 'wp_block', 'show_ui' => true, 'labels' => (object) ['name' => 'Patterns']],
            ['name' => 'revision', 'show_ui' => false, 'labels' => (object) ['name' => 'Revisions']],
            ['name' => 'book', 'show_ui' => true],
        ];

        $enqueuer = new AssetEnqueuer(buildDir: $buildDir, buildUrl: 'https://example.test/build/', settings: $this->store());
        $enqueuer->enqueue('flux-importer_page_flux-importer-settings');

        self::assertSame(
            [['name' => 'post', 'label' => 'Posts'], ['name' => 'page', 'label' => 'Pages'], ['name' => 'book', 'label' => 'book']],
            $GLOBALS['wp_test_calls']['wp_localize_script'][0]['data']['postTypes'],
        );

        unlink($buildDir . 'settings.asset.php');
        rmdir($buildDir);
    }
}
