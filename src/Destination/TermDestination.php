<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;
use WP_Error;
use WP_Term_Query;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class TermDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'term';
    }

    public function getLabel(): string
    {
        return 'Term';
    }

    public function getEntityType(): string
    {
        return 'term';
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        // '' is what ProcessImportEndpoint produces for a term importer with no taxonomy
        // configured. The payload carries this raw value, not a normalised one -- ImportEngine
        // only normalises an empty hint for before_import's own argument, never for the
        // payload -- so an unconfigured importer fails here rather than reaching a write
        // against a taxonomy that does not exist.
        if ('' === $payload->entityHint) {
            return ImportResult::failed('taxonomy_required');
        }

        $existingId = $this->findExistingTerm($payload, $payload->entityHint);

        $args = array_intersect_key(
            $payload->coreFields,
            ['slug' => true, 'description' => true, 'parent' => true],
        );
        if (! isset($args['description']) && '' !== $payload->content) {
            $args['description'] = $payload->content;
        }

        if (null !== $existingId) {
            $result = wp_update_term($existingId, $payload->entityHint, $args);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $termId = (int) $result['term_id'];
            $this->writeAuxiliaryData($termId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

            return ImportResult::updated($termId, []);
        }

        $result = wp_insert_term($payload->title, $payload->entityHint, $args);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        $termId = (int) $result['term_id'];
        if ($termId <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $this->writeAuxiliaryData($termId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

        return ImportResult::created($termId, []);
    }

    private function findExistingTerm(DestinationPayload $payload, string $taxonomy): ?int
    {
        $query = new WP_Term_Query([
            'taxonomy'   => $taxonomy,
            'number'     => 1,
            'hide_empty' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $payload->importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $payload->compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_terms();
        $existingId = null;
        if ([] !== $ids && is_array($ids)) {
            $first = $ids[0];
            $existingId = $first instanceof \WP_Term ? $first->term_id : (int) $first;
        }

        // For a term the fourth find_existing_post argument is the taxonomy -- §3.4: the
        // name reads post-shaped, but it applies to all three destinations. An importer with
        // no taxonomy configured never gets this far: upsert() refuses it above, so $taxonomy
        // is always a real, non-empty name by the time a listener sees it.
        return FindExistingPostFilter::apply($existingId, $payload, $taxonomy);
    }

    /**
     * @param int                  $termId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $termId, string $importerId, string $compositeIdentity, array $meta): void
    {
        foreach ($meta as $key => $value) {
            update_term_meta($termId, (string) $key, $value);
        }
        // Last, so our identity wins every collision -- see PostDestination for why.
        update_term_meta($termId, PostDestination::META_IMPORTER_ID, $importerId);
        update_term_meta($termId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
    }
}

// phpcs:enable
