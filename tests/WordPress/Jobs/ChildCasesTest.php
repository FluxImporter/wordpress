<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\Support\ChildCases;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Post;

/**
 * The job cases of `tests/Fixtures/shared/children-cases.json` (template-format.md §13.2-§13.5) on a real WordPress:
 * each case's runs give the same rows, counters, job warnings and posts as on EmDash.
 *
 * How EmDash's terms read here: a collection is a post type of the same name, `published` / `trashed` / `draft` the
 * statuses `publish` / `trash` / `draft`, and a reference to the parent entry (`["eN"]`) the parent's post ID (a dry
 * run's planned parent: its key). A `batches` count of batch size `n` is `n × batches` steps of no time, one unit each.
 * `refuse` refuses the matching children's insert through `wp_insert_post_empty_content`, whose error differs from
 * EmDash's: only the row's status and action are compared then. The case `a retry re-writes only the failed child` is
 * skipped: WordPress has no retry of failed records. `edit` is an editor's save through `wp_update_post()`: the
 * title as the post's, any other field as its meta.
 */
final class ChildCasesTest extends TestCase
{
    use JobFixtures;

    /** @var list<string> Keys whose insert the site refuses (`refuse`). */
    private array $refused = [];

    private int $locker = 0;

    /** The post a plugin refuses to trash (`block`), 0 for none. */
    private int $blocked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        foreach (['courses', 'sessions', 'tutors'] as $type) {
            register_post_type($type, ['public' => true, 'supports' => ['title', 'editor', 'custom-fields']]);
        }
        add_filter('wp_insert_post_empty_content', [$this, 'refuse'], 10, 2);
        add_filter('pre_trash_post', [$this, 'block'], 10, 2);
    }

    protected function tearDown(): void
    {
        remove_filter('wp_insert_post_empty_content', [$this, 'refuse'], 10);
        remove_filter('pre_trash_post', [$this, 'block'], 10);
        foreach (['courses', 'sessions', 'tutors'] as $type) {
            unregister_post_type($type);
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $post
     */
    public function refuse(bool $empty, array $post): bool
    {
        $key = $post['meta_input'][Migrator::META_KEY] ?? null;
        if (null === $key && isset($post['ID'])) {
            // An update: the post's own key.
            $key = (string) get_post_meta((int) $post['ID'], Migrator::META_KEY, true);
        }

        return $empty || (is_string($key) && in_array(wp_unslash($key), $this->refused, true));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function cases(): array
    {
        [$values, $templates] = ChildCases::load();
        $rows = [];
        foreach (['runs', 'rollbacks'] as $group) {
            foreach ((array) $values[$group] as $i => $case) {
                $rows[$group . ': ' . $case['name']] = [$group, $case, (array) $templates[$group][$i]];
            }
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(30 + 2, self::cases());
    }

    /**
     * @param array<string, mixed> $case     In `JsonValue::decode` form.
     * @param array<string, mixed> $template The case in `decodeTemplate` form.
     */
    #[DataProvider('cases')]
    public function test_children_case(string $group, array $case, array $template): void
    {
        if ('a retry re-writes only the failed child' === $case['name']) {
            self::markTestSkipped('WordPress has no retry of failed records.');
        }
        $templateId = $this->saveTemplate($case['name'], ChildCases::template($template['template']));
        $jobId = 0;
        foreach ($case['steps'] as $step) {
            if (array_key_exists('refuse', $step)) {
                $this->refused = null === $step['refuse']
                    ? []
                    : self::matching($case['steps'], $step['refuse'], (array) $case['template']['children']['sessions']['key']);
            } elseif (isset($step['lock'])) {
                $this->lock((string) $step['lock']['collection'], (string) $step['lock']['key']);
            } elseif (isset($step['block'])) {
                $this->blocked = self::post((string) $step['block']['collection'], (string) $step['block']['key'])->ID;
            } elseif (isset($step['edit'])) {
                $this->edit((string) $step['edit']['collection'], (string) $step['edit']['key'], (array) $step['edit']['data']);
            } elseif (isset($step['run'])) {
                $jobId = $this->runStep($templateId, $step);
            }
        }
        if ('rollbacks' === $group) {
            $jobId = $this->rollBack($jobId);
        }

        $this->check($case['result'], $jobId, null !== $this->refused && [] !== $this->refused);
    }

    /**
     * One `run` step: a real run (or a dry run with `dryRun`) of the records, to its end or for `batches`.
     *
     * @param array<string, mixed> $step
     */
    private function runStep(string $templateId, array $step): int
    {
        $options = (array) ($step['options'] ?? []);
        $json = JsonValue::encode(['courses' => $step['run']]);
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $this->tempFile($json)), array_filter([
            'origin' => 'cli',
            'dryRun' => true === ($options['dryRun'] ?? false) ? true : null,
            'onlyKey' => $options['onlyKey'] ?? null,
        ], static fn (mixed $v): bool => null !== $v));
        if (isset($step['batches'])) {
            $steps = (int) $step['batches'] * (int) ($options['batchSize'] ?? 1);
            for ($i = 0; $i < $steps; ++$i) {
                self::runner()->step($id, 0.0);
            }
            return $id;
        }
        for ($i = 0; $i < 500 && self::runner()->step($id, isset($options['batchSize']) ? 0.0 : 30.0)->more; ++$i) {
            // Stepped to its end.
        }

        return $id;
    }

    private function rollBack(int $importId): int
    {
        $created = $this->call('POST', '/jobs/' . $importId . '/rollback');
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (int) $created->get_data()['id'];
        for ($i = 0; $i < 500 && self::runner()->step($id, 30.0)->more; ++$i) {
            // Stepped to its end.
        }

        return $id;
    }

    /**
     * The keys of the children the steps' records hold with the fields `$fields` (EmDash's `refuse`).
     *
     * @param  list<array<string, mixed>> $steps
     * @param  array<string, mixed>       $fields
     * @param  array<string, mixed>       $key    The sessions map's key: `from` a session field, or joined to the parent's.
     * @return list<string>
     */
    private static function matching(array $steps, array $fields, array $key): array
    {
        $keys = [];
        foreach ($steps as $step) {
            foreach ((array) ($step['run'] ?? []) as $course) {
                foreach ((array) ($course['sessions'] ?? []) as $session) {
                    if ([] === array_diff_assoc($fields, array_intersect_key($session, $fields))) {
                        $keys[] = isset($key['from'])
                            ? (string) $session[$key['from']]
                            : $course['id'] . '-' . $session['id'];
                    }
                }
            }
        }

        return $keys;
    }

    /**
     * A plugin that refuses to trash the blocked post, as EmDash's `content:beforeDelete` plugin of the fixture does.
     */
    public function block(mixed $check, \WP_Post $post): mixed
    {
        return $post->ID === $this->blocked ? new \WP_Error('blocked', 'The course has enrolments') : $check;
    }

    /**
     * An editor saves the post with these fields (`edit`), in one `wp_update_post()`: the title as the post's, any other
     * field as its meta.
     *
     * @param array<string, mixed> $data
     */
    private function edit(string $type, string $key, array $data): void
    {
        $save = ['ID' => self::post($type, $key)->ID, 'meta_input' => []];
        foreach ($data as $name => $value) {
            $target = ChildCases::field((string) $name);
            if ('post_title' === $target) {
                $save['post_title'] = (string) $value;
            } else {
                $save['meta_input'][substr($target, 5)] = is_scalar($value) ? (string) $value : $value;
            }
        }
        // One save, as the editor makes it.
        wp_update_post(wp_slash($save));
    }

    private function lock(string $type, string $key): void
    {
        if (0 === $this->locker) {
            $this->locker = (int) wp_insert_user([
                'user_login' => 'locker',
                'user_pass' => wp_generate_password(),
                'role' => 'editor',
            ]);
        }
        update_post_meta(self::post($type, $key)->ID, '_edit_lock', time() . ':' . $this->locker);
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function check(array $expected, int $jobId, bool $refusing): void
    {
        $job = self::runner()->get($jobId);
        self::assertIsArray($job);
        $raw = self::jobRows()->find($jobId);
        self::assertIsArray($raw);
        self::assertSame($expected['status'], $job['status'], (string) wp_json_encode($job['error'] ?? $job));
        $rows = self::rows($jobId);
        self::assertSame(
            array_map([self::class, 'expectedRow'], $expected['rows']),
            array_map(
                static fn (RecordRow $row, int $i): array => self::actualRow($row, $expected['rows'][$i] ?? [], $refusing),
                $rows,
                array_keys($rows),
            ),
        );
        foreach ($expected['rows'] as $i => $row) {
            if (isset($row['changes'])) {
                $this->checkChanges($row['changes'], $rows[$i], $raw);
            }
        }
        if (isset($expected['counters'])) {
            $counters = [];
            foreach ($expected['counters'] as $name => $n) {
                $counters[$name] = (int) ($job['counters'][$name] ?? 0);
            }
            self::assertSame($expected['counters'], $counters);
            foreach ($job['counters'] as $name => $n) {
                if (! isset($expected['counters'][$name])) {
                    self::assertSame(0, $n, 'counter ' . $name);
                }
            }
        }
        if (isset($expected['warnings'])) {
            self::assertSame($expected['warnings'], array_values(array_diff(
                (array) $job['warnings'],
                [],
            )));
        }
        if (isset($expected['refused'])) {
            self::assertSame($expected['refused'], $raw['stats']['childMissing']['refused'] ?? null);
        }
        if (isset($expected['childCursor'])) {
            self::assertSame($expected['childCursor'], $raw['stats']['childCursor'] ?? null);
        }
        // A rollback moves what the import created to the Trash, where EmDash deletes it.
        self::assertSame(self::expectedSite((array) $expected['site']), self::site('reverted' === ($rows[0]->status ?? null)));
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function expectedRow(array $row): array
    {
        $out = ['key' => $row['key'], 'status' => $row['status']];
        if (isset($row['action'])) {
            $out['action'] = 'revert' === $row['action'] ? 'restore' : $row['action'];
        }
        if (isset($row['map'])) {
            $out['map'] = $row['map'];
            $out['parent'] = $row['parent'];
        }
        if (isset($row['errors'])) {
            $out['errors'] = $row['errors'];
        }
        if (isset($row['warnings'])) {
            // A warning's field as WordPress targets it.
            $out['warnings'] = array_map(
                static fn (array $w): array => isset($w['field'])
                    ? ['field' => ChildCases::field((string) $w['field'])] + $w
                    : $w,
                $row['warnings'],
            );
        }

        return $out;
    }

    /**
     * The row in `expectedRow()`'s shape, with what the case compares of it.
     *
     * @param  array<string, mixed> $like The expected row at the same place.
     * @return array<string, mixed>
     */
    private static function actualRow(RecordRow $row, array $like, bool $refusing): array
    {
        $out = ['key' => $row->sourceKey, 'status' => $row->status];
        if (isset($like['action'])) {
            $out['action'] = $row->action;
        }
        if (null !== $row->childMap) {
            $out['map'] = $row->childMap;
            $out['parent'] = $row->parentKey;
        }
        if (isset($like['errors'])) {
            $out['errors'] = $refusing && RecordRow::FAILED === $row->status
                ? $like['errors']
                : array_map(
                    static fn (array $e): array => array_intersect_key($e, ['field' => 1, 'code' => 1, 'message' => 1]),
                    $row->errors,
                );
        }
        if (isset($like['warnings'])) {
            // The field only where EmDash's warning names one.
            $out['warnings'] = array_map(
                static fn (array $w, int $i): array => (isset($like['warnings'][$i]['field']) && isset($w['field'])
                    ? ['field' => $w['field']]
                    : []) + ['code' => $w['code'], 'message' => $w['message']],
                $row->warnings,
                array_keys($row->warnings),
            );
        }

        return $out;
    }

    /**
     * A row's changes: the same fields, as WordPress targets them, with the same values; a date as the instant it
     * names, and the parent link as the parent's post ID (a dry run's planned parent: its key).
     *
     * @param list<array<string, mixed>> $expected
     * @param array<string, mixed>       $job
     */
    private function checkChanges(array $expected, RecordRow $row, array $job): void
    {
        $fields = array_map(static fn (array $c): string => ChildCases::field((string) $c['field']), $expected);
        self::assertSame($fields, array_column($row->changes, 'field'), (string) $row->sourceKey);
        foreach ($expected as $i => $change) {
            $actual = $row->changes[$i];
            if ('course' === $change['field']) {
                $parent = self::post('courses', (string) $row->parentKey, false);
                $planned = null === $parent || RecordRow::PLANNED === $row->status && null === $parent;
                self::assertSame($planned ? $row->parentKey : $parent->ID, $actual['after']);
                continue;
            }
            if ('starts_at' === $change['field']) {
                self::assertSame(strtotime((string) $change['after']), strtotime((string) $actual['after']));
                continue;
            }
            // WordPress keeps meta as text: a number read back from it is its text.
            $before = is_int($change['before']) || is_float($change['before']) ? (string) $change['before'] : $change['before'];
            self::assertSame([$before, $change['after']], [$actual['before'], $actual['after']], $fields[$i]);
        }
        unset($job);
    }

    /**
     * @param  array<string, array<string, string>> $site
     * @return array<string, array<string, string>>
     */
    private static function expectedSite(array $site): array
    {
        $statuses = ['published' => 'publish', 'trashed' => 'trash', 'draft' => 'draft'];
        $out = [];
        foreach (['courses', 'sessions', 'tutors'] as $type) {
            $posts = [];
            foreach ((array) ($site[$type] ?? []) as $key => $status) {
                $posts[(string) $key] = $statuses[$status] ?? $status;
            }
            ksort($posts);
            $out[$type] = $posts;
        }

        return $out;
    }

    /**
     * Each post type's posts by key, with their status.
     *
     * @return array<string, array<string, string>>
     */
    private static function site(bool $rollback = false): array
    {
        $out = [];
        foreach (['courses', 'sessions', 'tutors'] as $type) {
            $posts = [];
            $status = $rollback ? 'any' : 'any,trash';
            foreach (get_posts(['post_type' => $type, 'post_status' => $status, 'numberposts' => -1]) as $post) {
                $posts[(string) get_post_meta($post->ID, Migrator::META_KEY, true)] = $post->post_status;
            }
            ksort($posts);
            $out[$type] = $posts;
        }

        return $out;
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
