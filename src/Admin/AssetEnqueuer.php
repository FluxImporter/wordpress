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
    private const LOCALIZE_VAR = 'fluxImporterMain';

    /** What the imports bundle (the Imports home and the wizard) reads: `window.fluxImporterImports`. */
    private const IMPORTS_VAR = 'fluxImporterImports';

    /**
     * Map of WordPress admin screen hook suffix to webpack entry name.
     *
     * @var array<string, string>
     */
    private const SCREENS = [
        'toplevel_page_flux-importer'               => 'imports',
        'flux-importer_page_flux-importer-settings' => 'settings',
    ];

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

        if ('imports' === $entryName) {
            // Core's wp-api-fetch already carries the REST root and nonce; the Imports home and the wizard read
            // only what the server alone knows (Task 15).
            wp_localize_script($entryHandle, self::IMPORTS_VAR, [
                'aiConfigured'   => $this->settings->aiConfigured(),
                'maxUploadBytes' => (int) wp_max_upload_size(),
                // With EMPTY_TRASH_DAYS 0, trashing a post deletes it for good.
                'trashOn'        => ! defined('EMPTY_TRASH_DAYS') || 0 !== (int) EMPTY_TRASH_DAYS,
                'acf'            => function_exists('update_field'),
            ]);
            return;
        }

        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url(BaseEndpoint::NAMESPACE . '/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
            'aiConfigured' => $this->settings->aiConfigured(),
            // WordPress Task 31: the post types whose lists can show a Last import column.
            'postTypes' => self::listedPostTypes(),
        ]);
    }

    /**
     * The post types with a list screen, by name and plural label: not media, and none of core's own `wp_` types
     * (patterns, templates, navigation menus).
     *
     * @return list<array{name: string, label: string}>
     */
    private static function listedPostTypes(): array
    {
        $out = [];
        foreach (get_post_types([], 'objects') as $name => $type) {
            $name = (string) $name;
            $vars = is_object($type) ? get_object_vars($type) : [];
            if (true !== ($vars['show_ui'] ?? false) || 'attachment' === $name || str_starts_with($name, 'wp_')) {
                continue;
            }
            $labels = $vars['labels'] ?? null;
            $label = is_object($labels) ? (get_object_vars($labels)['name'] ?? null) : null;
            $out[] = ['name' => $name, 'label' => is_string($label) && '' !== $label ? $label : $name];
        }

        return $out;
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
