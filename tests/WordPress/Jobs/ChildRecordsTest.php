<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Owner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Post;

/**
 * Child records on a real WordPress (parity slice 15, template-format.md §13): each child a post of its map's type
 * linked to its parent's post, fingerprinted, journalled and rolled back on its own; a child that leaves the feed left
 * alone or removed under the parents read; the hooks naming the parent; a record with more than 1,000 children failed.
 */
final class ChildRecordsTest extends TestCase
{
    use JobFixtures;

    /** @var list<array{0: string, 1: int, 2: array<string, mixed>}> */
    private array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        register_post_type('courses', ['public' => true, 'supports' => ['title', 'custom-fields']]);
        register_post_type('sessions', ['public' => true, 'supports' => ['title', 'custom-fields']]);
        add_action(Hooks::RECORD_WRITTEN, [$this, 'written'], 10, 2);
        add_action(Hooks::RECORD_REMOVED, [$this, 'removed'], 10, 2);
    }

    protected function tearDown(): void
    {
        remove_action(Hooks::RECORD_WRITTEN, [$this, 'written'], 10);
        remove_action(Hooks::RECORD_REMOVED, [$this, 'removed'], 10);
        unregister_post_type('courses');
        unregister_post_type('sessions');
        $this->removeTempFiles();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function written(int $id, array $context): void
    {
        $this->fired[] = ['written', $id, $context];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function removed(int $id, array $context): void
    {
        $this->fired[] = ['removed', $id, $context];
    }

    public function test_children_written_as_posts_linked_to_parent(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template());

        $job = $this->runJob($templateId, [self::course('C1', [1 => 10, 2 => 20])]);

        self::assertSame('completed', $job['status']);
        self::assertSame(
            ['created' => 1, 'childrenCreated' => 2, 'childrenUpdated' => 0, 'childrenRemoved' => 0],
            array_intersect_key($job['counters'], array_flip(['created', 'childrenCreated', 'childrenUpdated', 'childrenRemoved'])),
        );
        $course = self::post('courses', 'C1');
        foreach (['C1-1' => '10', 'C1-2' => '20'] as $key => $seats) {
            $session = self::post('sessions', $key);
            self::assertSame((string) $course->ID, get_post_meta($session->ID, '_course_id', true), $key);
            self::assertSame($seats, get_post_meta($session->ID, 'seats', true));
            self::assertSame('sessions:' . $course->ID, get_post_meta($session->ID, Owner::META_PARENT, true));
            self::assertNotEmpty(get_post_meta($session->ID, Fingerprints::META_KEY, true), 'fingerprinted');
        }
        self::assertSame(
            [['C1', null, null], ['C1-1', 'sessions', 'C1'], ['C1-2', 'sessions', 'C1']],
            array_map(static fn (RecordRow $r): array => [$r->sourceKey, $r->childMap, $r->parentKey], self::rows((int) $job['id'])),
        );
    }

    public function test_changed_child_updates_only_that_child(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template());
        $this->runJob($templateId, [self::course('C1', [1 => 10, 2 => 20])]);
        $kept = self::post('sessions', 'C1-2');

        $job = $this->runJob($templateId, [self::course('C1', [1 => 11, 2 => 20])]);

        self::assertSame(
            [['C1', 'unchanged'], ['C1-1', 'updated'], ['C1-2', 'unchanged']],
            array_map(static fn (RecordRow $r): array => [$r->sourceKey, $r->status], self::rows((int) $job['id'])),
        );
        self::assertSame([['field' => 'meta:seats', 'before' => '10', 'after' => 11]], self::rows((int) $job['id'])[1]->changes);
        self::assertSame(
            ['updated' => 0, 'unchanged' => 1, 'childrenCreated' => 0, 'childrenUpdated' => 1],
            array_intersect_key($job['counters'], array_flip(['updated', 'unchanged', 'childrenCreated', 'childrenUpdated'])),
            'an unchanged child counts nowhere',
        );
        self::assertSame('11', get_post_meta(self::post('sessions', 'C1-1')->ID, 'seats', true));
        self::assertSame($kept->post_modified_gmt, self::post('sessions', 'C1-2')->post_modified_gmt);
    }

    public function test_child_leaving_feed_trashed_scoped_to_parent(): void
    {
        $leave = $this->saveTemplate('Leave', self::template());
        $this->runJob($leave, [self::course('L1', [1 => 1, 2 => 2])]);
        $this->runJob($leave, [self::course('L1', [1 => 1])]);
        self::assertSame('publish', self::post('sessions', 'L1-2')->post_status, 'missing leave, the default');

        $trash = $this->saveTemplate('Trash', self::template(['missing' => 'trash', 'maxPercent' => 100]));
        $this->runJob($trash, [self::course('C1', [1 => 1, 2 => 2]), self::course('C2', [1 => 1, 2 => 2])]);
        $job = $this->runJob($trash, [self::course('C1', [1 => 1])]);

        self::assertSame('trash', self::post('sessions', 'C1-2')->post_status);
        self::assertSame('publish', self::post('sessions', 'C1-1')->post_status);
        foreach (['C2-1', 'C2-2'] as $key) {
            self::assertSame('publish', self::post('sessions', $key)->post_status, 'C2 was not read: its children stay');
        }
        self::assertSame(1, $job['counters']['childrenRemoved']);
        $removed = array_values(array_filter(self::rows((int) $job['id']), static fn (RecordRow $r): bool => 'removed' === $r->status));
        self::assertSame([['C1-2', 'trash', 'sessions', 'C1']], array_map(
            static fn (RecordRow $r): array => [$r->sourceKey, $r->action, $r->childMap, $r->parentKey],
            $removed,
        ));
    }

    public function test_rollback_restores_children(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template(['missing' => 'trash', 'maxPercent' => 100]));
        $first = $this->runJob($templateId, [self::course('C1', [1 => 10, 2 => 20, 3 => 30])]);
        $second = $this->runJob($templateId, [self::course('C1', [1 => 11, 2 => 20])]);
        self::assertSame('trash', self::post('sessions', 'C1-3')->post_status);

        $this->rollBack((int) $second['id']);
        self::assertSame('10', get_post_meta(self::post('sessions', 'C1-1')->ID, 'seats', true), 'the update undone');
        self::assertSame('publish', self::post('sessions', 'C1-3')->post_status, 'the removal undone');

        // A rollback moves what the import created to the Trash.
        $removed = [];
        $track = static function (int $id) use (&$removed): void {
            $removed[] = get_post_type($id);
        };
        add_action('trashed_post', $track);
        $this->rollBack((int) $first['id']);
        remove_action('trashed_post', $track);
        self::assertSame(['sessions', 'sessions', 'sessions', 'courses'], $removed, 'children go before their parent');
        self::assertSame([], get_posts(['post_type' => ['courses', 'sessions'], 'post_status' => 'any']));
    }

    public function test_more_than_1000_children_fails_record(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template());
        $many = [];
        for ($n = 1; $n <= 1001; ++$n) {
            $many[$n] = 1;
        }

        $job = $this->runJob($templateId, [self::course('C1', $many), self::course('C2', [1 => 1])]);

        $rows = self::rows((int) $job['id']);
        self::assertSame(['C1', RecordRow::FAILED], [$rows[0]->sourceKey, $rows[0]->status]);
        self::assertSame(
            [['code' => 'too_many_children', 'message' => 'The record has 1001 children; the limit is 1,000']],
            $rows[0]->errors,
        );
        self::assertNull(self::post('courses', 'C1', false), 'nothing of the record is written');
        self::assertSame([], get_posts(['post_type' => 'sessions', 'meta_key' => '_course_id', 'numberposts' => 5, 'meta_value' => '0']));
        self::assertSame(1, $job['counters']['failed']);
        self::assertSame(['created' => 1, 'childrenCreated' => 1], array_intersect_key($job['counters'], array_flip(['created', 'childrenCreated'])));
    }

    public function test_child_hooks_carry_parent_id(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template(['missing' => 'trash', 'maxPercent' => 100]));
        $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2])]);
        $course = self::post('courses', 'C1')->ID;

        $written = array_values(array_filter($this->fired, static fn (array $f): bool => 'written' === $f[0]));
        self::assertSame(
            [['C1', null], ['C1-1', $course], ['C1-2', $course]],
            array_map(static fn (array $f): array => [$f[2]['key'], $f[2]['parent_id'] ?? null], $written),
        );

        $this->fired = [];
        $this->runJob($templateId, [self::course('C1', [1 => 1])]);
        self::assertSame(
            [['removed', 'C1-2', $course, 'trash']],
            array_map(static fn (array $f): array => [$f[0], $f[2]['key'], $f[2]['parent_id'] ?? null, $f[2]['action']], $this->fired),
        );
    }

    public function test_parent_filter_never_applies_to_children(): void
    {
        $template = self::template(['missing' => 'trash', 'maxPercent' => 100]);
        $template['source']['filter'] = "status = 'open'";
        $templateId = $this->saveTemplate('Open courses', $template);

        $job = $this->runJob($templateId, [
            ['status' => 'open'] + self::course('C1', [1 => 1, 2 => 2]),
            ['status' => 'closed'] + self::course('C2', [1 => 1]),
        ]);

        self::assertSame(['created' => 1, 'filtered' => 1, 'childrenCreated' => 2], array_intersect_key(
            $job['counters'],
            array_flip(['created', 'filtered', 'childrenCreated']),
        ));
        self::assertSame('publish', self::post('sessions', 'C1-2')->post_status);
        self::assertNull(self::post('sessions', 'C2-1', false));
    }

    public function test_blocked_parent_trash_leaves_children_untouched(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template(
            ['missing' => 'trash'],
            ['owner' => 'courses', 'missing' => ['action' => 'trash', 'maxPercent' => 100]],
        ));
        $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2]), self::course('C2', [1 => 1])]);
        $blocked = self::post('courses', 'C1')->ID;
        $block = static fn (mixed $trash, WP_Post $post): mixed => $post->ID === $blocked ? false : $trash;
        add_filter('pre_trash_post', $block, 10, 2);

        $job = $this->runJob($templateId, [self::course('C2', [1 => 1])]);
        remove_filter('pre_trash_post', $block, 10);

        self::assertSame('publish', get_post_status($blocked));
        self::assertSame(['publish', 'publish'], [
            self::post('sessions', 'C1-1')->post_status,
            self::post('sessions', 'C1-2')->post_status,
        ], 'a parent a plugin keeps keeps its children');
        $rows = array_map(static fn (RecordRow $r): array => [$r->sourceKey, $r->status], self::rows((int) $job['id']));
        self::assertContains(['C1', RecordRow::FAILED], $rows);
        self::assertNotContains('C1-1', array_column($rows, 0), 'the children get no rows');
        self::assertSame(0, $job['counters']['childrenRemoved']);
    }

    public function test_cascade_rolls_back_parent_before_children_and_resumes(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template(
            ['missing' => 'trash'],
            ['owner' => 'courses', 'missing' => ['action' => 'trash', 'maxPercent' => 100]],
        ));
        $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2, 3 => 3]), self::course('C2', [1 => 1])]);

        // One unit a step: the cascade stops among the children and goes on where it stopped.
        $job = $this->runJob($templateId, [self::course('C2', [1 => 1])], [], 0.0);

        self::assertSame(
            [['C2', null], ['C2-1', 'sessions'], ['C1-1', 'sessions'], ['C1-2', 'sessions'], ['C1-3', 'sessions'], ['C1', null]],
            array_map(static fn (RecordRow $r): array => [$r->sourceKey, $r->childMap], self::rows((int) $job['id'])),
            'the children sort before the parent they went with',
        );
        self::assertSame([1, 3], [$job['counters']['removed'], $job['counters']['childrenRemoved']]);

        $restored = [];
        $track = static function (int $id) use (&$restored): void {
            $restored[] = (string) get_post_meta($id, Migrator::META_KEY, true);
        };
        add_action('untrashed_post', $track);
        $this->rollBack((int) $job['id']);
        remove_action('untrashed_post', $track);
        self::assertSame('C1', $restored[0], 'the parent comes back first');
        self::assertEqualsCanonicalizing(['C1', 'C1-1', 'C1-2', 'C1-3'], $restored);
    }

    public function test_a_child_found_gone_stops_counting(): void
    {
        $templateId = $this->saveTemplate('Courses', self::template(['missing' => 'trash']));
        $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5])]);
        wp_trash_post(self::post('sessions', 'C1-5')->ID);

        $quiet = $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2, 3 => 3, 4 => 4])]);
        self::assertSame([], $quiet['warnings'], 'a child in the Trash is no candidate');

        $job = $this->runJob($templateId, [self::course('C1', [1 => 1, 2 => 2, 3 => 3])]);
        self::assertSame([], $job['warnings'], '1 of 4 is within 25%');
        self::assertSame('trash', self::post('sessions', 'C1-4')->post_status);
    }

    /**
     * @param  array<string, mixed> $map  Keys of the sessions map to set.
     * @param  array<string, mixed> $rules
     * @return array<string, mixed>
     */
    private static function template(array $map = [], array $rules = []): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'json', 'records' => 'courses'],
            'target' => ['entity' => 'post', 'postType' => 'courses'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'id']],
            'children' => [
                'sessions' => $map + [
                    'from' => 'sessions',
                    'target' => ['entity' => 'post', 'postType' => 'sessions'],
                    'key' => ['expr' => "\$parent.id & '-' & id"],
                    'fields' => [
                        'post_title' => ['type' => 'text', 'expr' => "\$parent.id & ' session ' & id"],
                        'meta:seats' => ['type' => 'number', 'from' => 'seats'],
                    ],
                    'parent' => 'meta:_course_id',
                ],
            ],
        ] + ([] === $rules ? [] : ['rules' => $rules]);
    }

    /**
     * @param  array<int, int> $sessions Seats by session id.
     * @return array<string, mixed>
     */
    private static function course(string $id, array $sessions): array
    {
        $list = [];
        foreach ($sessions as $n => $seats) {
            $list[] = ['id' => (string) $n, 'seats' => $seats];
        }

        return ['id' => $id, 'sessions' => $list];
    }

    /**
     * A real run of the courses, stepped to its end; `$seconds` 0 steps one unit at a time.
     *
     * @param  list<array<string, mixed>> $courses
     * @param  array<string, mixed>       $options
     * @return array<string, mixed>
     */
    private function runJob(string $templateId, array $courses, array $options = [], float $seconds = 30.0): array
    {
        $file = $this->tempFile(JsonValue::encode(['courses' => $courses]));
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $file), ['origin' => 'cli'] + $options);
        for ($i = 0; $i < 500 && self::runner()->step($id, $seconds)->more; ++$i) {
            // Stepped to its end.
        }
        $job = self::runner()->get($id);
        self::assertIsArray($job);
        self::assertSame('completed', $job['status'], (string) wp_json_encode($job['error'] ?? null));

        return $job;
    }

    private function rollBack(int $importId): void
    {
        $created = $this->call('POST', '/jobs/' . $importId . '/rollback');
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $done = $this->drive((int) $created->get_data()['id']);
        self::assertSame('completed', $done['status']);
    }

    private static function post(string $type, string $key, bool $required = true): ?WP_Post
    {
        $posts = get_posts([
            'post_type' => $type,
            'post_status' => 'any,trash',
            'numberposts' => -1,
            'meta_key' => Migrator::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery
            'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
        ]);
        if ($required) {
            self::assertCount(1, $posts, $type . ' ' . $key);
        }

        return $posts[0] ?? null;
    }
}
