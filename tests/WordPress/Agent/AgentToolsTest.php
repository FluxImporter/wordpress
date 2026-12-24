<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Agent;

use FluxImporter\Agent\Abilities;
use FluxImporter\Agent\AgentAccess;
use FluxImporter\Agent\AgentError;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Agent\ToolCatalog;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Plugin;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * Parity slice 14 (spec D1-D22): the agent tools on a real WordPress, through the service, the REST route and, where
 * the Abilities API exists, the abilities.
 */
final class AgentToolsTest extends TestCase
{
    use JobFixtures;

    private ?LocalHttpServer $feed = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_an_agent_plans_shows_and_runs_an_import_once(): void
    {
        $templateId = $this->saveTemplate('Agent books ' . wp_rand());
        $csv = "sku,name,price\nAG1,One,1\nAG2,Two,2\nAG3,Three,3\n";

        $planned = $this->tool('dry_run', ['templateId' => $templateId, 'text' => $csv, 'budgetMs' => 3000]);
        $dry = $planned['job'];
        self::assertTrue($dry['dryRun']);
        self::assertSame('agent', $dry['origin']);
        self::assertSame('post', $dry['collection']);
        self::assertSame('next_batch', $dry['next']);
        self::assertArrayNotHasKey('path', $dry);
        self::assertSame(3000, self::jobRows()->find($dry['id'])['stats']['budgetMs'] ?? null);
        self::assertSame('done', $this->batches($dry['id'])['next']);

        $status = $this->tool('import_status', ['id' => (string) $dry['id'], 'records' => 'planned']);
        self::assertSame(3, $status['job']['processed']);
        self::assertSame(3, $status['job']['counters']['created']);
        self::assertSame(['AG1', 'AG2', 'AG3'], array_column($status['records']['items'], 'sourceKey'));
        self::assertSame('create', $status['records']['items'][0]['action']);
        self::assertSame([], self::postsFor('AG1'), 'a dry run writes nothing');

        $started = $this->tool('start_import', ['dryRunId' => $dry['id']])['job'];
        self::assertFalse($started['dryRun']);
        self::assertSame($dry['id'], $started['dryRunOf']);
        self::assertSame('agent', $started['origin']);
        self::assertSame(3000, self::jobRows()->find($started['id'])['stats']['budgetMs'] ?? null, 'inherited');
        // A retry returns the same job: one import per dry run.
        self::assertSame($started['id'], $this->tool('start_import', ['dryRunId' => (string) $dry['id']])['job']['id']);
        $end = $this->batches($started['id']);
        self::assertSame(['completed', 'done', 3, 3], [$end['status'], $end['next'], $end['processed'], $end['total']]);
        self::assertSame('One', self::postFor('AG1')->post_title);
        $after = $this->tool('import_status', ['id' => $started['id']])['job'];
        self::assertSame(3, $after['counters']['created']);
        self::assertTrue(self::jobRows()->find($started['id'])['stats']['journal'] ?? false, 'a journal is kept');

        // An administrator rolls it back; the dry run can't be imported again.
        $rollback = Plugin::getInstance()->container()->get(Rollback::class)->start($started['id'], 'api');
        self::runner()->runToEnd($rollback);
        self::assertSame([], self::postsFor('AG1'));
        $this->refused('dry_run_used', 409, 'start_import', ['dryRunId' => $dry['id']]);
        // An agent can follow the rollback, not advance it.
        self::assertSame('done', $this->tool('import_status', ['id' => $rollback])['job']['next']);
        $this->refused('job_not_agent', 403, 'next_batch', ['id' => $rollback]);
    }

    public function test_start_import_takes_only_an_agents_completed_dry_run(): void
    {
        $templateId = $this->saveTemplate('Agent start ' . wp_rand());
        $admin = $this->dryRun($templateId, $this->upload("sku,name,price\nAS1,One,1\n"));
        $this->refused('not_a_dry_run', 400, 'start_import', ['dryRunId' => $admin['id']]);
        $real = $this->import($templateId, $this->upload("sku,name,price\nAS2,Two,2\n"));
        $this->refused('not_a_dry_run', 400, 'start_import', ['dryRunId' => $real['id']]);

        $planned = $this->tool('dry_run', ['templateId' => $templateId, 'text' => "sku,name,price\nAS3,Three,3\n"]);
        $this->refused('dry_run_incomplete', 409, 'start_import', ['dryRunId' => $planned['job']['id']]);
        $this->refused('job_not_found', 404, 'start_import', ['dryRunId' => 999999999]);

        // The template changed since the dry run: plan again.
        $this->batches($planned['job']['id']);
        $repo = Plugin::getInstance()->container()->get(\FluxImporter\Storage\Repositories\TemplateRepository::class);
        $row = (array) $repo->find($templateId);
        $repo->update($templateId, (int) $row['revision'], ['description' => 'edited']);
        $this->refused('template_changed', 409, 'start_import', ['dryRunId' => $planned['job']['id']]);
    }

    public function test_next_batch_advances_only_an_agents_jobs(): void
    {
        $templateId = $this->saveTemplate('Agent step ' . wp_rand());
        $created = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nAN1,One,1\n"),
            'dryRun' => true,
        ]);
        $id = (int) $created->get_data()['id'];

        $this->refused('job_not_agent', 403, 'next_batch', ['id' => $id]);
        self::assertSame('not_agent', $this->tool('import_status', ['id' => $id])['job']['next']);
        self::assertSame('created', self::jobRows()->find($id)['status'], 'the refusal ran nothing');
    }

    public function test_dry_run_refuses_what_emdash_refuses(): void
    {
        $templateId = $this->saveTemplate('Agent refusals ' . wp_rand());
        $text = "sku,name,price\nAR1,One,1\n";

        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId]);
        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId, 'text' => $text, 'sourceId' => 'x']);
        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId, 'text' => $text, 'missing' => false]);
        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId, 'text' => $text, 'batchSize' => 501]);
        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId, 'text' => $text, 'budgetMs' => 499]);
        $this->refused('invalid_input', 400, 'dry_run', ['templateId' => $templateId, 'text' => '']);
        $this->refused('invalid_input', 400, 'import_status', ['id' => 1, 'records' => 'everything']);
        $this->refused('invalid_input', 400, 'next_batch', ['id' => 'one']);
        $this->refused('template_not_found', 404, 'dry_run', ['templateId' => 'nope', 'text' => $text]);
        $changed = $this->refused('template_changed', 409, 'dry_run', [
            'templateId' => $templateId,
            'templateRevision' => 7,
            'text' => $text,
        ]);
        self::assertSame(['revision' => 1], $changed->details);
        $this->refused('too_large', 413, 'dry_run', [
            'templateId' => $templateId,
            'text' => str_repeat('a', AgentTools::TEXT_MAX_BYTES + 1),
        ]);
        $xlsx = $this->saveTemplate('Agent workbook ' . wp_rand(), ['source' => ['format' => 'xlsx']] + self::postsTemplate());
        $this->refused('invalid_format', 400, 'dry_run', ['templateId' => $xlsx, 'text' => $text]);
        $this->refused('source_not_found', 404, 'dry_run', ['templateId' => $templateId, 'sourceId' => 'nope']);
        self::assertSame(['items' => [], 'hasMore' => false], $this->tool('import_status', [
            'id' => $this->tool('dry_run', ['templateId' => $templateId, 'text' => $text, 'batchSize' => 500])['job']['id'],
            'records' => 'failed',
        ])['records']);
        $this->refused('invalid_cursor', 400, 'list_templates', ['cursor' => 'abc']);
    }

    public function test_a_refused_text_is_not_kept(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_title'] = ['type' => 'text', 'from' => 'name', 'expr' => '$nope('];
        $templateId = $this->saveTemplate('Agent invalid ' . wp_rand(), $template);
        // Unique to this request: other work may stage files while it runs.
        $marker = 'refused-' . bin2hex(random_bytes(8));
        $before = self::storedFiles();

        $refused = $this->refused(null, null, 'dry_run', ['templateId' => $templateId, 'text' => "sku,name\nA,{$marker}\n"]);

        self::assertContains($refused->errorCode, ['invalid_template', 'template_not_runnable']);
        $kept = array_filter(
            array_diff(self::storedFiles(), $before),
            static fn (string $path): bool => is_file($path) && str_contains((string) file_get_contents($path), $marker),
        );
        self::assertSame([], array_values($kept), 'the text was deleted');
    }

    /** @return list<string> The staged and part files there are now. */
    private static function storedFiles(): array
    {
        $base = trailingslashit((string) wp_upload_dir()['basedir']) . 'flux-importer/';

        return array_merge((array) glob($base . 'staged/*'), (array) glob($base . 'parts/*'));
    }

    public function test_the_admins_rules_apply_to_an_agents_dry_run(): void
    {
        global $wpdb;
        // Ruling 59: no import writes a user's capabilities, whoever starts it.
        $template = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'from' => 'email'],
                'meta:' . $wpdb->base_prefix . 'capabilities' => ['type' => 'text', 'from' => 'role'],
            ],
        ];
        $templateId = $this->saveTemplate('Agent caps ' . wp_rand(), $template);
        $csv = "sku,email,role\nagent-c1,c1@example.com,administrator\n";
        $admin = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload($csv),
            'dryRun' => true,
        ]);

        self::assertSame('template_not_runnable', $admin->get_data()['code']);
        // Since the WordPress.org review's round 2, an agent is refused any user template before that rule is reached.
        $this->refused(AgentTools::USERS_CODE, 403, 'dry_run', ['templateId' => $templateId, 'text' => $csv]);
    }

    public function test_agent_imports_never_remove_entries(): void
    {
        $template = self::postsTemplate();
        $template['rules'] = ['owner' => 'agent-shop', 'missing' => ['action' => 'trash']];
        $templateId = $this->saveTemplate('Agent missing ' . wp_rand(), $template);

        $job = $this->tool('dry_run', ['templateId' => $templateId, 'text' => "sku,name,price\nAM1,One,1\n"])['job'];

        self::assertFalse($job['missing']);
        self::assertFalse(self::jobRows()->find($job['id'])['stats']['missingLimit']);
        $this->batches($job['id']);
        $real = $this->tool('start_import', ['dryRunId' => $job['id']])['job'];
        self::assertFalse($real['missing']);
        $end = $this->batches($real['id']);
        self::assertSame('completed', $end['status']);
        self::assertArrayNotHasKey('missingPhase', $this->tool('import_status', ['id' => $real['id']])['job']);
    }

    public function test_a_saved_source_is_fetched_at_the_dry_run(): void
    {
        $templateId = $this->saveTemplate('Agent feed ' . wp_rand());
        $this->feed = LocalHttpServer::start("sku,name,price\nAF1,One,1\nAF2,Two,2\n", ['Content-Type' => 'text/csv']);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Agent feed',
            'url' => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv?key=topsecret',
        ]);
        self::assertIsArray($source);

        $job = $this->tool('dry_run', ['templateId' => $templateId, 'sourceId' => (string) $source['id']])['job'];
        self::assertSame(1, $this->feed->hits());
        $end = $this->batches($job['id']);
        self::assertSame([2, 'done'], [$end['processed'], $end['next']]);

        $listed = $this->tool('list_sources', []);
        $item = array_values(array_filter($listed['items'], static fn (array $s): bool => $s['id'] === $source['id']))[0];
        self::assertSame('127.0.0.1', $item['host']);
        self::assertFalse($item['credential']);
        self::assertSame(200, $item['lastFetch']['status']);
        self::assertStringNotContainsString('topsecret', (string) wp_json_encode($listed));
        self::assertStringNotContainsString('feed.csv', (string) wp_json_encode($listed));
    }

    public function test_no_secret_is_in_any_answer(): void
    {
        $container = Plugin::getInstance()->container();
        $templateId = $this->saveTemplate('Agent secrets ' . wp_rand());
        $container->get(CredentialStore::class)->set('agent-token', 'Bearer s3cr3t-value', 'header', 'Authorization');
        $source = $container->get(SourceRepository::class)->create([
            'name' => 'Agent private feed',
            'url' => 'https://user:pw-in-url@feeds.example.com/private/path.csv?token=url-secret',
            'credential' => 'agent-token',
        ]);
        self::assertIsArray($source);
        $schedule = $this->call('POST', '/schedules', [
            'name' => 'Agent nightly',
            'templateId' => $templateId,
            'templateRevision' => 1,
            'sourceId' => $source['id'],
            'cron' => '0 6 * * *',
            'notify' => ['recipients' => ['owner-address@example.com'], 'summary' => 'problems'],
        ]);
        self::assertSame(201, $schedule->get_status(), (string) wp_json_encode($schedule->get_data()));
        $scheduleId = (string) $schedule->get_data()['schedule']['id'];
        $token = $this->call('POST', '/schedules/' . $scheduleId . '/trigger-token');
        self::assertSame(201, $token->get_status(), (string) wp_json_encode($token->get_data()));
        $secretToken = (string) $token->get_data()['token'];
        self::assertGreaterThan(20, strlen($secretToken));

        $answers = (string) wp_json_encode([
            $this->tool('list_sources', []),
            $this->tool('list_schedules', []),
            $this->tool('list_templates', []),
            $this->tool('get_template', ['id' => $templateId]),
        ]);

        foreach (['s3cr3t', 'pw-in-url', 'url-secret', '/private/path', 'agent-token', 'owner-address'] as $secret) {
            self::assertStringNotContainsString($secret, $answers);
        }
        self::assertStringNotContainsString($secretToken, $answers, 'the trigger token');
        self::assertStringNotContainsString(hash('sha256', $secretToken), $answers, 'its hash');
        $schedules = $this->tool('list_schedules', [])['items'];
        $mine = array_values(array_filter($schedules, static fn (array $s): bool => $s['id'] === $scheduleId))[0];
        self::assertTrue($mine['trigger']);
        self::assertSame('feeds.example.com', $this->tool('list_sources', [])['items'][0]['host']);
        self::assertTrue($this->tool('list_sources', [])['items'][0]['credential']);
        foreach (['sourcePin', 'armedBy', 'createdBy', 'updatedBy', 'notify', 'triggerUrl', 'triggerTokenHash'] as $key) {
            self::assertArrayNotHasKey($key, $mine);
        }
    }

    public function test_list_templates_pages_by_eight_and_filters_by_collection(): void
    {
        $pages = self::postsTemplate();
        $pages['target'] = ['entity' => 'post', 'postType' => 'page'];
        $ids = [];
        for ($i = 0; $i < 9; ++$i) {
            $ids[] = $this->saveTemplate(sprintf('Agent list %02d %d', $i, wp_rand()));
        }
        $pageId = $this->saveTemplate('Agent list pages ' . wp_rand(), $pages);

        $first = $this->tool('list_templates', ['collection' => 'post']);
        self::assertCount(8, $first['items']);
        self::assertTrue($first['hasMore']);
        $second = $this->tool('list_templates', ['collection' => 'post', 'cursor' => $first['cursor']]);
        $listed = array_column(array_merge($first['items'], $second['items']), 'id');
        foreach ($ids as $id) {
            self::assertContains($id, $listed);
        }
        self::assertNotContains($pageId, $listed);
        $onlyPages = $this->tool('list_templates', ['collection' => 'page'])['items'];
        self::assertSame([$pageId], array_column($onlyPages, 'id'));
        self::assertSame(['entity' => 'post', 'postType' => 'page'], $onlyPages[0]['target']);
        self::assertSame('csv', $onlyPages[0]['format']);
        self::assertArrayNotHasKey('template', $onlyPages[0]);

        $one = $this->tool('get_template', ['id' => $pageId]);
        self::assertSame(1, $one['revision']);
        self::assertSame('page', $one['template']['target']['postType']);
        $this->refused('template_not_found', 404, 'get_template', ['id' => 'nope']);
    }

    /**
     * WordPress.org review, round 2 (Ruling A): agents never touch users. A template that imports users isn't listed
     * and is refused by every tool that names it or a job of it, through the service, the REST route and the
     * abilities, before anything is fetched, planned or written; its schedules aren't listed.
     */
    public function test_agents_never_touch_users(): void
    {
        $container = Plugin::getInstance()->container();
        $userTemplate = $this->saveTemplate('Agent members ' . wp_rand(), self::usersTemplate());
        $postTemplate = $this->saveTemplate('Agent posts ' . wp_rand());
        $source = $container->get(SourceRepository::class)->create([
            'name' => 'Agent members feed ' . wp_rand(),
            'url' => 'https://feeds.example.com/members.csv',
        ]);
        self::assertIsArray($source);
        $schedule = $container->get(ScheduleRepository::class)->create([
            'name' => 'Agent members nightly',
            'templateId' => $userTemplate,
            'templateRevision' => 1,
            'sourceId' => (string) $source['id'],
            'sourcePin' => str_repeat('a', 64),
            'cron' => '0 6 * * *',
        ]);
        self::assertIsArray($schedule);
        // An agent dry run of the template made before this rule (or by any other way): nothing advances or reads it.
        $older = self::runner()->create(
            $userTemplate,
            new JobSource(JobSource::UPLOAD, (string) $this->upload("sku,name\nag-u1,One\n")),
            ['dryRun' => true, 'origin' => 'agent'],
        );
        $jobsBefore = self::jobCount();

        $listed = array_column($this->tool('list_templates', [])['items'], 'id');
        self::assertNotContains($userTemplate, $listed);
        self::assertContains($postTemplate, $listed);
        self::assertSame([], $this->tool('list_templates', ['collection' => 'user'])['items']);
        self::assertNotContains(
            (string) $schedule['id'],
            array_column($this->tool('list_schedules', [])['items'], 'id'),
        );
        $calls = [
            ['get_template', ['id' => $userTemplate]],
            ['dry_run', ['templateId' => $userTemplate, 'text' => "sku,name\nag-u2,Two\n"]],
            ['dry_run', ['templateId' => $userTemplate, 'sourceId' => (string) $source['id']]],
            ['start_import', ['dryRunId' => $older]],
            ['next_batch', ['id' => $older]],
            ['import_status', ['id' => $older, 'records' => 'planned']],
        ];
        $this->turnOn();
        foreach ($calls as [$tool, $input]) {
            $e = $this->refused(AgentTools::USERS_CODE, 403, $tool, $input);
            self::assertSame(AgentTools::USERS_MESSAGE, $e->getMessage(), $tool);
            $rest = $this->call('POST', '/agent/' . $tool, $input);
            self::assertSame([403, AgentTools::USERS_CODE], [$rest->get_status(), $rest->get_data()['code'] ?? null], $tool);
        }
        if (function_exists('wp_get_ability')) {
            self::register();
            foreach ($calls as [$tool, $input]) {
                $answer = wp_get_ability(ToolCatalog::ability($tool))->execute($input);
                self::assertInstanceOf(WP_Error::class, $answer, $tool);
                self::assertSame(AgentTools::USERS_CODE, $answer->get_error_code(), $tool);
            }
            self::unregister();
        }

        self::assertSame($jobsBefore, self::jobCount(), 'no job was made');
        self::assertSame('created', self::jobRows()->find($older)['status'], 'the older dry run never ran');
        self::assertNull($container->get(SourceRepository::class)->find((string) $source['id'])['lastFetch'], 'not fetched');
        self::assertFalse(get_user_by('login', 'ag-u1'));
        self::assertFalse(get_user_by('login', 'ag-u2'));
    }

    public function test_no_tool_offers_users(): void
    {
        foreach (ToolCatalog::tools() as $tool => $spec) {
            self::assertStringNotContainsString('"user"', $spec['description'], $tool);
            self::assertStringNotContainsString('users, or', $spec['description'], $tool);
        }
        self::assertStringContainsString('never import, change or roll back users', ToolCatalog::tools()['dry_run']['description']);
        self::assertStringContainsString('Templates that import users are not listed', ToolCatalog::tools()['list_templates']['description']);
    }

    /**
     * Review of round 2: the agent REST route is behind the Agent access switch, as the abilities are. Off by
     * default, it answers 403 `agent_access_off`; WP-CLI stays outside the switch, as it needs shell access.
     */
    public function test_the_rest_route_is_off_until_agent_access_is_on(): void
    {
        $access = Plugin::getInstance()->container()->get(AgentAccess::class);
        self::assertSame(AgentAccess::OFF, $access->state());
        foreach (array_keys(ToolCatalog::tools()) as $tool) {
            $off = $this->call('POST', '/agent/' . $tool, ['id' => 1]);
            self::assertSame([403, 'agent_access_off'], [$off->get_status(), $off->get_data()['code'] ?? null], $tool);
        }
        // The service WP-CLI calls is not gated.
        self::assertArrayHasKey('items', $this->tool('list_templates', []));

        $this->turnOn();
        self::assertSame(200, $this->call('POST', '/agent/list_templates', [])->get_status());

        // An update that changes the tools turns the route off again, as it does the abilities.
        update_option(AgentAccess::OPTION, hash('sha256', 'the tools of an older release'));
        self::assertSame(403, $this->call('POST', '/agent/list_templates', [])->get_status());
        add_filter(AgentAccess::FILTER, '__return_true');
        self::assertSame(200, $this->call('POST', '/agent/list_templates', [])->get_status());
        remove_filter(AgentAccess::FILTER, '__return_true');
    }

    public function test_the_rest_route_needs_manage_options(): void
    {
        $this->turnOn();
        $ok = $this->call('POST', '/agent/list_templates', []);
        self::assertSame(200, $ok->get_status(), (string) wp_json_encode($ok->get_data()));
        self::assertArrayHasKey('items', $ok->get_data());
        $refused = $this->call('POST', '/agent/dry_run', ['templateId' => 'nope', 'text' => 'a']);
        self::assertSame([404, 'template_not_found'], [$refused->get_status(), $refused->get_data()['code']]);

        $editor = wp_insert_user([
            'user_login' => 'agent-editor-' . wp_rand(),
            'user_pass' => wp_generate_password(),
            'user_email' => 'agent-editor-' . wp_rand() . '@example.com',
            'role' => 'editor',
        ]);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        foreach (array_keys(ToolCatalog::tools()) as $tool) {
            $denied = $this->call('POST', '/agent/' . $tool, ['id' => 1]);
            self::assertSame(403, $denied->get_status(), $tool);
            try {
                Plugin::getInstance()->container()->get(AgentTools::class)->call($tool, []);
                self::fail($tool . ' ran for an editor');
            } catch (AgentError $e) {
                self::assertSame('forbidden', $e->errorCode);
            }
        }
        wp_set_current_user(0);
        self::assertSame(401, $this->call('POST', '/agent/list_templates', [])->get_status());
    }

    public function test_the_abilities_exist_only_where_wordpress_has_the_api(): void
    {
        if (! function_exists('wp_get_ability')) {
            // WordPress 6.5 to 6.8: no Abilities API, and nothing fatal even with access on; REST and WP-CLI serve.
            self::assertFalse(function_exists('wp_register_ability'));
            $this->turnOn();
            self::abilities()->registerCategory();
            self::abilities()->registerAbilities();
            self::assertSame(200, $this->call('POST', '/agent/list_templates', [])->get_status());
            return;
        }
        $this->turnOn();
        self::register();
        foreach (ToolCatalog::tools() as $tool => $spec) {
            $ability = wp_get_ability($spec['ability']);
            self::assertNotNull($ability, $spec['ability']);
            self::assertSame('flux-importer', $ability->get_category());
            self::assertTrue($ability->get_meta_item('show_in_rest'), $tool);
            self::assertSame(['public' => true], $ability->get_meta_item('mcp'));
            $annotations = $ability->get_meta_item('annotations');
            self::assertSame($spec['destructive'], $annotations['destructive'], $tool);
            self::assertSame($spec['readonly'], $annotations['readonly'], $tool);
        }
        $templateId = $this->saveTemplate('Agent ability ' . wp_rand());
        $planned = wp_get_ability('flux-importer/dry-run')->execute([
            'templateId' => $templateId,
            'text' => "sku,name,price\nAB1,One,1\n",
        ]);
        self::assertIsArray($planned, (string) wp_json_encode($planned));
        self::assertSame('agent', $planned['job']['origin']);
        $refused = wp_get_ability('flux-importer/start-import')->execute(['dryRunId' => $planned['job']['id']]);
        self::assertInstanceOf(WP_Error::class, $refused);
        self::assertSame('dry_run_incomplete', $refused->get_error_code());
        self::assertSame(409, $refused->get_error_data()['status']);
        $invalid = wp_get_ability('flux-importer/next-batch')->execute(['id' => 1, 'extra' => true]);
        self::assertInstanceOf(WP_Error::class, $invalid);

        // Over WordPress's own route: a read tool is a GET, a write a POST.
        $request = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/flux-importer/import-status/run');
        $request->set_query_params(['input' => ['id' => (string) $planned['job']['id']]]);
        $read = rest_do_request($request);
        self::assertSame(200, $read->get_status(), (string) wp_json_encode($read->get_data()));
        self::assertSame($planned['job']['id'], $read->get_data()['job']['id']);

        $editor = wp_insert_user([
            'user_login' => 'agent-ab-editor-' . wp_rand(),
            'user_pass' => wp_generate_password(),
            'user_email' => 'agent-ab-editor-' . wp_rand() . '@example.com',
            'role' => 'editor',
        ]);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        // WordPress notes a refused permission with _doing_it_wrong; the refusal is what counts here.
        add_filter('doing_it_wrong_trigger_error', '__return_false');
        $denied = wp_get_ability('flux-importer/list-templates')->execute([]);
        remove_filter('doing_it_wrong_trigger_error', '__return_false');
        self::assertInstanceOf(WP_Error::class, $denied);
        self::unregister();
    }

    public function test_the_abilities_are_registered_only_while_agent_access_is_on(): void
    {
        $access = Plugin::getInstance()->container()->get(AgentAccess::class);
        if (! function_exists('wp_get_ability')) {
            self::assertFalse($access->view()['available']);
            self::assertSame(AgentAccess::OFF, $access->state());
            return;
        }
        // Off by default, and after an upgrade: no setting and no opt-in.
        self::assertSame(AgentAccess::OFF, $access->state());
        self::register();
        self::assertNull(wp_get_ability('flux-importer/dry-run'));

        // On: the Settings route turns it on and opts in to the tools as they are.
        $this->turnOn();
        self::assertSame(ToolCatalog::hash(), get_option(AgentAccess::OPTION));
        self::register();
        self::assertNotNull(wp_get_ability('flux-importer/dry-run'));

        // The tools changed since the opt-in: off until an administrator turns it on again.
        update_option(AgentAccess::OPTION, hash('sha256', 'the tools of an older release'));
        self::assertSame(AgentAccess::TOOLS_CHANGED, $access->state());
        $view = $this->call('GET', '/settings')->get_data()['data'];
        self::assertFalse($view['values']['agent']['enabled']);
        self::assertSame(AgentAccess::TOOLS_CHANGED, $view['agent']['state']);
        self::register();
        self::assertNull(wp_get_ability('flux-importer/dry-run'));

        // The filter decides last, both ways.
        add_filter(AgentAccess::FILTER, '__return_true');
        self::register();
        self::assertNotNull(wp_get_ability('flux-importer/dry-run'));
        remove_filter(AgentAccess::FILTER, '__return_true');
        $this->turnOn();
        add_filter(AgentAccess::FILTER, '__return_false');
        self::register();
        self::assertNull(wp_get_ability('flux-importer/dry-run'));
        remove_filter(AgentAccess::FILTER, '__return_false');

        // Off again: the REST route is refused too (review of round 2); WP-CLI's service still answers.
        $this->call('PATCH', '/settings', ['agent' => ['enabled' => false]]);
        self::assertFalse(get_option(AgentAccess::OPTION));
        self::assertSame(403, $this->call('POST', '/agent/list_templates', [])->get_status());
        self::assertArrayHasKey('items', $this->tool('list_templates', []));
        self::unregister();
    }

    private static function jobCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_jobs");
    }

    /**
     * @return array<string, mixed>
     */
    private static function usersTemplate(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'expr' => 'sku & "@example.test"'],
                'display_name' => ['type' => 'text', 'from' => 'name'],
            ],
        ];
    }

    /**
     * Turns agent access on as an administrator does, through the Settings route.
     */
    private function turnOn(): void
    {
        $on = $this->call('PATCH', '/settings', ['agent' => ['enabled' => true]]);
        self::assertSame(200, $on->get_status(), (string) wp_json_encode($on->get_data()));
        self::assertSame(AgentAccess::ON, $on->get_data()['data']['agent']['state']);
    }

    private static function abilities(): Abilities
    {
        return Plugin::getInstance()->container()->get(Abilities::class);
    }

    /**
     * Registers the abilities again as `wp_abilities_api_init` would, after removing any this process registered:
     * the registry is built once per request, and each test changes what access allows.
     */
    private static function register(): void
    {
        global $wp_current_filter;
        wp_get_abilities();
        self::unregister();
        if (! wp_has_ability_category(Abilities::CATEGORY)) {
            $wp_current_filter[] = 'wp_abilities_api_categories_init';
            self::abilities()->registerCategory();
            array_pop($wp_current_filter);
        }
        $wp_current_filter[] = 'wp_abilities_api_init';
        self::abilities()->registerAbilities();
        array_pop($wp_current_filter);
    }

    private static function unregister(): void
    {
        foreach (ToolCatalog::tools() as $spec) {
            if (wp_has_ability($spec['ability'])) {
                wp_unregister_ability($spec['ability']);
            }
        }
    }

    /**
     * Runs a tool as the current user through the service.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function tool(string $name, array $input): array
    {
        try {
            return Plugin::getInstance()->container()->get(AgentTools::class)->call($name, $input);
        } catch (AgentError $e) {
            self::fail(sprintf('%s refused: %s %s', $name, $e->line(), (string) wp_json_encode($e->details)));
        }
    }

    /**
     * The refusal of a tool call, its code and status checked when given.
     *
     * @param array<string, mixed> $input
     */
    private function refused(?string $code, ?int $status, string $name, array $input): AgentError
    {
        try {
            Plugin::getInstance()->container()->get(AgentTools::class)->call($name, $input);
        } catch (AgentError $e) {
            if (null !== $code) {
                self::assertSame($code, $e->errorCode, $e->line());
            }
            if (null !== $status) {
                self::assertSame($status, $e->status, $e->line());
            }
            return $e;
        }
        self::fail($name . ' was not refused');
    }

    /**
     * Calls next_batch until the job is done or stopped, and returns the last reply.
     *
     * @return array<string, mixed>
     */
    private function batches(int $id): array
    {
        for ($i = 0; $i < 50; ++$i) {
            $reply = $this->tool('next_batch', ['id' => $id]);
            if (in_array($reply['next'], ['done', 'stopped'], true)) {
                return $reply;
            }
        }
        self::fail('The job never ended');
    }
}
