<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(
        private readonly ImportsPageController $importsController,
        private readonly CreateImportPageController $createController,
        private readonly RunImportPageController $runController,
        private readonly EditImportPageController $editController,
        private readonly SettingsPageController $settingsController
    ) {
    }

    public function register(): void
    {
        add_menu_page(
            __('Imports', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->importsController, 'render'],
            'dashicons-download',
            25,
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
            __('Create Import', 'flux-importer'),
            __('Create Import', 'flux-importer'),
            'manage_options',
            'flux-importer-create',
            [$this->createController, 'render'],
        );

        add_submenu_page(
            'flux-importer',
            __('Run Import', 'flux-importer'),
            __('Run Import', 'flux-importer'),
            'manage_options',
            'flux-importer-run',
            [$this->runController, 'render'],
        );

        add_submenu_page(
            'flux-importer',
            __('Settings', 'flux-importer'),
            __('Settings', 'flux-importer'),
            'manage_options',
            'flux-importer-settings',
            [$this->settingsController, 'render'],
        );

        // Edit is reached from a row in the list, so it is registered for its screen and
        // capability check but kept out of the menu. Passing null as the parent is
        // deprecated under PHP 8.1, and removing the submenu here does not merely hide
        // the page — user_can_access_admin_page() derives the hookname it looks up in
        // $_registered_pages from $submenu, so an early removal makes the page answer
        // 403. admin_head runs after that check and before the menu is rendered.
        add_submenu_page(
            'flux-importer',
            __('Edit Import', 'flux-importer'),
            __('Edit Import', 'flux-importer'),
            'manage_options',
            'flux-importer-edit',
            [$this->editController, 'render'],
        );
        add_action('admin_head', [$this, 'hideEditFromMenu']);
    }

    public function hideEditFromMenu(): void
    {
        remove_submenu_page('flux-importer', 'flux-importer-edit');
    }
}
