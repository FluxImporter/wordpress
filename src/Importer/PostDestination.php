<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use WP_Error;
use WP_Query;

// Squiz requires @param order vs Slevomat marks scalar @param useless; full contract documented here.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class PostDestination
{
    public const META_IMPORTER_ID = '_flux_importer_id';

    public const META_UNIQUE_VALUE = '_flux_unique_value';

    /**
     * @param string                       $compositeIdentity
     * @param string                       $importerId
     * @param string                       $title
     * @param string                       $content
     * @param array<string, mixed>         $coreFields
     * @param array<string, mixed>         $meta
     * @param array<string, list<mixed>>   $taxAssignments
     * @param string                       $postType
     */
    public function upsert(
        string $compositeIdentity,
        string $importerId,
        string $title,
        string $content,
        array $coreFields,
        array $meta,
        array $taxAssignments,
        string $postType
    ): ImportResult {
        $existingId = $this->findExistingPost($importerId, $compositeIdentity, $postType);

        $postArgs = array_merge(
            ['post_status' => 'publish'],
            $coreFields,
            [
                'post_title'   => $title,
                'post_content' => $content,
                'post_type'    => $postType,
            ],
        );

        if (null !== $existingId) {
            $postArgs['ID'] = $existingId;
            $result = wp_update_post($postArgs, true);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $postId = (int) $result;
            $warnings = $this->writeAuxiliaryData($postId, $importerId, $compositeIdentity, $meta, $taxAssignments);

            return ImportResult::updated($postId, $warnings);
        }

        $result = wp_insert_post($postArgs, true);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        if (! is_int($result) || $result <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $warnings = $this->writeAuxiliaryData($result, $importerId, $compositeIdentity, $meta, $taxAssignments);

        return ImportResult::created($result, $warnings);
    }

    private function findExistingPost(string $importerId, string $compositeIdentity, string $postType): ?int
    {
        $query = new WP_Query([
            'post_type'      => $postType,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query'     => [
                'relation' => 'AND',
                ['key' => self::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => self::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        if ([] === $query->posts) {
            return null;
        }
        $first = $query->posts[0];
        if (is_int($first)) {
            return $first;
        }

        return (int) $first->ID;
    }

    /**
     * @param int                          $postId
     * @param string                       $importerId
     * @param string                       $compositeIdentity
     * @param array<string, mixed>         $meta
     * @param array<string, list<mixed>>   $taxAssignments
     * @return list<string>
     */
    private function writeAuxiliaryData(
        int $postId,
        string $importerId,
        string $compositeIdentity,
        array $meta,
        array $taxAssignments
    ): array {
        update_post_meta($postId, self::META_IMPORTER_ID, $importerId);
        update_post_meta($postId, self::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_post_meta($postId, (string) $key, $value);
        }

        $warnings = [];
        foreach ($taxAssignments as $taxonomy => $terms) {
            $result = wp_set_object_terms($postId, $terms, $taxonomy, false);
            if ($result instanceof WP_Error) {
                $warnings[] = sprintf('tax_assignment_failed:%s:%s', $taxonomy, $result->get_error_message());
            }
        }

        return $warnings;
    }
}

// phpcs:enable

