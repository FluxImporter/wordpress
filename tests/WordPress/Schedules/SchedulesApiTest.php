<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Api\Endpoints\SchedulesEndpoint;
use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/schedules` (spec C13): checks before any write, revisions, busy, Run now, and what they refuse.
 */
final class SchedulesApiTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $template = [];

    /** @var array<string, mixed> */
    private array $source = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->template = (array) (new TemplateRepository($GLOBALS['wpdb']))->create('Products ' . wp_rand(), '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        $this->source = (array) Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Feed ' . wp_rand(),
            'url'  => 'https://feeds.example.com/products.csv',
        ]);
    }

    public function test_creates_lists_updates_and_deletes_a_schedule(): void
    {
        $created = $this->call('POST', '/schedules', $this->input(['name' => 'Nightly', 'publish' => false]));
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $s = $created->get_data()['schedule'];
        self::assertSame('Nightly', $s['name']);
        self::assertSame($this->template['id'], $s['templateId']);
        self::assertSame($this->source['id'], $s['sourceId']);
        self::assertSame('0 6 * * *', $s['cron']);
        self::assertFalse($s['publish']);
        self::assertTrue($s['enabled']);
        self::assertSame(1, $s['revision']);
        self::assertSame(1, $s['armedBy']);
        self::assertSame(0, $s['launchFailures']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT06:00:00\.000Z$/', $s['nextRunAt']);
        self::assertSame(Scheduler::sourcePin($this->source), $s['sourcePin']);
        self::assertArrayNotHasKey('version', $s, 'the storage version is not shown');
        self::assertArrayNotHasKey('lastImport', $s);

        $list = $this->call('GET', '/schedules')->get_data();
        self::assertSame(1, $list['total']);
        self::assertFalse($list['hasMore']);
        self::assertSame('Nightly', $list['items'][0]['name']);
        self::assertSame($s, $this->call('GET', '/schedules/' . $s['id'])->get_data()['schedule']);

        $stale = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 2, 'name' => 'Daily']);
        self::assertSame(409, $stale->get_status());
        self::assertSame('schedule_changed', $stale->get_data()['code']);
        $paused = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 1, 'enabled' => false, 'cron' => '@hourly']);
        self::assertSame(200, $paused->get_status(), (string) wp_json_encode($paused->get_data()));
        $p = $paused->get_data()['schedule'];
        self::assertFalse($p['enabled']);
        self::assertSame('@hourly', $p['cron']);
        self::assertNull($p['nextRunAt']);
        self::assertSame(2, $p['revision']);

        // Switching it on takes the template's current revision and the source's current pin, and its caller.
        $templates = new TemplateRepository($GLOBALS['wpdb']);
        $templates->update((string) $this->template['id'], (int) $this->template['revision'], ['description' => 'v2']);
        $admin = wp_insert_user(['user_login' => 'second-' . wp_rand(), 'user_pass' => 'x', 'role' => 'administrator']);
        self::assertIsInt($admin);
        wp_set_current_user($admin);
        $on = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 2, 'enabled' => true])->get_data()['schedule'];
        self::assertTrue($on['enabled']);
        self::assertSame(2, $on['templateRevision']);
        self::assertSame($admin, $on['armedBy']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:00:00\.000Z$/', $on['nextRunAt']);

        $queued = $this->call('POST', '/schedules/' . $s['id'] . '/run');
        self::assertSame(200, $queued->get_status());
        self::assertArrayNotHasKey('force', $queued->get_data()['schedule']['due']);
        self::assertNotFalse(wp_next_scheduled(Scheduler::HOOK, ['now']));

        // The source is in use; a launch in flight keeps the schedule.
        $inUse = $this->call('DELETE', '/sources/' . $this->source['id']);
        self::assertSame(409, $inUse->get_status());
        self::assertSame('source_in_use', $inUse->get_data()['code']);
        $repo = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $row = $repo->find((string) $s['id']);
        $repo->write((string) $s['id'], (int) $row['version'], [
            'current' => ['phase' => 'fetch', 'claimedAt' => gmdate('Y-m-d\TH:i:s.000\Z')],
        ]);
        $busy = $this->call('DELETE', '/schedules/' . $s['id'] . '?revision=3');
        self::assertSame(409, $busy->get_status());
        self::assertSame('schedule_busy', $busy->get_data()['code']);
        self::assertSame('schedule_busy', $this->call('POST', '/schedules/' . $s['id'] . '/run')->get_data()['code']);
        $row = $repo->find((string) $s['id']);
        $repo->write((string) $s['id'], (int) $row['version'], ['current' => null, 'due' => null]);

        $gone = $this->call('DELETE', '/schedules/' . $s['id'] . '?revision=3');
        self::assertSame(200, $gone->get_status(), (string) wp_json_encode($gone->get_data()));
        self::assertSame(['deleted' => true], $gone->get_data());
        self::assertSame(404, $this->call('GET', '/schedules/' . $s['id'])->get_status());
    }

    public function test_create_checks_every_field_before_any_write(): void
    {
        $cases = [
            [['name' => ''], 400, 'invalid_name'],
            [['name' => str_repeat('n', 101)], 400, 'invalid_name'],
            [['templateId' => 'nope'], 404, 'template_not_found'],
            [['templateRevision' => 9], 409, 'template_changed'],
            [['sourceId' => 'nope'], 404, 'source_not_found'],
            [['cron' => '61 * * * *'], 400, 'invalid_cron'],
            [['cron' => '0 0 31 2 *'], 400, 'invalid_cron'],
            [['publish' => 'yes'], 400, 'invalid_options'],
        ];
        foreach ($cases as [$change, $status, $code]) {
            $refused = $this->call('POST', '/schedules', $this->input($change));
            self::assertSame($status, $refused->get_status(), (string) wp_json_encode($change));
            self::assertSame($code, $refused->get_data()['code'], (string) wp_json_encode($change));
        }
        self::assertSame(
            'minute: "61" is not a value from 0 to 59, a range or a step. Use five cron fields (minute, hour, day of '
            . 'month, month, day of week) or @hourly, @daily, @weekly, @monthly or @yearly; times are UTC',
            $this->call('POST', '/schedules', $this->input(['cron' => '61 * * * *']))->get_data()['message'],
        );
        self::assertSame(0, $this->call('GET', '/schedules')->get_data()['total']);

        $broken = (new TemplateRepository($GLOBALS['wpdb']))->create('Broken ' . wp_rand(), '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'no_such_type'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        $problems = $this->call('POST', '/schedules', $this->input([
            'templateId'       => $broken['id'] ?? '',
            'templateRevision' => 1,
        ]));
        self::assertSame(409, $problems->get_status());
        self::assertSame('template_problems', $problems->get_data()['code']);
        self::assertNotEmpty($problems->get_data()['data']['problems']);

        self::assertSame(201, $this->call('POST', '/schedules', $this->input(['name' => 'Once']))->get_status());
        $taken = $this->call('POST', '/schedules', $this->input(['name' => 'Once']));
        self::assertSame('name_taken', $taken->get_data()['code']);
        for ($i = 2; $i <= Scheduler::MAX_SCHEDULES; $i++) {
            self::assertSame(201, $this->call('POST', '/schedules', $this->input(['name' => 'S' . $i]))->get_status());
        }
        $limit = $this->call('POST', '/schedules', $this->input(['name' => 'One too many']));
        self::assertSame(409, $limit->get_status());
        self::assertSame('schedule_limit', $limit->get_data()['code']);
    }

    public function test_a_paused_schedule_is_not_run_and_routes_need_manage_options(): void
    {
        $s = $this->call('POST', '/schedules', $this->input(['enabled' => false]))->get_data()['schedule'];
        $refused = $this->call('POST', '/schedules/' . $s['id'] . '/run');
        self::assertSame(409, $refused->get_status());
        self::assertSame('schedule_disabled', $refused->get_data()['code']);

        $subscriber = wp_insert_user(['user_login' => 'sub-' . wp_rand(), 'user_pass' => 'x', 'role' => 'subscriber']);
        self::assertIsInt($subscriber);
        $routes = [
            ['GET', '/schedules'], ['POST', '/schedules'], ['GET', '/schedules/' . $s['id']],
            ['PATCH', '/schedules/' . $s['id']], ['DELETE', '/schedules/' . $s['id']],
            ['POST', '/schedules/' . $s['id'] . '/run'],
        ];
        foreach ([0 => 401, $subscriber => 403] as $user => $status) {
            wp_set_current_user($user);
            foreach ($routes as [$method, $route]) {
                self::assertSame($status, $this->call($method, $route)->get_status(), $method . ' ' . $route);
            }
        }
    }

    public function test_missing_is_required_with_rules_missing_and_never_above_it(): void
    {
        $ruled = (array) (new TemplateRepository($GLOBALS['wpdb']))->create('Ruled ' . wp_rand(), '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
            'rules'   => ['owner' => 'feed', 'missing' => ['action' => 'trash', 'maxPercent' => 20]],
        ]);
        $withRule = ['templateId' => $ruled['id'], 'templateRevision' => $ruled['revision']];

        // The dialog reads the template's rule from the list.
        $listed = array_column($this->call('GET', '/templates')->get_data()['items'], null, 'id');
        self::assertSame(['action' => 'trash', 'maxPercent' => 20], $listed[$ruled['id']]['missing'] ?? null);
        self::assertArrayHasKey('missing', $listed[$this->template['id']]);
        self::assertNull($listed[$this->template['id']]['missing']);

        $required = $this->call('POST', '/schedules', $this->input($withRule));
        self::assertSame(400, $required->get_status());
        self::assertSame('missing_required', $required->get_data()['code'] ?? null);
        self::assertSame(
            'The template removes missing entries (rules.missing); set missing to false, "template" or { maxPercent }',
            $required->get_data()['message'] ?? null,
        );
        $above = $this->call('POST', '/schedules', $this->input($withRule + ['missing' => ['maxPercent' => 21]]));
        self::assertSame(400, $above->get_status());
        self::assertSame('invalid_options', $above->get_data()['code'] ?? null);
        self::assertSame(
            'missing.maxPercent 21 is over the template\'s 20; a schedule can lower the threshold, never raise it',
            $above->get_data()['message'] ?? null,
        );
        foreach ([true, 'off', ['maxPercent' => 101], ['maxPercent' => 5, 'x' => 1], ['maxPercent' => '5']] as $bad) {
            $refused = $this->call('POST', '/schedules', $this->input($withRule + ['missing' => $bad]));
            self::assertSame('invalid_options', $refused->get_data()['code'] ?? null, (string) wp_json_encode($bad));
        }
        $none = $this->call('POST', '/schedules', $this->input(['name' => 'Plain', 'missing' => 'template']));
        self::assertSame(400, $none->get_status());
        self::assertSame('invalid_options', $none->get_data()['code'] ?? null);
        self::assertSame('The template has no rules.missing; leave missing out', $none->get_data()['message'] ?? null);
        self::assertNull(self::schedules()->findByName('Nightly'), 'nothing was saved');

        $created = $this->call('POST', '/schedules', $this->input($withRule + ['missing' => 'template']));
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $s = $created->get_data()['schedule'];
        self::assertSame('template', $s['missing']);
        $plain = $this->call('POST', '/schedules', $this->input(['name' => 'Plain']))->get_data()['schedule'];
        self::assertArrayNotHasKey('missing', $plain, 'shown only when set');

        $lower = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 1, 'missing' => ['maxPercent' => 0]]);
        self::assertSame(200, $lower->get_status(), (string) wp_json_encode($lower->get_data()));
        self::assertSame(['maxPercent' => 0], $lower->get_data()['schedule']['missing']);
        $off = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 2, 'missing' => false]);
        self::assertFalse($off->get_data()['schedule']['missing']);
        $dropped = $this->call('PATCH', '/schedules/' . $s['id'], ['revision' => 3, 'missing' => null]);
        self::assertSame('missing_required', $dropped->get_data()['code'] ?? null, 'it can\'t be removed');

        // Moved to a template without the rule, the setting must go with it.
        $moved = ['revision' => 3, 'templateId' => $this->template['id'], 'templateRevision' => $this->template['revision']];
        $kept = $this->call('PATCH', '/schedules/' . $s['id'], $moved);
        self::assertSame('invalid_options', $kept->get_data()['code'] ?? null);
        $gone = $this->call('PATCH', '/schedules/' . $s['id'], $moved + ['missing' => null]);
        self::assertSame(200, $gone->get_status(), (string) wp_json_encode($gone->get_data()));
        self::assertArrayNotHasKey('missing', $gone->get_data()['schedule']);

        // A move back needs it again.
        $back = ['revision' => 4] + $withRule;
        self::assertSame('missing_required', $this->call('PATCH', '/schedules/' . $s['id'], $back)->get_data()['code'] ?? null);
        $again = $this->call('PATCH', '/schedules/' . $s['id'], $back + ['missing' => ['maxPercent' => 20]]);
        self::assertSame(200, $again->get_status(), (string) wp_json_encode($again->get_data()));
        self::assertSame(['maxPercent' => 20], $again->get_data()['schedule']['missing']);
    }

    public function test_pause_words_for_a_refused_phase_and_an_empty_feed(): void
    {
        $view = static fn (string $reason): ?string => SchedulesEndpoint::view(['version' => 1, 'lastImport' => null,
            'missing' => null, 'pause' => ['reason' => $reason, 'at' => '2026-12-02T06:00:00.000Z']])['pause']['message'];
        self::assertSame('too many entries were missing from the feed', $view('missing_refused'));
        self::assertSame('the feed was empty', $view('empty_feed'));
    }

    /**
     * @param  array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function input(array $change = []): array
    {
        return $change + [
            'name'             => 'Nightly',
            'templateId'       => $this->template['id'],
            'templateRevision' => $this->template['revision'],
            'sourceId'         => $this->source['id'],
            'cron'             => '0 6 * * *',
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $path = (string) strtok($route, '?');
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $path);
        $query = (string) parse_url($route, PHP_URL_QUERY);
        if ('' !== $query) {
            parse_str($query, $params);
            $request->set_query_params($params);
        }
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }

    private static function schedules(): ScheduleRepository
    {
        return Plugin::getInstance()->container()->get(ScheduleRepository::class);
    }
}
