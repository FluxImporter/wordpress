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
        $existingId = $this->findExistingUser($payload->importerId, $payload->compositeIdentity);

        $args = array_merge(
            $payload->coreFields,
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

    private function findExistingUser(string $importerId, string $compositeIdentity): ?int
    {
        $query = new WP_User_Query([
            'number'     => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded identity lookup (two indexed meta keys)
            'meta_query' => [
                'relation' => 'AND',
                ['key' => PostDestination::META_IMPORTER_ID, 'value' => $importerId, 'compare' => '='],
                ['key' => PostDestination::META_UNIQUE_VALUE, 'value' => $compositeIdentity, 'compare' => '='],
            ],
        ]);

        $ids = $query->get_results();
        return [] === $ids ? null : (int) $ids[0];
    }

    /**
     * @param int                  $userId
     * @param string               $importerId
     * @param string               $compositeIdentity
     * @param array<string, mixed> $meta
     */
    private function writeAuxiliaryData(int $userId, string $importerId, string $compositeIdentity, array $meta): void
    {
        update_user_meta($userId, PostDestination::META_IMPORTER_ID, $importerId);
        update_user_meta($userId, PostDestination::META_UNIQUE_VALUE, $compositeIdentity);
        foreach ($meta as $key => $value) {
            update_user_meta($userId, (string) $key, $value);
        }
    }
}

// phpcs:enable
