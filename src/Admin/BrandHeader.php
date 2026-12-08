<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

/**
 * The brand header of a Flux Importer page (Task 23b, the design pass): the site's mark and wordmark, then the page's
 * `h1`, on the site's navy, followed by core's `.wp-header-end`, under which core moves the admin notices.
 *
 * The React screens draw the same markup (`assets/admin/js/shared/BrandHeader.jsx`); the look is the
 * `flux-importer-admin-theme` style's. Flux Importer Pro calls this for its own screens, so they match.
 */
final class BrandHeader
{
    /**
     * The header's markup, escaped.
     *
     * @param string $title   The page's title, as text.
     * @param string $actions The header's actions, as markup the caller has escaped; empty for none.
     */
    public static function html(string $title, string $actions = ''): string
    {
        return '<div class="flux-admin__header">'
            . '<span class="flux-admin__brand" aria-hidden="true"><span class="flux-admin__mark"></span>'
            . '<span class="flux-admin__wordmark"><b>flux</b><span>importer</span></span></span>'
            . '<h1 class="flux-admin__title">' . esc_html($title) . '</h1>'
            . ('' === $actions ? '' : '<div class="flux-admin__actions">' . $actions . '</div>')
            . '</div><hr class="wp-header-end">';
    }
}
