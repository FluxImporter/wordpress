<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Admin;

use FluxImporter\Admin\AssetEnqueuer;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The admin theme as WordPress registers it: its file, and a version that changes when the file does, so a browser
 * never keeps an old theme between plugin versions (Task 23b review, Minor 2).
 */
final class AdminThemeTest extends TestCase
{
    public function test_the_theme_is_versioned_by_the_plugin_version_and_the_file_s_modification_time(): void
    {
        Plugin::getInstance()->container()->get(AssetEnqueuer::class)->enqueue('index.php');

        $theme = wp_styles()->registered[AssetEnqueuer::THEME_HANDLE] ?? null;
        self::assertNotNull($theme);
        $file = FLUX_IMPORTER_PLUGIN_DIR . 'assets/admin/css/theme.css';
        self::assertSame(FLUX_IMPORTER_PLUGIN_URL . 'assets/admin/css/theme.css', $theme->src);
        self::assertSame(FLUX_IMPORTER_VERSION . '.' . filemtime($file), $theme->ver);
    }
}
