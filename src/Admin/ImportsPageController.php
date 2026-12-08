<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * Mount point for the Imports home, the plugin's top-level page, and for the New import wizard at
 * `admin.php?page=flux-importer&view=new` (Task 15).
 *
 * The page is built from native WordPress components and renders its own brand header, so the
 * root sits directly in `.wrap.flux-admin`, the root the `flux-importer-admin-theme` style looks for (Task 23b).
 * `data-view` says which of the two the bundle mounts.
 */
final class ImportsPageController
{
    public function render(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen to show, nothing is changed.
        $view = isset($_GET['view']) && 'new' === $_GET['view'] ? 'new' : 'home';
        printf('<div class="wrap flux-admin"><div id="flux-importer-imports" data-view="%s"></div>', esc_attr($view));
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div>';
    }
}
