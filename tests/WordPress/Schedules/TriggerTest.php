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

    /**
     * Wave 5 Task 24: an add-on marks a source's schedules due (`connectors.md` §11.3 step 9), on the trigger's due
     * path, and the tick runs it once. A second mark within 60 s is deferred to a tick at that moment, not refused.
     */
    public function test_mark_due_soon_then_tick_starts_one_job(): void
    {
        $this->feed = LocalHttpServer::start(
            "sku,name\n{$this->run}-1,Lamp\n",
            ['Content-Type' => 'text/csv'],
        );
        $id = $this->schedule();
        $source = (string) self::schedules()->find($id)['sourceId'];
        wp_clear_scheduled_hook(Scheduler::HOOK, ['now']);

        self::assertSame(1, self::scheduler()->markDueSoon($source));

        $row = self::schedules()->find($id);
        self::assertSame(TriggerEndpoint::BY, $row['due']['by'] ?? null, (string) wp_json_encode($row));
        self::assertNotFalse(wp_next_scheduled(Scheduler::HOOK, ['now']), 'a tick at once');

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null, (string) wp_json_encode($row));
        self::assertNull($row['due']);
        self::assertSame(1, $this->postCount());
        self::assertCount(1, $this->jobsOf((string) $row['templateId']), 'exactly one job');

        self::assertSame(1, self::scheduler()->markDueSoon($source), 'deferred, not refused');
        $due = self::schedules()->find($id)['due'] ?? null;
        self::assertIsString($due['notBefore'] ?? null);
        $at = (int) strtotime((string) $due['notBefore']);
        self::assertSame($at, wp_next_scheduled(Scheduler::HOOK, ['soon', $at]), 'a tick at that moment');
        wp_clear_scheduled_hook(Scheduler::HOOK, ['soon', $at]);

        // Run now doesn't wait for a pending deferral: its mark has no notBefore, so the next tick runs it.
        wp_set_current_user($this->owner());
        $run = $this->call('POST', '/schedules/' . $id . '/run');
        wp_set_current_user(0);
        self::assertSame(200, $run->get_status(), (string) wp_json_encode($run->get_data()));
        self::assertArrayNotHasKey('notBefore', (array) (self::schedules()->find($id)['due'] ?? null));
        self::scheduler()->tick();
        self::assertNull(self::schedules()->find($id)['due'], 'the tick ran it at once');
        self::assertSame('unchanged', self::schedules()->find($id)['lastLaunch']['outcome'] ?? null);
    }

    /**
     * WordPress.org review, round 2: a webhook never starts a user import, through WordPress's own routing either.
     */
    public function test_a_user_schedule_is_never_triggered(): void
    {
        $this->feed = LocalHttpServer::start("sku,name\n{$this->run}u1,Ann\n", ['Content-Type' => 'text/csv']);
        $id = $this->schedule(['entity' => 'user'], ['user_login' => ['type' => 'text', 'from' => 'sku']]);
        wp_clear_scheduled_hook(Scheduler::HOOK, ['now']);

        wp_set_current_user($this->owner());
        $made = $this->call('POST', '/schedules/' . $id . '/trigger-token');
        self::assertSame([403, TriggerEndpoint::USERS_CODE], [$made->get_status(), $made->get_data()['code'] ?? null]);
        wp_set_current_user(0);

        // A token stored before this rule (or by any other way) stops working.
        $token = TriggerEndpoint::newToken();
        $row = self::schedules()->find($id);
        self::assertIsArray($row);
        self::assertNotNull(self::schedules()->write($id, (int) $row['version'], ['triggerTokenHash' => $token['hash']]));
        $refused = $this->trigger($id, $token['token']);

        self::assertSame(403, $refused->get_status(), (string) wp_json_encode($refused->get_data()));
        self::assertSame(TriggerEndpoint::USERS_MESSAGE, $refused->get_data()['message'] ?? null);
        self::assertFalse(wp_next_scheduled(Scheduler::HOOK, ['now']), 'no tick');
        self::assertNull(self::schedules()->find($id)['due']);
        self::assertFalse(get_user_by('login', $this->run . 'u1'));
    }

    /**
     * The case left over from round 2: a webhook marks a post schedule due, then an administrator switches it to a
     * template that imports users before the tick. The tick refuses the run, so no user is made.
     */
    public function test_a_webhook_run_is_refused_when_its_schedule_now_imports_users(): void
    {
        $this->feed = LocalHttpServer::start(
            "sku,name\n{$this->run}w1,Ann\n",
            ['Content-Type' => 'text/csv'],
        );
        $id = $this->schedule();
        wp_set_current_user($this->owner());
        $token = (string) $this->call('POST', '/schedules/' . $id . '/trigger-token')->get_data()['token'];
        wp_set_current_user(0);
        self::assertSame(202, $this->trigger($id, $token)->get_status());

        $users = (new TemplateRepository($GLOBALS['wpdb']))->create($this->run . '-users', '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['user_login' => ['type' => 'text', 'from' => 'sku']],
        ]);
        self::assertIsArray($users);
        wp_set_current_user($this->owner());
        $switched = $this->call('PATCH', '/schedules/' . $id, [
            'revision'         => self::schedules()->find($id)['revision'] ?? null,
            'templateId'       => $users['id'],
            'templateRevision' => $users['revision'],
        ]);
        wp_set_current_user(0);
        self::assertSame(200, $switched->get_status(), (string) wp_json_encode($switched->get_data()));
        self::assertNotNull(self::schedules()->find($id)['due'] ?? null, 'still due from the webhook');

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        self::assertSame(Scheduler::TRIGGER_USERS_CODE, $row['lastLaunch']['errorCode'] ?? null, (string) wp_json_encode($row));
        self::assertNull($row['due']);
        self::assertTrue($row['enabled']);
        self::assertSame([], $this->jobsOf((string) $users['id']), 'no job');
        self::assertFalse(get_user_by('login', $this->run . 'w1'), 'no user');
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

    /**
     * @param array<string, mixed>|null $target
     * @param array<string, mixed>|null $fields
     */
    private function schedule(?array $target = null, ?array $fields = null): string
    {
        $template = (new TemplateRepository($GLOBALS['wpdb']))->create($this->run, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => $target ?? ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => $fields ?? ['post_title' => ['type' => 'text', 'from' => 'name']],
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
