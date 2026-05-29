<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Destination\PostDestination;
use FluxImporter\Importer\ReconciliationService;
use PHPUnit\Framework\TestCase;

final class ReconciliationServiceTest extends TestCase
{
    private ReconciliationService $service;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_update_override'] = null;
        $this->service = new ReconciliationService();
    }

    private function seedPost(int $id, string $importerId, string $compositeIdentity, string $status = 'publish'): void
    {
        $GLOBALS['wp_test_posts'][$id] = ['ID' => $id, 'post_status' => $status, 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][$id][PostDestination::META_IMPORTER_ID] = $importerId;
        $GLOBALS['wp_test_postmeta'][$id][PostDestination::META_UNIQUE_VALUE] = $compositeIdentity;
        $GLOBALS['wp_test_post_id_seq'] = max($GLOBALS['wp_test_post_id_seq'], $id);
    }

    public function test_flags_post_as_removed_when_missing_from_current_set(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $this->seedPost(2, 'imp-1', 'sku=A2');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(1, $result->removed);
        self::assertSame(0, $result->restored);
        self::assertSame('removed', $GLOBALS['wp_test_posts'][2]['post_status']);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_restores_post_when_returning_to_current_set(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1', 'removed');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame(1, $result->restored);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_does_not_touch_unchanged_posts(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1']],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame(0, $result->restored);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_ignores_posts_belonging_to_other_importers(): void
    {
        $this->seedPost(1, 'imp-other', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [],
            ['sku'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][1]['post_status']);
    }

    public function test_current_set_is_returned_for_caller(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $result = $this->service->reconcile(
            'imp-1',
            [['sku' => 'A1'], ['sku' => 'A2']],
            ['sku'],
            'post',
        );
        self::assertContains('sku=A1', $result->currentSet);
        self::assertContains('sku=A2', $result->currentSet);
    }

    public function test_idempotent_on_second_run(): void
    {
        $this->seedPost(1, 'imp-1', 'sku=A1');
        $this->seedPost(2, 'imp-1', 'sku=A2');
        $first = $this->service->reconcile('imp-1', [['sku' => 'A1']], ['sku'], 'post');
        $second = $this->service->reconcile('imp-1', [['sku' => 'A1']], ['sku'], 'post');
        self::assertSame(1, $first->removed);
        self::assertSame(0, $second->removed);
    }

    public function test_composite_identity_supports_multiple_unique_fields(): void
    {
        $this->seedPost(1, 'imp-1', 'a=X' . "\x1f" . 'b=Y');
        $result = $this->service->reconcile(
            'imp-1',
            [['a' => 'X', 'b' => 'Y']],
            ['a', 'b'],
            'post',
        );
        self::assertSame(0, $result->removed);
        self::assertContains('a=X' . "\x1f" . 'b=Y', $result->currentSet);
    }
}
