<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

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
        'toplevel_page_flux-importer'             => 'main',
        'flux-importer_page_flux-importer-create' => 'create-import',
        'flux-importer_page_flux-importer-run'    => 'run-import',
        // Edit reuses the wizard bundle; CreateImportPage switches on the mount point.
        'flux-importer_page_flux-importer-edit'   => 'create-import',
    ];

    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        $entryName = self::SCREENS[$hookSuffix] ?? null;
        if (null === $entryName) {
            return;
        }

        $shared = $this->readAsset('shared');
        $entry  = $this->readAsset($entryName);
        if (null === $shared || null === $entry) {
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

        $entryHandle = 'flux-importer-' . $entryName;

        wp_enqueue_script(
            $entryHandle,
            $this->buildUrl . $entryName . '.js',
            array_values(array_unique(array_merge($entry['dependencies'], [self::SHARED_HANDLE]))),
            $entry['version'],
            true,
        );
        wp_enqueue_style(
            $entryHandle,
            $this->buildUrl . $entryName . '.css',
            [self::SHARED_HANDLE],
            $entry['version'],
        );

        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url('wp/v2/fluximporter/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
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
