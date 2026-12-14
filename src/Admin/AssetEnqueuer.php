<?php

declare(strict_types=1);

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch
// phpcs:disable Squiz.Commenting.FunctionComment.SpacingAfterParamType
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag

namespace FluxImporter\Admin;

use FluxImporter\Ai\CoreAi;
use FluxImporter\Api\BaseEndpoint;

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

    /**
     * The admin theme (Task 23b): the site's tokens, fonts and component looks under `.flux-admin`. Registered on
     * every admin screen, so Flux Importer Pro's screens can depend on it; loaded only where a screen does.
     */
    public const THEME_HANDLE = 'flux-importer-admin-theme';

    /** The post screens' few rules (Task 23b's light touch): the import box and the Last import column. */
    public const POST_INFO_HANDLE = 'flux-importer-post-info';

    /**
     * The screens that may show the import box or the Last import column.
     *
     * @var list<string>
     */
    private const POST_SCREENS = ['edit.php', 'post.php', 'post-new.php'];

    /**
     * The status pill and the record key as the site draws them (StatusBadge.astro; inline code), inside the box and
     * the column only. The site's light colours, each 4.5:1 or more on white.
     */
    private const POST_INFO_CSS = '.flux-importer-status{display:inline-block;padding:0 8px;'
        . 'border:1px solid currentColor;border-radius:999px;background:#fff;color:#3a4c5c;font-size:12px;'
        . 'font-weight:600;line-height:18px;'
        . 'white-space:nowrap}'
        . '.flux-importer-status:is(.is-created,.is-updated){color:#146c3f}'
        . '.flux-importer-status:is(.is-failed,.is-conflict){color:#c62828}'
        . '.flux-importer-status:is(.is-locked,.is-writing,.is-planned){color:#b45309}'
        . '.flux-importer-status:is(.is-unchanged,.is-filtered,.is-reverted,.is-removed){border-color:transparent;'
        . 'background:#e7edf1}'
        . '#flux-importer-import code{padding:1px 6px;border:1px solid #d5dde3;border-radius:5px;background:#f2f5f7;'
        . 'color:#0f2233}';

    /**
     * @param string $themeUrl     The theme stylesheet's URL (`assets/admin/css/theme.css`); empty for none.
     * @param string $themeVersion Its version, for the browser's cache.
     */
    public function __construct(
        private readonly string $buildDir,
        private readonly string $buildUrl,
        private readonly string $themeUrl = '',
        private readonly string $themeVersion = '',
        private readonly ?CoreAi $ai = null
    ) {
    }

    public function enqueue(string $hookSuffix): void
    {
        if ('' !== $this->themeUrl) {
            wp_register_style(
                self::THEME_HANDLE,
                $this->themeUrl,
                [self::WP_COMPONENTS_STYLE],
                '' === $this->themeVersion ? null : $this->themeVersion,
            );
        }

        if (in_array($hookSuffix, self::POST_SCREENS, true) && current_user_can('manage_options')) {
            // Rules only, printed inline: no file, so no version.
            wp_register_style(self::POST_INFO_HANDLE, false, [], null);
            wp_enqueue_style(self::POST_INFO_HANDLE);
            wp_add_inline_style(self::POST_INFO_HANDLE, self::POST_INFO_CSS);
            return;
        }

        $entryName = self::SCREENS[$hookSuffix] ?? null;
        if (null === $entryName) {
            return;
        }

        // The Imports page is two views, each its own bundle: the home and the New import wizard (`?view=new`).
        $file = 'imports' === $entryName ? 'imports-' . self::importsView() : $entryName;
        $entry = $this->readAsset($file);
        if (null === $entry) {
            return;
        }

        $scriptDeps = $entry['dependencies'];
        $styleDeps  = '' === $this->themeUrl
            ? [self::WP_COMPONENTS_STYLE]
            : [self::WP_COMPONENTS_STYLE, self::THEME_HANDLE];

        $entryHandle = 'flux-importer-' . $entryName;

        wp_enqueue_script(
            $entryHandle,
            $this->buildUrl . $file . '.js',
            array_values(array_unique($scriptDeps)),
            $entry['version'],
            true,
        );
        wp_enqueue_style(
            $entryHandle,
            $this->buildUrl . $file . '.css',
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
                // WordPress's AI Client with a connected provider (WordPress 7.0 and later); the AI buttons hide
                // without it.
                'aiConfigured'   => $this->aiStatus()['available'],
                'maxUploadBytes' => (int) wp_max_upload_size(),
                // With EMPTY_TRASH_DAYS 0, trashing a post deletes it for good.
                'trashOn'        => ! defined('EMPTY_TRASH_DAYS') || 0 !== (int) EMPTY_TRASH_DAYS,
                'acf'            => function_exists('update_field'),
            ]);
            return;
        }

        $ai = $this->aiStatus();
        wp_localize_script($entryHandle, self::LOCALIZE_VAR, [
            'restUrl'   => rest_url(BaseEndpoint::NAMESPACE . '/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'isDev'     => defined('WP_DEBUG') && WP_DEBUG,
            'aiConfigured' => $ai['available'],
            'ai'        => $ai,
            'connectorsUrl' => admin_url('options-connectors.php'),
            // WordPress Task 31: the post types whose lists can show a Last import column.
            'postTypes' => self::listedPostTypes(),
        ]);
    }

    /**
     * Whether WordPress's AI Client can be used, and why not (`CoreAi::status()`).
     *
     * @return array{available: bool, reason: string|null, message: string|null}
     */
    private function aiStatus(): array
    {
        return ($this->ai ?? new CoreAi())->status();
    }

    /**
     * Which view of the Imports page this request shows, as ImportsPageController decides it: `wizard` or `home`.
     */
    private static function importsView(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen to show, nothing is changed.
        return isset($_GET['view']) && 'new' === $_GET['view'] ? 'wizard' : 'home';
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
