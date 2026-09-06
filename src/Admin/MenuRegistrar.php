<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(
        private readonly MainPageController $mainController,
        private readonly CreateImportPageController $createController,
        private readonly RunImportPageController $runController
    ) {
    }

    public function register(): void
    {
        add_menu_page(
            __('Flux Importer', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->mainController, 'render'],
            'dashicons-download',
            25,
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
    }
}
