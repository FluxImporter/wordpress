<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\UserDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class UserDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_insert_user_override'] = null;
        $GLOBALS['wp_test_update_user_override'] = null;
    }

    private function payload(array $overrides = []): DestinationPayload
    {
        $defaults = [
            'compositeIdentity' => 'sku=u1',
            'importerId'        => 'imp-1',
            'title'             => 'Alice',
            'content'           => 'Bio line',
            'coreFields'        => ['user_login' => 'alice', 'user_email' => 'a@example.com'],
            'meta'              => [],
            'taxAssignments'    => [],
            'entityHint'        => '',
        ];
        return new DestinationPayload(...array_merge($defaults, $overrides));
    }

    public function test_get_metadata(): void
    {
        $d = new UserDestination();
        self::assertSame('user', $d->getId());
        self::assertSame('User', $d->getLabel());
        self::assertSame('user', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_create_inserts_new_user_with_identity_meta(): void
    {
        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(1, $result->postId);
        self::assertSame('alice', $GLOBALS['wp_test_users'][1]['user_login']);
        self::assertSame('Alice', $GLOBALS['wp_test_users'][1]['display_name']);
        self::assertSame('Bio line', $GLOBALS['wp_test_usermeta'][1]['description']);
        self::assertSame('imp-1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_IMPORTER_ID]);
        self::assertSame('sku=u1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_UNIQUE_VALUE]);
    }

    public function test_update_path_when_identity_already_exists(): void
    {
        $GLOBALS['wp_test_users'][7] = ['ID' => 7, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_usermeta'][7] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 7;

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(7, $result->postId);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][7]['user_email']);
    }

    public function test_no_match_with_different_importer_id_inserts_new(): void
    {
        $GLOBALS['wp_test_users'][3] = ['ID' => 3, 'user_login' => 'bob'];
        $GLOBALS['wp_test_usermeta'][3] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 3;

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_role_in_core_fields_flows_through(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'a@example.com', 'role' => 'editor'],
        ]));

        self::assertSame('editor', $GLOBALS['wp_test_users'][$result->postId]['role']);
    }

    public function test_wp_insert_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_insert_user_override'] = new WP_Error('user_login_required', 'login required');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('login required', $result->error);
    }

    public function test_wp_update_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_users'][9] = ['ID' => 9, 'user_login' => 'alice'];
        $GLOBALS['wp_test_usermeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 9;
        $GLOBALS['wp_test_update_user_override'] = new WP_Error('bad_update', 'broken');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('broken', $result->error);
    }

    public function test_meta_keys_persist_through_create(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'meta' => ['external_id' => 'EX-1', 'department' => 'Sales'],
        ]));

        self::assertSame('EX-1', $GLOBALS['wp_test_usermeta'][$result->postId]['external_id']);
        self::assertSame('Sales', $GLOBALS['wp_test_usermeta'][$result->postId]['department']);
    }

    public function test_tax_assignments_are_ignored_silently(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'taxAssignments' => ['category' => [1, 2]],
        ]));

        self::assertSame('created', $result->status);
        // No fatal, no warning surfaced.
        self::assertSame([], $result->warnings);
    }
}
