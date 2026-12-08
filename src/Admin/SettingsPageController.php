<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * Mount point for the Settings page: the brand header, then the settings in the page's body.
 *
 * Built from native WordPress components under the `.flux-admin` root, which the `flux-importer-admin-theme` style
 * gives the site's look (Task 23b).
 */
final class SettingsPageController
{
    public function render(): void
    {
        echo '<div class="wrap flux-admin">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- BrandHeader escapes the title.
        echo BrandHeader::html(__('Settings', 'flux-importer'));
        echo '<div class="flux-admin__body"><div id="flux-importer-settings"></div></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div>';
    }
}
