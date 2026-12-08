<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * Why a schedule paused, in the site's language (EmDash `PAUSE_MESSAGES`, in WordPress's words). The words follow
 * "Paused because" in the Schedules tab and "The schedule paused itself:" in a run email.
 */
final class PauseWords
{
    /**
     * The words for `$reason`; a reason a newer version added reads as unknown.
     */
    public static function of(string $reason): string
    {
        return match ($reason) {
            'template_gone' => __('its template was deleted', 'flux-importer'),
            'template_changed' => __('its template changed after it was scheduled', 'flux-importer'),
            'source_gone' => __('its source was deleted', 'flux-importer'),
            'source_changed' => __('its source\'s address or credential changed', 'flux-importer'),
            'creator_gone' => __(
                'the person who turned it on can no longer manage the site (manage_options)',
                'flux-importer',
            ),
            'invalid_template' => __('its template no longer fits the site', 'flux-importer'),
            'credential_missing' => __('its source\'s credential no longer exists', 'flux-importer'),
            'url_blocked' => __('its source\'s address cannot be fetched from the site', 'flux-importer'),
            'too_large' => __('the feed was larger than the site accepts', 'flux-importer'),
            // WordPress Task 28 (EmDash Task 32).
            'too_many_pages' => __('the feed had more pages than its template\'s Most pages', 'flux-importer'),
            'paging_other_host' => __('the feed\'s next page was on another host than its source', 'flux-importer'),
            'fetch_failed' => __('the feed could not be fetched several times in a row', 'flux-importer'),
            // Fix round 1 (M3): a streak that ended on a source the reader could not parse.
            'source_unreadable' => __('the source could not be read several times in a row', 'flux-importer'),
            'job_failed' => __('an import it ran failed', 'flux-importer'),
            'cancelled' => __('an import it ran was cancelled', 'flux-importer'),
            'rolled_back' => __('an import it ran was rolled back', 'flux-importer'),
            'missing_refused' => __('too many entries were missing from the feed', 'flux-importer'),
            'empty_feed' => __('the feed was empty', 'flux-importer'),
            // WordPress Task 27 (EmDash Task 31): a run that failed `TOO_FEW_RECORDS` after reading records.
            'too_few_records' => __('the source had too few records', 'flux-importer'),
            default => __('for a reason this version does not know', 'flux-importer'),
        };
    }
}
