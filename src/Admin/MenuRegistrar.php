<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class MenuRegistrar
{
    public function __construct(private readonly MainPageController $controller)
    {
    }

    public function register(): void
    {
        add_menu_page(
            __('Flux Importer', 'flux-importer'),
            __('Flux Importer', 'flux-importer'),
            'manage_options',
            'flux-importer',
            [$this->controller, 'render'],
            'dashicons-download',
            25,
        );
    }
}
