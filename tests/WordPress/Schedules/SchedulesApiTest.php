<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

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
}
