<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Agent\AgentAccess;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Core\Container;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\PublishWarnings;
use FluxImporter\Tests\WordPress\TestCase;
use ReflectionProperty;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The publish warning on every job (connectors.md §2.18.5, D43, D50, D72): a job or dry run of a saved `wordpress`,
 * `shopify` or `woocommerce` source, or of a source set to read drafts, that publishes carries its resource's or
 * mode's warning, whether the wizard, a re-run, a schedule or an agent makes it, unless
 * the template carries the wizard's filter and `rules.missing: unpublish` and the job runs that rule, or the warning
 * was dismissed for the template.
 */
final class PublishWarningTest extends TestCase
{
    private const FEED = '{"id":1,"title":"Public","status":"publish","protected":false}' . "\n";

    private const VERSION_WARNING = 'Shopify answered with API version 2027-01, not 2026-10: update Flux Importer Pro';

    private string $run = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = 'pw-' . bin2hex(random_bytes(4));
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            self::provider('wordpress', []),
            // A store whose fetch gives a warning (connectors.md D49).
            self::provider('shopify', [self::VERSION_WARNING]),
            // Kinds with a draft mode (connectors.md D72).
            self::provider('sanity', []),
            self::provider('notion', []),
        ]));
        // The site's services were built before this test's provider was added: build them again with it.
        self::rebuild();
    }

    protected function tearDown(): void
    {
        remove_all_filters(ProviderRegistry::FILTER);
        self::rebuild();
        parent::tearDown();
    }

    public static function feed(): string
    {
        return self::FEED;
    }

    public function test_a_dry_run_or_re_run_of_a_wordpress_source_that_publishes_carries_the_warning(): void
    {
        wp_set_current_user(1);
        $source = $this->source('wordpress');
        $templateId = $this->template(false);

        // The wizard's dry run, and a re-run (the Jobs tab sends the earlier job's publish), go through jobs/create.
        $wizard = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source, 'origin' => 'wizard']);
        self::assertSame(201, $wizard->get_status(), (string) wp_json_encode($wizard->get_data()));
        self::assertContains(PublishWarnings::TEXT, $wizard->get_data()['warnings']);
        $rerun = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source, 'publish' => true]);
        self::assertContains(PublishWarnings::TEXT, $rerun->get_data()['warnings']);

        // Started from the dry run, the job keeps it.
        $dry = $this->call('POST', '/jobs/' . $wizard->get_data()['id'] . '/run')->get_data();
        self::assertSame('completed', $dry['status'], (string) wp_json_encode($dry));
        $started = $this->call('POST', '/jobs/' . $wizard->get_data()['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));
        self::assertContains(PublishWarnings::TEXT, $started->get_data()['warnings']);

        // The same template over a URL source has none.
        $url = $this->source('url');
        $plain = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $url]);
        self::assertSame(201, $plain->get_status(), (string) wp_json_encode($plain->get_data()));
        self::assertNotContains(PublishWarnings::TEXT, $plain->get_data()['warnings']);
    }

    public function test_the_guard_counts_only_when_the_job_runs_the_unpublish_rule(): void
    {
        wp_set_current_user(1);
        $source = $this->source('wordpress');
        $templateId = $this->template(true);
        self::assertSame(['filterInserted' => true, 'dismissed' => false], $this->record($templateId));

        $guarded = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source]);
        self::assertSame(201, $guarded->get_status(), (string) wp_json_encode($guarded->get_data()));
        self::assertNotContains(PublishWarnings::TEXT, $guarded->get_data()['warnings']);

        // missing: false runs no unpublish rule, so the template isn't guarded for this job.
        $off = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source, 'missing' => false]);
        self::assertSame(201, $off->get_status(), (string) wp_json_encode($off->get_data()));
        self::assertContains(PublishWarnings::TEXT, $off->get_data()['warnings']);

        // Re-importing one post runs no missing phase, but under the template's own rule: still guarded.
        $one = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source, 'onlyKey' => '1']);
        self::assertSame(201, $one->get_status(), (string) wp_json_encode($one->get_data()));
        self::assertNotContains(PublishWarnings::TEXT, $one->get_data()['warnings']);

        // A dismissal silences it, and a job that writes drafts never had it.
        $row = (new TemplateRepository($GLOBALS['wpdb']))->find($templateId);
        PublishWarnings::save($templateId, $row['template'] ?? null, ['dismissed' => true]);
        $dismissed = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $templateId, 'sourceId' => $source, 'missing' => false]);
        self::assertNotContains(PublishWarnings::TEXT, $dismissed->get_data()['warnings']);

        $drafts = $this->template(false, ['type' => 'text', 'expr' => "'draft'"]);
        $none = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $drafts, 'sourceId' => $source]);
        self::assertNotContains(PublishWarnings::TEXT, $none->get_data()['warnings']);
    }

    public function test_a_schedule_s_run_carries_the_warning_and_its_missing_off_unguards_the_template(): void
    {
        wp_set_current_user(1);
        $owner = (int) wp_insert_user([
            'user_login' => $this->run,
            'user_pass'  => wp_generate_password(),
            'role'       => 'administrator',
        ]);
        $source = $this->source('wordpress');
        $templateId = $this->template(true);

        $guarded = $this->scheduledJob($owner, $templateId, $source, null);
        self::assertNotContains(PublishWarnings::TEXT, $guarded['warnings']);

        $off = $this->scheduledJob($owner, $templateId, $source, false);
        self::assertContains(PublishWarnings::TEXT, $off['warnings']);
    }

    public function test_a_dismissal_keeps_the_template_s_revision_so_its_schedule_still_runs(): void
    {
        wp_set_current_user(1);
        $owner = (int) wp_insert_user([
            'user_login' => $this->run,
            'user_pass'  => wp_generate_password(),
            'role'       => 'administrator',
        ]);
        $source = $this->source('wordpress');
        $templateId = $this->template(false);
        $before = (new TemplateRepository($GLOBALS['wpdb']))->find($templateId);

        // The wizard dismisses it for a loaded template it doesn't save (connectors.md §2.18.5).
        $dismissed = $this->call('PATCH', '/templates/' . $templateId, [
            'revision'       => (int) ($before['revision'] ?? 0),
            'publishWarning' => ['dismissed' => true],
        ]);
        self::assertSame(200, $dismissed->get_status(), (string) wp_json_encode($dismissed->get_data()));
        self::assertSame($before['revision'], $dismissed->get_data()['template']['revision']);

        // A schedule pinned to the revision it had runs, and the run carries no warning.
        $job = $this->scheduledJob($owner, $templateId, $source, null, (int) $before['revision']);
        self::assertNotContains(PublishWarnings::TEXT, $job['warnings']);
    }

    public function test_an_agent_s_dry_run_never_unpublishes_so_it_carries_the_warning(): void
    {
        wp_set_current_user(1);
        $on = $this->call('PATCH', '/settings', ['agent' => ['enabled' => true]]);
        self::assertSame(AgentAccess::ON, $on->get_data()['data']['agent']['state'] ?? null);
        $source = $this->source('wordpress');
        $templateId = $this->template(true);

        $job = Plugin::getInstance()->container()->get(AgentTools::class)
            ->call('dry_run', ['templateId' => $templateId, 'sourceId' => $source])['job'];

        $warnings = Plugin::getInstance()->container()->get(JobRunner::class)->get((int) $job['id'])['warnings'];
        self::assertContains(PublishWarnings::TEXT, $warnings);
    }

    public function test_a_store_source_warns_in_its_resource_s_words_and_carries_its_fetch_s_warnings(): void
    {
        wp_set_current_user(1);
        $articles = PublishWarnings::GUARDS['shopify']['articles'];
        $source = $this->source('shopify', ['resource' => 'articles']);
        $plain = $this->template(false);

        $job = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $plain, 'sourceId' => $source]);
        self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
        self::assertContains($articles['text'], $job->get_data()['warnings']);
        self::assertNotContains(PublishWarnings::TEXT, $job->get_data()['warnings']);
        // The fetch's own warning comes after it, and stays on the source's last fetch.
        self::assertSame(
            [$articles['text'], self::VERSION_WARNING],
            array_values(array_intersect($job->get_data()['warnings'], [$articles['text'], self::VERSION_WARNING])),
        );
        $row = Plugin::getInstance()->container()->get(SourceRepository::class)->find($source);
        self::assertSame([self::VERSION_WARNING], $row['lastFetch']?->warnings);

        // Guarded only by its own resource's filter.
        $guarded = $this->template(true, null, $articles['filter']);
        $safe = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $guarded, 'sourceId' => $source]);
        self::assertNotContains($articles['text'], $safe->get_data()['warnings']);
        self::assertContains(self::VERSION_WARNING, $safe->get_data()['warnings']);
        $products = $this->template(true, null, PublishWarnings::GUARDS['shopify']['products']['filter']);
        $other = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $products, 'sourceId' => $source]);
        self::assertContains($articles['text'], $other->get_data()['warnings']);

        // Collections have no status at the source: no warning.
        $collections = $this->source('shopify', ['resource' => 'collections']);
        $none = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $plain, 'sourceId' => $collections]);
        self::assertSame(201, $none->get_status(), (string) wp_json_encode($none->get_data()));
        self::assertSame([self::VERSION_WARNING], array_values(array_filter(
            $none->get_data()['warnings'],
            static fn (string $w): bool => str_starts_with($w, 'This job publishes') || self::VERSION_WARNING === $w,
        )));
    }

    public function test_a_source_set_to_read_drafts_warns_in_its_mode_s_words_and_no_filter_silences_it(): void
    {
        wp_set_current_user(1);
        $sanity = PublishWarnings::GUARDS['sanity'][PublishWarnings::DRAFT_MODE]['text'];
        $drafts = $this->source('sanity', ['perspective' => 'drafts']);
        $plain = $this->template(false, ['type' => 'text', 'from' => 'status']);

        $job = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $plain, 'sourceId' => $drafts]);
        self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
        self::assertContains($sanity, $job->get_data()['warnings']);

        // No filter is a guard for a draft mode: a template carrying another guard's inserted filter and the unpublish
        // rule still warns.
        $guarded = $this->template(true, ['type' => 'text', 'from' => 'status']);
        self::assertSame(['filterInserted' => true, 'dismissed' => false], $this->record($guarded));
        $still = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $guarded, 'sourceId' => $drafts]);
        self::assertSame(201, $still->get_status(), (string) wp_json_encode($still->get_data()));
        self::assertContains($sanity, $still->get_data()['warnings']);

        // Writing drafts, or a dismissal, silences it.
        $off = $this->template(false, []);
        $on = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $off, 'sourceId' => $drafts, 'publish' => true]);
        self::assertContains($sanity, $on->get_data()['warnings']);
        $draft = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $off, 'sourceId' => $drafts, 'publish' => false]);
        self::assertSame(201, $draft->get_status(), (string) wp_json_encode($draft->get_data()));
        self::assertNotContains($sanity, $draft->get_data()['warnings']);
        $row = (new TemplateRepository($GLOBALS['wpdb']))->find($plain);
        PublishWarnings::save($plain, $row['template'] ?? null, ['dismissed' => true]);
        $dismissed = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $plain, 'sourceId' => $drafts]);
        self::assertNotContains($sanity, $dismissed->get_data()['warnings']);

        // The published perspective has no warning; Notion's archived pages have their own.
        $published = $this->source('sanity', ['perspective' => 'published']);
        $none = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $guarded, 'sourceId' => $published]);
        self::assertSame(201, $none->get_status(), (string) wp_json_encode($none->get_data()));
        self::assertSame([], array_values(array_filter(
            $none->get_data()['warnings'],
            static fn (string $w): bool => str_starts_with($w, 'This job publishes'),
        )));
        $archived = $this->source('notion', ['archived' => true]);
        $notion = $this->call('POST', '/jobs', ['dryRun' => true, 'templateId' => $guarded, 'sourceId' => $archived]);
        self::assertContains(
            PublishWarnings::GUARDS['notion'][PublishWarnings::DRAFT_MODE]['text'],
            $notion->get_data()['warnings'],
        );
    }

    /**
     * A provider of `$kind` that stages the feed, giving `$warnings` with it.
     *
     * @param list<string> $warnings
     */
    private static function provider(string $kind, array $warnings): SourceProviderInterface
    {
        return new class ($kind, $warnings) implements SourceProviderInterface, DescribesForm {
            /**
             * @param list<string> $warnings
             */
            public function __construct(private readonly string $kind, private readonly array $warnings)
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

            public function form(): array
            {
                return ['label' => $this->kind, 'fields' => [['name' => 'site', 'label' => 'Site', 'type' => 'text']]];
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                file_put_contents($in->partPath, PublishWarningTest::feed());

                return FetchStepResult::changed(new LastFetch(
                    LastFetch::iso($in->now()),
                    200,
                    null,
                    null,
                    hash('sha256', PublishWarningTest::feed()),
                    strlen(PublishWarningTest::feed()),
                    '',
                ))->withWarnings($this->warnings);
            }
        };
    }

    /**
     * Runs the schedule's launch and gives its job.
     *
     * @return array<string, mixed>
     */
    private function scheduledJob(int $owner, string $templateId, string $source, ?bool $missing, ?int $revision = null): array
    {
        $container = Plugin::getInstance()->container();
        $schedules = $container->get(ScheduleRepository::class);
        $template = (new TemplateRepository($GLOBALS['wpdb']))->find($templateId);
        $schedule = $schedules->create([
            'name'             => $this->run . '-' . wp_rand(),
            'templateId'       => $templateId,
            'templateRevision' => $revision ?? (int) ($template['revision'] ?? 1),
            'sourceId'         => $source,
            'sourcePin'        => Scheduler::sourcePin((array) $container->get(SourceRepository::class)->find($source)),
            'cron'             => '0 6 * * *',
            'createdBy'        => $owner,
            'armedBy'          => $owner,
            'enabled'          => true,
            'publish'          => true,
            'missing'          => null === $missing ? 'template' : $missing,
            'nextRunAt'        => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]);
        self::assertIsArray($schedule);
        $container->get(Scheduler::class)->tick();
        $row = $schedules->find((string) $schedule['id']);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null, (string) wp_json_encode($row['lastLaunch']));
        $schedules->delete((string) $schedule['id'], (int) $row['version']);

        return $container->get(JobRunner::class)->get((int) $row['lastLaunch']['jobId']);
    }

    /**
     * A saved source of the kind, fetched once.
     *
     * @param array<string, mixed> $config Added to a provider's config.
     */
    private function source(string $kind, array $config = []): string
    {
        $container = Plugin::getInstance()->container();
        $fields = 'url' === $kind
            ? ['name' => $this->run . '-url', 'url' => 'https://feeds.example.com/posts.jsonl']
            : [
                'name'   => $this->run . '-' . $kind . '-' . wp_rand(),
                'kind'   => $kind,
                'config' => ['site' => 'https://blog.example.com'] + $config,
            ];
        $row = $container->get(SourceRepository::class)->create($fields);
        self::assertIsArray($row);
        if ('url' === $kind) {
            // No fetch: stage the feed as a fetch would have.
            $staged = $container->get(\FluxImporter\Sources\StagedFiles::class);
            $part = $staged->newPartName();
            file_put_contents($staged->partPath($part), self::FEED);
            $id = $staged->stage($staged->partPath($part));
            $container->get(SourceRepository::class)->update((string) $row['id'], (int) $row['revision'], [
                'lastFetch' => new LastFetch(gmdate('Y-m-d\TH:i:s.000\Z'), 200, null, null, hash('sha256', self::FEED), strlen(self::FEED), $id),
            ]);
        } else {
            self::assertTrue($container->get(FetchRunner::class)->run((string) $row['id'])->changed);
        }

        return (string) $row['id'];
    }

    /**
     * The preset's kind of template (connectors.md §2.18.5): `post_status` from the source's status (`$status` `[]`:
     * none, so the job option decides); guarded, it has the wizard's filter, recorded as inserted, and
     * `rules.missing: unpublish`.
     *
     * @param array<string, mixed>|null $status
     */
    private function template(bool $guarded, ?array $status = null, ?string $filter = null): string
    {
        $filter ??= PublishWarnings::GUARDS['wordpress']['*']['filter'];
        $template = [
            'version' => 1,
            'source'  => ['format' => 'jsonl'] + ($guarded ? ['filter' => $filter] : []),
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'id'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'title']] + ([] === $status ? [] : [
                'post_status' => $status ?? [
                    'type' => 'text',
                    'expr' => "protected = true or status = 'future' ? 'draft' : status",
                ],
            ]),
        ] + ($guarded ? ['rules' => ['owner' => $this->run, 'missing' => ['action' => 'unpublish']]] : []);
        $created = $this->call('POST', '/templates', [
            'name'     => $this->run . '-' . wp_rand(),
            'template' => $template,
        ] + ($guarded ? ['publishWarning' => ['insertedFilter' => $filter]] : []));
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return (string) $created->get_data()['template']['id'];
    }

    /**
     * @return array{filterInserted: bool, dismissed: bool}
     */
    private function record(string $templateId): array
    {
        $row = (new TemplateRepository($GLOBALS['wpdb']))->find($templateId);

        return PublishWarnings::of($templateId, $row['template'] ?? null);
    }

    /**
     * Forgets the services the container built, so the next read builds them over the providers registered now.
     */
    private static function rebuild(): void
    {
        $container = Plugin::getInstance()->container();
        (new ReflectionProperty(Container::class, 'resolved'))->setValue($container, []);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
