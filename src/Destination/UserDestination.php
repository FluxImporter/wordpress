<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;
use WP_Error;
use WP_User_Query;

// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class UserDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'user';
    }

    public function getLabel(): string
    {
        return 'User';
    }

    public function getEntityType(): string
    {
        return 'user';
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        // The fourth find_existing_post argument is this destination's own entity type, not
        // the payload's entity hint: users carry no post type, and ProcessImportEndpoint
        // always resolves a user run's hint to '' -- the payload's raw value a listener could
        // never use. getEntityType() supplies the real, always-non-empty string 'user' instead.
        $existingId = $this->findExistingUser($payload, $this->getEntityType());

        // coreFieldsForCreate() drops ID, which on this destination would otherwise rewrite
        // an unrelated account -- conventionally the site administrator, who owns id 1. The
        // update branch below sets ID itself, from the entity findExistingUser() resolved.
        $args = array_merge(
            $payload->coreFieldsForCreate(),
            [
                'display_name' => $payload->title,
                'description'  => $payload->content,
            ],
        );

        if (null !== $existingId) {
            $args['ID'] = $existingId;
            $result = wp_update_user($args);
            if ($result instanceof WP_Error) {
                return ImportResult::failed($result->get_error_message());
            }
            $userId = (int) $result;
            $this->writeAuxiliaryData($userId, $payload->importerId, $payload->compositeIdentity, $payload->meta);

            return ImportResult::updated($userId, []);
        }

        $result = wp_insert_user($args);
        if ($result instanceof WP_Error) {
            return ImportResult::failed($result->get_error_message());
        }
        if (! is_int($result) || $result <= 0) {
            return ImportResult::failed('insert_returned_zero');
        }
        $this->writeAuxiliaryData($result, $payload->importerId, $payload->compositeIdentity, $payload->meta);

        return ImportResult::created($result, []);
    }

    private function findExistingUser(DestinationPayload $payload, string $entityType): ?int
    {
        $query = new WP_User_Query([
            'number'     => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $payload->importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $payload->compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_results();
        $existingId = [] === $ids ? null : (int) $ids[0];

        return FindExistingPostFilter::apply($existingId, $payload, $entityType);
    }

    /**
     * @param int                  $userId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $userId, string $importerId, string $compositeIdentity, array $meta): void
    {
        foreach ($meta as $key => $value) {
            update_user_meta($userId, (string) $key, $value);
        }
        // Last, so our identity wins every collision -- see PostDestination for why.
        update_user_meta($userId, PostDestination::META_IMPORTER_ID, $importerId);
        update_user_meta($userId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
    }
}

// phpcs:enable
