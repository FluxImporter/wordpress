<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\PostDestination;
use WP_Query;

// reconcile() documents full parameter contract; scalar @param conflicts with Slevomat/Squiz.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ReconciliationService
{
    /**
     * @param string                   $importerId
     * @param list<array<string, mixed>> $records
     * @param list<string>             $uniqueFields
     * @param string                   $postType
     */
    public function reconcile(
        string $importerId,
        array $records,
        array $uniqueFields,
        string $postType
    ): ReconciliationResult {
        $currentSet = $this->buildCurrentSet($records, $uniqueFields);
        $previousSet = $this->loadPreviousSet($importerId, $postType);

        $removed = 0;
        $restored = 0;
        foreach ($previousSet as $postId => $entry) {
            $identity = $entry['identity'];
            $status = $entry['status'];
            if (! in_array($identity, $currentSet, true)) {
                if ('removed' !== $status) {
                    wp_update_post(['ID' => $postId, 'post_status' => 'removed'], false);
                    ++$removed;
                }
                continue;
            }
            if ('removed' === $status) {
                wp_update_post(['ID' => $postId, 'post_status' => 'publish'], false);
                ++$restored;
            }
        }

        return new ReconciliationResult($removed, $restored, $currentSet);
    }

    /**
     * @param  list<array<string, mixed>> $records
     * @param  list<string>               $uniqueFields
     * @return list<string>
     */
    private function buildCurrentSet(array $records, array $uniqueFields): array
    {
        $out = [];
        foreach ($records as $record) {
            $parts = [];
            foreach ($uniqueFields as $field) {
                if (! is_array($record) || ! array_key_exists($field, $record)) {
                    $parts = [];
                    break;
                }
                $value = $record[$field];
                if (null === $value || '' === $value) {
                    $parts = [];
                    break;
                }
                $parts[] = $field . '=' . (string) $value;
            }
            if ([] === $parts) {
                continue;
            }
            $out[] = implode("\x1f", $parts);
        }

        return $out;
    }

    /**
     * @return array<int, array{identity: string, status: string}>
     */
    private function loadPreviousSet(string $importerId, string $postType): array
    {
        $query = new WP_Query([
            'post_type'      => $postType,
            'post_status'    => ['compare' => 'NOT IN', 'value' => ['trash', 'auto-draft']],
            'posts_per_page' => -1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- importer-scoped reconciliation query
            'meta_query'     => [
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
            ],
        ]);
        $out = [];
        foreach ($query->posts as $postRef) {
            $postId = is_int($postRef) ? $postRef : (int) $postRef->ID;
            $identity = (string) get_post_meta($postId, PostDestination::META_UNIQUE_VALUE, true);
            if ('' === $identity) {
                continue;
            }
            $statusRaw = get_post_status($postId);
            $status = false === $statusRaw ? '' : (string) $statusRaw;
            $out[$postId] = ['identity' => $identity, 'status' => $status];
        }

        return $out;
    }
}

// phpcs:enable
