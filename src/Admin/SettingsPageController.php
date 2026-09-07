<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * Mount point for the Settings page.
 *
 * Unlike the other pages this one is built from native WordPress components, so
 * the root is not wrapped in the `.flux-importer-app` Tailwind scope.
 */
final class SettingsPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><h1>' . esc_html__('Settings', 'flux-importer') . '</h1>';
        echo '<div id="flux-importer-settings"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div>';
    }
}
