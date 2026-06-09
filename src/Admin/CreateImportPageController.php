<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

final class CreateImportPageController
{
    public function render(): void
    {
        echo '<div class="wrap"><div class="flux-importer-app"><div id="flux-importer-create"></div>';
        echo '<noscript>' . esc_html__(
            'Flux Importer requires JavaScript. Please enable it in your browser.',
            'flux-importer',
        ) . '</noscript>';
        echo '</div></div>';
    }
}
