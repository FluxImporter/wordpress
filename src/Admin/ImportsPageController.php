<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * Mount point for the Imports home, the plugin's top-level page.
 *
 * The page is built from native WordPress components and renders its own heading, so the
 * root sits directly in `.wrap`, outside the old screens' `.flux-importer-app` Tailwind scope.
 */
final class ImportsPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div id="flux-importer-imports"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div>';
    }
}
