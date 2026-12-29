<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Core\Container;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\WordPress\TestCase;
use ReflectionProperty;
use WP_REST_Request;
use WP_REST_Response;

/**
 * connectors.md §2.18.5 (D72): a source saved with a change into a draft mode sets each of its schedules with Publish
 * on to Publish off in the same save, and the answer counts them. A save that keeps the mode, or leaves a draft mode,
 * touches no schedule.
 */
final class DraftModeSchedulesTest extends TestCase
{
    private string $run = '';

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->run = 'dm-' . bin2hex(random_bytes(4));
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            self::provider('sanity'),
        ]));
        self::rebuild();
    }

    protected function tearDown(): void
    {
        remove_all_filters(ProviderRegistry::FILTER);
        self::rebuild();
        parent::tearDown();
    }

    public function test_a_change_into_drafts_sets_the_source_s_publishing_schedules_to_drafts(): void
    {
        $source = $this->source(['projectId' => 'p1', 'perspective' => 'published']);
        $publishing = $this->schedule($source, true);
        $other = $this->schedule($source, true);
        $drafts = $this->schedule($source, false);
        $elsewhere = $this->schedule($this->source(['projectId' => 'p2', 'perspective' => 'published']), true);
        $before = $this->find($publishing);

        $saved = $this->patch($source, ['config' => ['projectId' => 'p1', 'perspective' => 'drafts']]);
        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        self::assertEqualsCanonicalizing(
            [$publishing, $other],
            array_column($saved->get_data()['draftedSchedules'], 'id'),
        );
        // Each with its new revision, which a client re-pinning the schedule sends.
        foreach ($saved->get_data()['draftedSchedules'] as $named) {
            self::assertSame($this->find($named['id'])['revision'], $named['revision']);
        }
        self::assertSame($this->find($publishing)['name'], $saved->get_data()['draftedSchedules'][
            array_search($publishing, array_column($saved->get_data()['draftedSchedules'], 'id'), true)
        ]['name']);
        self::assertArrayNotHasKey('warnings', $saved->get_data());
        self::assertSame('drafts', $saved->get_data()['config']['perspective']);

        $after = $this->find($publishing);
        self::assertFalse($after['publish']);
        // A schedule edit: an open dialog sees it changed.
        self::assertSame($before['revision'] + 1, $after['revision']);
        self::assertSame(1, $after['updatedBy']);
        self::assertFalse($this->find($other)['publish']);
        $untouched = $this->find($drafts);
        self::assertFalse($untouched['publish']);
        self::assertSame(1, $untouched['revision']);
        self::assertTrue($this->find($elsewhere)['publish']);
    }

    public function test_a_save_that_keeps_or_leaves_the_draft_mode_touches_no_schedule(): void
    {
        $source = $this->source(['projectId' => 'p1', 'perspective' => 'drafts']);
        // Turned back on by the admin after the change into drafts.
        $schedule = $this->schedule($source, true);

        $kept = $this->patch($source, ['config' => ['projectId' => 'p9', 'perspective' => 'drafts']]);
        self::assertSame(200, $kept->get_status(), (string) wp_json_encode($kept->get_data()));
        self::assertArrayNotHasKey('draftedSchedules', $kept->get_data());
        $renamed = $this->patch($source, ['name' => $this->run . '-renamed']);
        self::assertArrayNotHasKey('draftedSchedules', $renamed->get_data());
        self::assertTrue($this->find($schedule)['publish']);
        self::assertSame(1, $this->find($schedule)['revision']);

        $left = $this->patch($source, ['config' => ['projectId' => 'p9', 'perspective' => 'published']]);
        self::assertArrayNotHasKey('draftedSchedules', $left->get_data());
        $off = $this->schedule($source, false);
        $this->patch($source, ['config' => ['projectId' => 'p9', 'perspective' => 'published', 'x' => 1]]);
        self::assertFalse($this->find($off)['publish']);
        self::assertTrue($this->find($schedule)['publish']);
    }

    public function test_a_schedule_the_save_can_t_write_is_named_in_a_warning_and_the_source_is_saved(): void
    {
        $source = $this->source(['projectId' => 'p1', 'perspective' => 'published']);
        $schedule = $this->schedule($source, true);
        $name = (string) $this->find($schedule)['name'];
        // Every write to the schedules table loses its compare-and-set, as if another save always got there first.
        $table = $GLOBALS['wpdb']->prefix . ScheduleRepository::TABLE_SUFFIX;
        $lose = static fn (string $query): string => str_starts_with(ltrim($query), 'UPDATE `' . $table . '`')
            ? $query . ' AND 1 = 0'
            : $query;
        add_filter('query', $lose);
        try {
            $saved = $this->patch($source, ['config' => ['projectId' => 'p1', 'perspective' => 'drafts']]);
        } finally {
            remove_filter('query', $lose);
        }

        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        self::assertSame('drafts', $saved->get_data()['config']['perspective']);
        self::assertArrayNotHasKey('draftedSchedules', $saved->get_data());
        self::assertSame(
            [sprintf('Schedule %s (%s) still publishes: turn Publish off in it, so it saves drafts', $name, $schedule)],
            $saved->get_data()['warnings'],
        );
        self::assertTrue($this->find($schedule)['publish']);
        $row = Plugin::getInstance()->container()->get(SourceRepository::class)->find($source);
        self::assertSame('drafts', $row['config']['perspective'] ?? null);
    }

    public function test_schedules_that_can_t_be_read_are_answered_as_unchecked_and_the_source_is_saved(): void
    {
        $source = $this->source(['projectId' => 'p1', 'perspective' => 'published']);
        $schedule = $this->schedule($source, true);
        // Reading the source's schedules fails outright.
        $table = $GLOBALS['wpdb']->prefix . ScheduleRepository::TABLE_SUFFIX;
        $fail = static function (string $query) use ($table): string {
            if (str_starts_with(ltrim($query), 'SELECT') && str_contains($query, $table)) {
                throw new \RuntimeException('schedules unavailable');
            }
            return $query;
        };
        add_filter('query', $fail);
        try {
            $saved = $this->patch($source, ['config' => ['projectId' => 'p1', 'perspective' => 'drafts']]);
        } finally {
            remove_filter('query', $fail);
        }

        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        self::assertSame('drafts', $saved->get_data()['config']['perspective']);
        self::assertArrayNotHasKey('draftedSchedules', $saved->get_data());
        self::assertSame(
            [
                "The schedules of this source couldn't be checked: turn Publish off in each one that publishes, so it "
                . 'saves drafts',
            ],
            $saved->get_data()['warnings'],
        );
        self::assertTrue($this->find($schedule)['publish']);
    }

    private static function provider(string $kind): SourceProviderInterface
    {
        return new class ($kind) implements SourceProviderInterface {
            public function __construct(private readonly string $kind)
            {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new \LogicException('not fetched');
            }
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    private function source(array $config): string
    {
        $row = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name'   => $this->run . '-' . wp_rand(),
            'kind'   => 'sanity',
            'config' => $config,
        ]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function schedule(string $source, bool $publish): string
    {
        $schedule = Plugin::getInstance()->container()->get(ScheduleRepository::class)->create([
            'name'             => $this->run . '-' . wp_rand(),
            'templateId'       => 't-' . $this->run,
            'templateRevision' => 1,
            'sourceId'         => $source,
            'sourcePin'        => '',
            'cron'             => '0 6 * * *',
            'createdBy'        => 1,
            'armedBy'          => 1,
            'enabled'          => false,
            'publish'          => $publish,
            'missing'          => 'template',
        ]);
        self::assertIsArray($schedule);

        return (string) $schedule['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function find(string $schedule): array
    {
        $row = Plugin::getInstance()->container()->get(ScheduleRepository::class)->find($schedule);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(string $source, array $body): WP_REST_Response
    {
        $request = new WP_REST_Request('PATCH', '/flux-importer/v1/sources/' . $source);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));

        return rest_ensure_response(rest_do_request($request));
    }

    /**
     * Forgets the services the container built, and the REST server whose routes hold them, so the next request builds
     * them over the providers registered now.
     */
    private static function rebuild(): void
    {
        global $wp_rest_server;
        (new ReflectionProperty(Container::class, 'resolved'))->setValue(Plugin::getInstance()->container(), []);
        $wp_rest_server = null;
    }
}
