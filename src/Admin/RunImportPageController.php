<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class RunImportPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-run"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
