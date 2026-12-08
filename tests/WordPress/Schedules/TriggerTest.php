<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Schedules\TriggerEndpoint;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The push trigger on a real WordPress (WordPress Task 29): WordPress's own routing, header and body handling, then a
 * tick that starts the run.
 */
final class TriggerTest extends TestCase
{
    private ?LocalHttpServer $feed = null;

    private string $run = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = 'trg-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        wp_clear_scheduled_hook(Scheduler::HOOK, ['now']);
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_trigger_then_tick_starts_one_job(): void
    {
        $this->feed = LocalHttpServer::start(
            "sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n",
            ['Content-Type' => 'text/csv'],
        );
        $id = $this->schedule();
        wp_clear_scheduled_hook(Scheduler::HOOK, ['now']);

        wp_set_current_user($this->owner());
        $made = $this->call('POST', '/schedules/' . $id . '/trigger-token');
        self::assertSame(201, $made->get_status(), (string) wp_json_encode($made->get_data()));
        $token = (string) $made->get_data()['token'];
        $url = (string) $made->get_data()['url'];
        self::assertStringContainsString('flux-importer/v1/schedules/trigger', $url);
        self::assertStringContainsString('id=' . $id, $url);
        $view = $this->call('GET', '/schedules/' . $id)->get_data()['schedule'];
        self::assertTrue($view['trigger']);
        self::assertSame($url, $view['triggerUrl']);
        self::assertStringNotContainsString($token, (string) wp_json_encode($view));
        self::assertArrayNotHasKey('triggerTokenHash', $view);
        wp_set_current_user(0);

        // No user: the route checks its own token. A webhook's JSON payload is ignored.
        self::assertSame(401, $this->trigger($id, 'wrong', '{}')->get_status());
        $accepted = $this->trigger($id, $token, '{"event":"publish","id":"other"}');
        self::assertSame(202, $accepted->get_status(), (string) wp_json_encode($accepted->get_data()));
        self::assertNotFalse(wp_next_scheduled(Scheduler::HOOK, ['now']), 'a tick at once');
        self::assertSame($accepted->get_data()['due'], self::schedules()->find($id)['due']['at'] ?? null);

        $again = $this->trigger($id, $token);
        self::assertSame(429, $again->get_status());
        self::assertSame('too_many_triggers', $again->get_data()['code']);
        self::assertMatchesRegularExpression('/^([1-9]|[1-5][0-9]|60)$/', $again->get_headers()['Retry-After'] ?? '');

        // WordPress itself refuses a JSON body that doesn't parse, before the route runs (a platform answer).
        $broken = $this->trigger($id, $token, '{"event":', 'application/json');
        self::assertSame(400, $broken->get_status());
        self::assertSame('rest_invalid_json', $broken->get_data()['code']);

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null, (string) wp_json_encode($row));
        self::assertNull($row['due']);
        self::assertSame(2, $this->postCount(), 'one job imported the feed');
        $jobs = $this->jobsOf((string) $row['templateId']);
        self::assertCount(1, $jobs, 'exactly one job');

        // Revoked: every token is refused.
        wp_set_current_user($this->owner());
        self::assertSame(['revoked' => true], $this->call('DELETE', '/schedules/' . $id . '/trigger-token')->get_data());
        wp_set_current_user(0);
        self::assertSame(401, $this->trigger($id, $token)->get_status());

        // Only an administrator makes or revokes a token.
        self::assertSame(401, $this->call('POST', '/schedules/' . $id . '/trigger-token')->get_status());
        self::assertSame(401, $this->call('DELETE', '/schedules/' . $id . '/trigger-token')->get_status());
    }

    private function trigger(
        string $id,
        ?string $token,
        string $body = '',
        string $type = 'text/plain'
    ): WP_REST_Response {
        $request = new WP_REST_Request('POST', '/flux-importer/v1/schedules/trigger');
        $request->set_query_params(['id' => $id]);
        if (null !== $token) {
            $request->set_header(TriggerEndpoint::HEADER, $token);
        }
        if ('' !== $body) {
            $request->set_header('Content-Type', $type);
            $request->set_body($body);
        }

        return rest_ensure_response(rest_do_request($request));
    }

    private function schedule(): string
    {
        $template = (new TemplateRepository($GLOBALS['wpdb']))->create($this->run, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        self::assertIsArray($template);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => $this->run,
            'url'  => 'http://127.0.0.1:' . $this->feed?->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        wp_set_current_user($this->owner());
        $created = $this->call('POST', '/schedules', [
            'name'             => $this->run,
            'templateId'       => $template['id'],
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]);
        wp_set_current_user(0);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return (string) $created->get_data()['schedule']['id'];
    }

    private function owner(): int
    {
        $user = get_user_by('login', $this->run);
        if (false !== $user) {
            return $user->ID;
        }
        $id = wp_insert_user([
            'user_login' => $this->run,
            'user_pass'  => wp_generate_password(),
            'user_email' => $this->run . '@example.com',
            'role'       => 'administrator',
        ]);
        if (! is_int($id)) {
            throw new RuntimeException('The owner was not created');
        }

        return $id;
    }

    private function postCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            '_flux_importer_key',
            $wpdb->esc_like($this->run) . '%',
        ));
    }

    /**
     * @return list<string>
     */
    private function jobsOf(string $templateId): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s AND dry_run = 0",
            $templateId,
        ));
    }

    private static function scheduler(): Scheduler
    {
        return Plugin::getInstance()->container()->get(Scheduler::class);
    }

    private static function schedules(): ScheduleRepository
    {
        return Plugin::getInstance()->container()->get(ScheduleRepository::class);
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
