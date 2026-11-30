<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Settings\SettingsStore;

final class AssetEnqueuer
{
    private const SHARED_HANDLE = 'flux-importer-shared';
    private const LOCALIZE_VAR  = 'fluxImporterMain';

    /**
     * Map of WordPress admin screen hook suffix to webpack entry name.
     *
     * @var array<string, string>
     */
    private const SCREENS = [
        'toplevel_page_flux-importer'               => 'imports',
        'flux-importer_page_flux-importer-create'   => 'create-import',
        'flux-importer_page_flux-importer-run'      => 'run-import',
        // Edit reuses the wizard bundle; CreateImportPage switches on the mount point.
        'flux-importer_page_flux-importer-edit'     => 'create-import',
        'flux-importer_page_flux-importer-settings' => 'settings',
    ];

    /**
     * Entries built from native WordPress components. They do not load the shared
     * bundle: its stylesheet carries Tailwind's preflight, which is global and resets
     * the element styles the native controls rely on. They depend on core's
     * component styles instead.
     *
     * @var list<string>
     */
    private const NATIVE_ENTRIES = ['imports', 'settings'];

    private const WP_COMPONENTS_STYLE = 'wp-components';

    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl,
        private readonly SettingsStore $settings
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        $entryName = self::SCREENS[$hookSuffix] ?? null;
        if (null === $entryName) {
            return;
        }

        $entry = $this->readAsset($entryName);
        if (null === $entry) {
            return;
        }

        $scriptDeps = $entry['dependencies'];
        $styleDeps  = [self::WP_COMPONENTS_STYLE];

        if (! in_array($entryName, self::NATIVE_ENTRIES, true)) {
            $shared = $this->readAsset('shared');
            if (null === $shared) {
                return;
            }

            wp_enqueue_script(
                self::SHARED_HANDLE,
                $this->buildUrl . 'shared.js',
                $shared['dependencies'],
                $shared['version'],
                true,
            );
            wp_enqueue_style(
                self::SHARED_HANDLE,
                $this->buildUrl . 'shared.css',
                [],
                $shared['version'],
            );

            $scriptDeps = array_merge($scriptDeps, [self::SHARED_HANDLE]);
            $styleDeps  = [self::SHARED_HANDLE];
        }

        $entryHandle = 'flux-importer-' . $entryName;

        wp_enqueue_script(
            $entryHandle,
            $this->buildUrl . $entryName . '.js',
            array_values(array_unique($scriptDeps)),
            $entry['version'],
            true,
        );
        wp_enqueue_style(
            $entryHandle,
            $this->buildUrl . $entryName . '.css',
            $styleDeps,
            $entry['version'],
        );

        // The bundle's __() strings use the plugin's text domain; WordPress loads their JSON
        // translations from the language packs.
        wp_set_script_translations($entryHandle, 'flux-importer');

        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url(BaseEndpoint::NAMESPACE . '/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
            'aiConfigured' => $this->settings->aiConfigured(),
        ]);
    }

    /**
     * @return array{dependencies: list<string>, version: string}|null
     */
    private function readAsset(string $name): ?array
    {
        $path = $this->buildDir . $name . '.asset.php';
        if (! is_file($path)) {
            return null;
        }
        /** @var array{dependencies?: list<string>, version?: string} $payload */
        $payload = require $path;
        return [
            'dependencies' => $payload['dependencies'] ?? [],
            'version'      => (string) ($payload['version'] ?? '0'),
        ];
    }
}
