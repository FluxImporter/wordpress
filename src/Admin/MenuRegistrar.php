<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(
        private readonly ImportsPageController $importsController,
        private readonly SettingsPageController $settingsController
    ) {
    }

    public function register(): void
    {
        // No position: WordPress lists the menu after its own items (WordPress.org's rule for a top-level menu).
        add_menu_page(
            __('Imports', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->importsController, 'render'],
            'dashicons-download',
        );

        // The first submenu item repeats the top-level slug, so the menu reads "Imports"
        // rather than repeating "Flux Importer".
        add_submenu_page(
            'flux-importer',
            __('Imports', 'flux-importer'),
            __('Imports', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->importsController, 'render'],
        );

        add_submenu_page(
            'flux-importer',
            __('Settings', 'flux-importer'),
            __('Settings', 'flux-importer'),
            'manage_options',
            'flux-importer-settings',
            [$this->settingsController, 'render'],
        );
    }
}
