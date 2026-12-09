<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\TemplateValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/owners/entries` (Task 24c fix round 1): whether an owner already owns entries of a target, as the
 * wizard's Owner field asks before a template's owner changes. EmDash answers the same question when a template is
 * saved (`siteCheck`, plugin/templates.ts: "Owner … already owns entries in …"); the wizard asks it as the owner is
 * typed, and for the template's current owner, whose entries a new owner leaves behind.
 *
 * An entry is owned when its owner meta (`Migrator::META_OWNER`, stamped as it is created) holds the owner: posts of
 * the post type (any status but auto-draft and revisions), this site's users, or terms of the taxonomy. The answer
 * says only whether one exists.
 */
final class OwnersEndpoint extends BaseEndpoint
{
    public function register(): void
    {
        $this->registerRoute('owners/entries', ['methods' => 'GET', 'callback' => [$this, 'entries']]);
    }

    public function entries(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $owner = $request->get_param('owner');
        if (! is_string($owner) || 1 !== preg_match(TemplateValidator::OWNER_PATTERN, $owner)) {
            return $this->error(
                'invalid_owner',
                'An owner is 1 to 100 letters, digits, dots, underscores, colons or hyphens',
                400,
            );
        }
        $entity = $request->get_param('entity');
        $name = match ($entity) {
            'post' => $request->get_param('postType'),
            'term' => $request->get_param('taxonomy'),
            'user' => 'user',
            default => null,
        };
        if (! is_string($name) || 1 !== preg_match('/^[a-z0-9_-]{1,32}$/D', $name)) {
            return $this->error(
                'invalid_target',
                'Give entity post with postType, term with taxonomy, or user',
                400,
            );
        }

        return new WP_REST_Response(['owner' => $owner, 'owned' => $this->owned((string) $entity, $name, $owner)]);
    }

    private function owned(string $entity, string $name, string $owner): bool
    {
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one row, by the owner meta
        $meta = [['key' => Migrator::META_OWNER, 'value' => $owner]];
        if ('post' === $entity) {
            $ids = get_posts([
                'post_type' => $name,
                'post_status' => array_values(array_diff(get_post_stati(), ['auto-draft', 'inherit'])),
                'meta_query' => $meta,
                'fields' => 'ids',
                'numberposts' => 1,
                // Looked up by the owner meta, so other plugins' query filters must not hide or add rows.
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
                'suppress_filters' => true,
                'no_found_rows' => true,
            ]);
        } elseif ('term' === $entity) {
            $ids = get_terms([
                'taxonomy' => $name,
                'hide_empty' => false,
                'meta_query' => $meta,
                'fields' => 'ids',
                'number' => 1,
            ]);
        } else {
            $ids = get_users(['meta_query' => $meta, 'fields' => 'ID', 'number' => 1]);
        }
        // phpcs:enable

        return is_array($ids) && [] !== $ids;
    }
}
