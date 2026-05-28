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
        if ('' === $payload->entityHint) {
            return ImportResult::failed('taxonomy_required');
        }

        $existingId = $this->findExistingTerm($payload->importerId, $payload->compositeIdentity, $payload->entityHint);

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

    private function findExistingTerm(string $importerId, string $compositeIdentity, string $taxonomy): ?int
    {
        $query = new WP_Term_Query([
            'taxonomy'   => $taxonomy,
            'number'     => 1,
            'hide_empty' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_terms();
        if ([] === $ids || ! is_array($ids)) {
            return null;
        }
        $first = $ids[0];
        return $first instanceof \WP_Term ? $first->term_id : (int) $first;
    }

    /**
     * @param int                  $termId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $termId, string $importerId, string $compositeIdentity, array $meta): void
    {
        update_term_meta($termId, PostDestination::META_IMPORTER_ID, $importerId);
        update_term_meta($termId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_term_meta($termId, (string) $key, $value);
        }
    }
}

// phpcs:enable
