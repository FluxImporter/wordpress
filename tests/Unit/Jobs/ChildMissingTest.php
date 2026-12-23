<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\ChildMissing;
use FluxImporter\Jobs\JobCounters;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Missing;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Template\Template;
use PHPUnit\Framework\TestCase;

/**
 * What the child step and the cascade decide without the site (template-format.md §13.3, §13.4): which maps remove,
 * the milder of two actions, the counters a child's row counts toward, and the row seqs a job of a template with
 * children keeps.
 */
final class ChildMissingTest extends TestCase
{
    public function test_the_cascade_takes_the_milder_action(): void
    {
        $pairs = [];
        foreach (['unpublish', 'trash'] as $parent) {
            foreach (['leave', 'unpublish', 'trash'] as $map) {
                $pairs[$parent . '/' . $map] = ChildMissing::milder($parent, $map);
            }
        }

        self::assertSame([
            'unpublish/leave' => null,
            'unpublish/unpublish' => 'unpublish',
            'unpublish/trash' => 'unpublish',
            'trash/leave' => null,
            'trash/unpublish' => 'unpublish',
            'trash/trash' => 'trash',
        ], $pairs);
    }

    public function test_removing_and_cascading_maps_in_template_order(): void
    {
        $t = self::template(['a' => 'trash', 'b' => null, 'c' => 'unpublish']);

        self::assertSame(['a' => 'trash'], ChildMissing::removingMaps(self::template(['a' => 'trash', 'b' => 'leave'])));
        self::assertSame(['a' => 'trash', 'c' => 'unpublish'], ChildMissing::removingMaps($t));
        self::assertSame(['a' => 'unpublish', 'c' => 'unpublish'], ChildMissing::cascadeMaps($t, 'unpublish'));
        self::assertSame(['a' => 'trash', 'c' => 'unpublish'], ChildMissing::cascadeMaps($t, 'trash'));
    }

    public function test_the_step_starts_after_every_row_and_settles_only_a_real_act_stage(): void
    {
        $start = ChildMissing::start(4096, 2048);

        self::assertSame(['count', 0, 4096, 2048, 0, 0, null, []], [
            $start['stage'],
            $start['map'],
            $start['fromSeq'],
            $start['readEnd'],
            $start['rows'],
            $start['nextSeq'],
            $start['at'],
            $start['refused'],
        ]);
        $job = ['kind' => 'import', 'dryRun' => false, 'stats' => ['childMissing' => ['stage' => 'act'] + $start]];
        self::assertTrue(ChildMissing::settles($job));
        self::assertFalse(ChildMissing::settles(['dryRun' => true] + $job));
        self::assertSame('No record listed any sessions, so none were removed', ChildMissing::emptyMapWarning('sessions'));
    }

    public function test_a_childs_counters_and_row_seqs(): void
    {
        $child = static fn (string $status, ?string $action = null): ?string => (new RecordRow(
            $status,
            'k',
            1,
            $action,
            [],
            [],
            [],
            0,
            null,
            null,
            'sessions',
            'C1',
        ))->counter();

        self::assertSame(
            ['childrenCreated', 'childrenUpdated', null, 'childrenRemoved', 'failed', 'locked', 'childrenCreated'],
            [
                $child(RecordRow::CREATED),
                $child(RecordRow::UPDATED),
                $child(RecordRow::UNCHANGED),
                $child(RecordRow::REMOVED),
                $child(RecordRow::FAILED),
                $child(RecordRow::LOCKED),
                $child(RecordRow::PLANNED, 'create'),
            ],
        );
        self::assertSame([null, 'childrenCreated', 'failed'], [
            RecordRow::childCounter('unchanged'),
            RecordRow::childCounter('created'),
            RecordRow::childCounter('failed'),
        ]);
        self::assertSame(
            ['childMap' => 'sessions', 'parentKey' => 'C1'],
            array_intersect_key((new RecordRow('created', 'k', null, null, [], [], [], 0, null, null, 'sessions', 'C1'))
                ->toArray(), ['childMap' => 1, 'parentKey' => 1]),
        );
        self::assertArrayNotHasKey('childMap', (new RecordRow('created'))->toArray());
        self::assertArrayHasKey('childrenCreated', JobCounters::of([], true));
        self::assertArrayNotHasKey('childrenCreated', JobCounters::of([]));
        self::assertSame([1, 1024], [JobRunner::slots(['stats' => []]), JobRunner::slots(['stats' => ['childSlots' => 1024]])]);
        self::assertSame([1, 1048576], [Missing::block(['stats' => []]), Missing::block(['stats' => ['childSlots' => 1024]])]);
    }

    /**
     * @param array<string, ?string> $maps Each map's `missing`.
     */
    private static function template(array $maps): Template
    {
        $children = [];
        foreach ($maps as $name => $missing) {
            $children[$name] = array_filter([
                'from' => $name,
                'target' => ['entity' => 'post', 'postType' => $name],
                'key' => ['from' => 'id'],
                'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
                'parent' => 'meta:_parent',
                'missing' => $missing,
            ], static fn (mixed $v): bool => null !== $v);
        }

        return Template::fromValidated([
            'version' => 1,
            'source' => ['format' => 'json'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'children' => $children,
        ]);
    }
}
