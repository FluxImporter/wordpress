<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

final class AssetEnqueuer
{
    private const SCREEN_ID         = 'toplevel_page_flux-importer';
    private const SHARED_HANDLE     = 'flux-importer-shared';
    private const MAIN_HANDLE       = 'flux-importer-main';
    private const LOCALIZE_VAR      = 'fluxImporterMain';

    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        if (self::SCREEN_ID !== $hookSuffix) {
            return;
        }

        $shared = $this->readAsset('shared');
        $main   = $this->readAsset('main');
        if (null === $shared || null === $main) {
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

        wp_enqueue_script(
            self::MAIN_HANDLE,
            $this->buildUrl . 'main.js',
            array_values(array_unique(array_merge($main['dependencies'], [self::SHARED_HANDLE]))),
            $main['version'],
            true,
        );
        wp_enqueue_style(
            self::MAIN_HANDLE,
            $this->buildUrl . 'main.css',
            [self::SHARED_HANDLE],
            $main['version'],
        );

        wp_localize_script(self::MAIN_HANDLE, self::LOCALIZE_VAR, [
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
