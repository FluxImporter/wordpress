<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Api\Endpoints\SchedulesEndpoint;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\TriggerEndpoint;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\ScheduleHarness;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The push trigger (WordPress Task 29; `docs/shared/schedule-trigger.md`; EmDash `triggerSchedule`): body size, then
 * the token, then the interval, then Run now's pause and busy checks; one 401 for every refusal of the token.
 */
final class TriggerEndpointTest extends TestCase
{
    private ScheduleHarness $h;

    private TriggerEndpoint $trigger;

    private SchedulesEndpoint $routes;

    private string $id;

    private string $templateId;

    protected function setUp(): void
    {
        $this->h = new ScheduleHarness();
        $this->trigger = new TriggerEndpoint(
            $this->h->schedules,
            $this->h->jobs,
            $this->h->templates,
            $this->h->s->clock->reader(),
        );
        $this->routes = new SchedulesEndpoint(
            $this->h->schedules,
            $this->h->templates,
            $this->h->s->sources,
            new TemplateValidator(),
            $this->h->scheduler,
        );
        $this->templateId = $this->h->template();
        // Not due by itself: its next run is a day away, so only a trigger marks it.
        $this->id = $this->h->schedule($this->templateId, 's-1', [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now + 86400),
        ]);
        $GLOBALS['wp_test_current_user_id'] = ScheduleHarness::OWNER;
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_valid_token_sets_due_and_answers_202(): void
    {
        $token = $this->token($this->id);
        $revision = $this->h->row($this->id)['revision'];

        $answer = $this->post($this->id, $token, '{"event":"entry.publish","id":"nope"}');

        $now = Scheduler::iso($this->h->s->clock->now);
        self::assertSame(202, $answer->get_status());
        self::assertSame(['due' => $now], $answer->get_data());
        $row = $this->h->row($this->id);
        self::assertSame(['at' => $now, 'by' => 'trigger'], $row['due'], 'the mark says a webhook queued it');
        self::assertSame($now, $row['lastTriggerAt']);
        self::assertSame($revision, $row['revision'], 'a trigger is not a route edit');
        self::assertSame(
            [['timestamp' => time(), 'hook' => Scheduler::HOOK, 'args' => ['now']]],
            array_map(static fn (array $e): array => ['timestamp' => time()] + $e, $GLOBALS['wp_test_cron']),
            'a tick at once, as Run now asks for',
        );
        self::assertSame(1, $GLOBALS['wp_test_spawned_cron'] ?? 0, 'WP-Cron is woken, so a quiet site runs it');

        // A due mark already set keeps its time and its force.
        $this->h->s->clock->advance(61);
        $this->write($this->id, ['due' => ['at' => '2026-01-01T00:00:00.000Z', 'force' => true]]);
        $again = $this->post($this->id, $token);
        self::assertSame(202, $again->get_status());
        self::assertSame(['due' => '2026-01-01T00:00:00.000Z'], $again->get_data());
        self::assertSame(['at' => '2026-01-01T00:00:00.000Z', 'force' => true], $this->h->row($this->id)['due']);
    }

    public function test_wrong_missing_token_or_unknown_schedule_answer_401_alike(): void
    {
        $token = $this->token($this->id);
        $bare = $this->h->schedule($this->templateId, 's-1', ['name' => 'No trigger']);
        $paused = $this->h->schedule($this->templateId, 's-1', ['name' => 'Paused', 'enabled' => false]);
        $pausedToken = $this->token($paused);

        $refusals = [
            'wrong token'          => $this->post($this->id, self::wrong($token)),
            'no header'            => $this->post($this->id, null),
            'empty token'          => $this->post($this->id, ''),
            'token in upper case'  => $this->post($this->id, strtoupper($token)),
            'the stored hash'      => $this->post($this->id, hash('sha256', $token)),
            'token and more'       => $this->post($this->id, $token . 'x'),
            'token with spaces'    => $this->post($this->id, ' ' . $token . ' '),
            'repeated header'      => $this->post($this->id, [$token, $token]),
            'joined by a server'   => $this->post($this->id, $token . ', ' . $token),
            'unknown schedule'     => $this->post('00000000-0000-4000-8000-000000000000', $token),
            'malformed id'         => $this->post('../' . $this->id, $token),
            'no id'                => $this->post(null, $token),
            'empty id'             => $this->post('', $token),
            'id in the body only'  => $this->post(null, $token, (string) wp_json_encode(['id' => $this->id])),
            'schedule without one' => $this->post($bare, $token),
            'another\'s token'     => $this->post($paused, $token),
            'wrong one, paused'    => $this->post($paused, self::wrong($pausedToken)),
        ];

        $first = null;
        foreach ($refusals as $case => $answer) {
            self::assertSame(401, $answer->get_status(), $case);
            self::assertSame([], $answer->get_headers(), $case . ': no Retry-After');
            $first ??= $answer->get_data();
            self::assertSame($first, $answer->get_data(), $case . ': the same body');
            self::assertStringNotContainsString($token, (string) wp_json_encode($answer->get_data()), $case);
        }
        self::assertSame('unauthorized', $first['code'] ?? null);
        self::assertSame(['status' => 401], $first['data'] ?? null);
        self::assertNull($this->h->row($this->id)['due'], 'nothing marked');
        self::assertArrayNotHasKey('lastTriggerAt', array_filter($this->h->row($this->id)));
        self::assertSame([], $GLOBALS['wp_test_cron']);

        // The header's name is read in any case.
        $request = $this->request($this->id, null);
        $request->set_header('x-flux-trigger-token', $token);
        self::assertSame(202, $this->trigger->trigger($request)->get_status());
    }

    public function test_token_stored_hashed_and_shown_once(): void
    {
        $made = $this->routes->createTriggerToken($this->routeRequest($this->id));

        self::assertInstanceOf(WP_REST_Response::class, $made);
        self::assertSame(201, $made->get_status());
        $token = (string) ($made->get_data()['token'] ?? '');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token, '32 random bytes in base64url');
        self::assertSame(
            add_query_arg('id', $this->id, rest_url('flux-importer/v1/schedules/trigger')),
            $made->get_data()['url'] ?? null,
        );

        $row = $this->h->row($this->id);
        self::assertSame(hash('sha256', $token), $row['triggerTokenHash'], 'only the SHA-256 is stored');
        self::assertSame(1, $row['revision'], 'not a route edit');

        $view = SchedulesEndpoint::view($row);
        $shown = (string) wp_json_encode($view);
        self::assertTrue($view['trigger'] ?? null);
        self::assertSame($made->get_data()['url'], $view['triggerUrl'] ?? null);
        self::assertArrayNotHasKey('triggerTokenHash', $view);
        self::assertStringNotContainsString($token, $shown, 'never shown again');
        self::assertStringNotContainsString(hash('sha256', $token), $shown, 'nor its hash');

        $none = SchedulesEndpoint::view($this->h->row($this->h->schedule($this->templateId, 's-1', ['name' => 'B'])));
        self::assertArrayNotHasKey('trigger', $none);
        self::assertArrayNotHasKey('triggerUrl', $none);
        self::assertArrayNotHasKey('lastTriggerAt', $none);

        $unknown = $this->routes->createTriggerToken($this->routeRequest('00000000-0000-4000-8000-000000000000'));
        self::assertSame('schedule_not_found', $unknown->get_error_code());
    }

    public function test_second_trigger_within_60s_is_429_with_retry_after(): void
    {
        $token = $this->token($this->id);
        self::assertSame(202, $this->post($this->id, $token)->get_status());
        // The run starts and ends; the interval still counts from the accepted trigger.
        $this->write($this->id, ['due' => null]);

        foreach ([[0.0, '60'], [0.5, '60'], [1.0, '59'], [59.0, '1'], [59.5, '1']] as [$later, $retry]) {
            $at = (float) strtotime((string) $this->h->row($this->id)['lastTriggerAt']);
            $this->h->s->clock->now = $at + $later;
            $refused = $this->post($this->id, $token);
            self::assertSame(429, $refused->get_status(), (string) $later);
            self::assertSame('too_many_triggers', $refused->get_data()['code'] ?? null);
            self::assertSame(['Retry-After' => $retry], $refused->get_headers(), (string) $later);
            self::assertMatchesRegularExpression('/^[0-9]+$/', $refused->get_headers()['Retry-After']);
            self::assertSame(
                'This schedule was triggered less than 60 seconds ago; try again in ' . $retry
                    . ('1' === $retry ? ' second' : ' seconds'),
                $refused->get_data()['message'] ?? null,
                'EmDash\'s wording, with the singular for 1',
            );

            // Without the token, the interval is never told.
            self::assertSame(401, $this->post($this->id, self::wrong($token))->get_status());
            self::assertSame(401, $this->post($this->id, null)->get_status());
        }
        self::assertNull($this->h->row($this->id)['due'], 'a refused trigger marks nothing');

        $this->h->s->clock->now = (float) strtotime((string) $this->h->row($this->id)['lastTriggerAt']) + 60;
        self::assertSame(202, $this->post($this->id, $token)->get_status(), 'a minute later it is taken');
    }

    public function test_simultaneous_triggers_get_one_202(): void
    {
        $token = $this->token($this->id);
        $other = new TriggerEndpoint(
            $this->h->schedules,
            $this->h->jobs,
            $this->h->templates,
            $this->h->s->clock->reader(),
        );
        $raced = false;
        $GLOBALS['wpdb']->onUpdate = function () use (&$raced, $other, $token): void {
            if ($raced) {
                return;
            }
            $raced = true;
            // The other request writes between this one's read and its write.
            self::assertSame(202, $other->trigger($this->request($this->id, $token))->get_status());
        };

        $loser = $this->post($this->id, $token);
        $GLOBALS['wpdb']->onUpdate = null;

        self::assertSame(429, $loser->get_status(), 'the interval is checked again after a lost write');
        self::assertCount(1, $GLOBALS['wp_test_cron']);
    }

    /**
     * WordPress.org review, round 2: a webhook never starts a user import. A schedule whose template imports users
     * gets no token, and a token it already has is refused (after the token check, so a stranger still gets 401).
     */
    public function test_a_user_schedule_gets_no_token(): void
    {
        $id = $this->h->schedule($this->usersTemplate(), 's-1', [
            'name'      => 'Members nightly',
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now + 86400),
        ]);

        $made = $this->routes->createTriggerToken($this->routeRequest($id));

        self::assertInstanceOf(\WP_Error::class, $made);
        self::assertSame(TriggerEndpoint::USERS_CODE, $made->get_error_code());
        self::assertSame(TriggerEndpoint::USERS_MESSAGE, $made->get_error_message());
        self::assertSame(403, $made->get_error_data()['status'] ?? null);
        self::assertNull($this->h->row($id)['triggerTokenHash']);
    }

    public function test_a_token_on_a_schedule_that_now_imports_users_stops_working(): void
    {
        $token = $this->token($this->id);
        $this->write($this->id, ['templateId' => $this->usersTemplate()]);

        $refused = $this->post($this->id, $token);

        self::assertSame(403, $refused->get_status());
        self::assertSame(TriggerEndpoint::USERS_CODE, $refused->get_data()['code'] ?? null);
        self::assertSame(TriggerEndpoint::USERS_MESSAGE, $refused->get_data()['message'] ?? null);
        self::assertNull($this->h->row($this->id)['due']);
        self::assertArrayNotHasKey('lastTriggerAt', array_filter($this->h->row($this->id)));
        self::assertSame(401, $this->post($this->id, self::wrong($token))->get_status(), 'token first');
    }

    /**
     * WordPress.org review, round 2, the case left over: a webhook marked the schedule due, then an administrator
     * switched it to a template that imports users before the tick. The run is refused when it would start: no fetch,
     * no job, no pause and no failure counted, and the mark goes.
     */
    public function test_a_run_a_webhook_queued_is_refused_once_its_template_imports_users(): void
    {
        $id = $this->fedSchedule();
        $token = $this->token($id);
        self::assertSame(202, $this->post($id, $token)->get_status());
        $this->toUsersTemplate($id);
        $requests = count($this->h->s->server->requests);

        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertSame('failed', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame(Scheduler::TRIGGER_USERS_CODE, $row['lastLaunch']['errorCode'] ?? null);
        self::assertNull($row['due'], 'the mark goes');
        self::assertNull($row['current']);
        self::assertTrue($row['enabled'], 'not paused');
        self::assertSame(0, (int) $row['launchFailures'], 'not a failed fetch');
        self::assertSame([], $this->h->jobs->created, 'no job');
        self::assertSame($requests, count($this->h->s->server->requests), 'no fetch');
    }

    public function test_run_now_after_a_webhook_lets_the_administrator_start_the_user_import(): void
    {
        $id = $this->fedSchedule();
        self::assertSame(202, $this->post($id, $this->token($id))->get_status());
        $this->toUsersTemplate($id);

        $queued = $this->routes->run($this->routeRequest($id));

        self::assertInstanceOf(WP_REST_Response::class, $queued);
        self::assertArrayNotHasKey('by', $this->h->row($id)['due'], 'Run now is the administrator\'s mark');
        $this->h->scheduler->tick();
        self::assertSame('started', $this->h->row($id)['lastLaunch']['outcome'] ?? null);
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_a_webhook_mark_its_cron_time_also_reaches_runs_as_a_scheduled_run(): void
    {
        $id = $this->fedSchedule();
        self::assertSame(202, $this->post($id, $this->token($id))->get_status());
        $this->toUsersTemplate($id);
        $this->h->dueAgain($id);

        $this->h->scheduler->tick();

        self::assertSame('started', $this->h->row($id)['lastLaunch']['outcome'] ?? null, 'its own schedule runs it');
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_a_webhook_never_tags_a_mark_already_set_by_run_now_or_the_clock(): void
    {
        $token = $this->token($this->id);
        $this->write($this->id, ['due' => ['at' => '2026-01-01T00:00:00.000Z']]);

        self::assertSame(202, $this->post($this->id, $token)->get_status());

        self::assertSame(['at' => '2026-01-01T00:00:00.000Z'], $this->h->row($this->id)['due']);
    }

    public function test_paused_schedule_is_409(): void
    {
        $token = $this->token($this->id);
        $this->write($this->id, ['enabled' => false, 'pause' => ['reason' => 'fetch_failed', 'at' => 'x']]);

        $refused = $this->post($this->id, $token);

        self::assertSame(409, $refused->get_status());
        self::assertSame('schedule_paused', $refused->get_data()['code'] ?? null);
        self::assertSame('The schedule is paused', $refused->get_data()['message'] ?? null);
        self::assertSame(['status' => 409], $refused->get_data()['data'] ?? null);
        self::assertArrayNotHasKey('lastTriggerAt', array_filter($this->h->row($this->id)));
        self::assertSame(401, $this->post($this->id, self::wrong($token))->get_status(), 'token first');
    }

    public function test_busy_schedule_is_409_and_nothing_is_queued(): void
    {
        $token = $this->token($this->id);
        // A launch of the schedule in flight.
        $this->write($this->id, ['current' => ['phase' => 'job', 'jobId' => 41, 'claimedAt' => 'x']]);
        $inFlight = $this->post($this->id, $token);
        self::assertSame(409, $inFlight->get_status());
        self::assertSame('schedule_busy', $inFlight->get_data()['code'] ?? null);
        self::assertStringNotContainsString('41', (string) wp_json_encode($inFlight->get_data()), 'no job ID');

        // Another import of its template, which would make the launch busy.
        $this->write($this->id, ['current' => null]);
        $this->h->jobs->seed($this->templateId, '2026-12-08T10:00:00.000Z');
        $other = $this->post($this->id, $token);
        self::assertSame(409, $other->get_status());
        self::assertSame($inFlight->get_data(), $other->get_data());

        $row = $this->h->row($this->id);
        self::assertNull($row['due'], 'refused, not queued (Ruling 37)');
        self::assertNull($row['lastTriggerAt'], 'a refusal starts no interval');
        self::assertSame([], $GLOBALS['wp_test_cron']);
    }

    public function test_rotated_token_refuses_old(): void
    {
        $old = $this->token($this->id);
        $new = $this->token($this->id);

        self::assertNotSame($old, $new);
        self::assertSame(401, $this->post($this->id, $old)->get_status());
        self::assertSame(202, $this->post($this->id, $new)->get_status());

        $revoked = $this->routes->revokeTriggerToken($this->routeRequest($this->id));
        self::assertInstanceOf(WP_REST_Response::class, $revoked);
        self::assertSame(['revoked' => true], $revoked->get_data());
        $row = $this->h->row($this->id);
        self::assertNull($row['triggerTokenHash']);
        self::assertSame(1, $row['revision'], 'not a route edit');
        $this->h->s->clock->advance(61);
        self::assertSame(401, $this->post($this->id, $new)->get_status(), 'revoked: every token is refused');
        self::assertArrayNotHasKey('trigger', SchedulesEndpoint::view($row));
    }

    public function test_body_up_to_64_kib_is_ignored_and_a_larger_one_is_413_before_the_token(): void
    {
        $token = $this->token($this->id);

        $tooLarge = $this->post($this->id, $token, str_repeat('a', TriggerEndpoint::BODY_MAX_BYTES + 1));
        self::assertSame(413, $tooLarge->get_status());
        self::assertSame('body_too_large', $tooLarge->get_data()['code'] ?? null);
        self::assertSame(413, $this->post('nope', null, str_repeat('a', 70000))->get_status(), 'before the token');
        self::assertNull($this->h->row($this->id)['due']);

        $atCap = $this->post($this->id, $token, str_repeat('{', TriggerEndpoint::BODY_MAX_BYTES));
        self::assertSame(202, $atCap->get_status(), 'any body up to the cap is ignored, parsed or not');
    }

    private function token(string $id): string
    {
        $made = $this->routes->createTriggerToken($this->routeRequest($id));
        self::assertInstanceOf(WP_REST_Response::class, $made);

        return (string) $made->get_data()['token'];
    }

    /**
     * @param string|list<string>|null $token One header value, several (a repeated header), or none.
     */
    private function post(?string $id, string|array|null $token, string $body = ''): WP_REST_Response
    {
        return $this->trigger->trigger($this->request($id, $token, $body));
    }

    /**
     * @param  string|list<string>|null $token
     * @return WP_REST_Request<array<string, mixed>>
     */
    private function request(?string $id, string|array|null $token, string $body = ''): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/flux-importer/v1/schedules/trigger');
        $request->set_query_params(null === $id ? [] : ['id' => $id]);
        foreach (null === $token ? [] : (array) $token as $value) {
            $request->add_header(TriggerEndpoint::HEADER, $value);
        }
        $request->set_body($body);

        return $request;
    }

    /**
     * @return WP_REST_Request<array<string, mixed>>
     */
    private function routeRequest(string $id): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/flux-importer/v1/schedules/' . $id . '/trigger-token');
        $request->set_url_params(['id' => $id]);

        return $request;
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function write(string $id, array $patch): void
    {
        self::assertNotNull($this->h->schedules->write($id, (int) $this->h->row($id)['version'], $patch));
    }

    /**
     * A schedule on a source that serves a feed, not due by itself, and its id.
     */
    private function fedSchedule(): string
    {
        $url = 'https://feeds.example.com/members.csv';
        $this->h->s->server->serveFile($url, new FakeFile("sku,name\nann,Ann\n", 'v1'));

        return $this->h->schedule($this->templateId, $this->h->s->source($url), [
            'name'      => 'Fed',
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now + 86400),
        ]);
    }

    /**
     * Switches the schedule to a template that imports users, as an administrator's edit does.
     */
    private function toUsersTemplate(string $id): void
    {
        $users = $this->usersTemplate();
        $this->write($id, [
            'templateId'       => $users,
            'templateRevision' => (int) ($this->h->templates->find($users)['revision'] ?? 0),
        ]);
    }

    private function usersTemplate(): string
    {
        $row = $this->h->templates->create('Members', '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['user_login' => ['type' => 'text', 'from' => 'sku']],
        ]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    /**
     * `$token` with its first character changed. A base64url token can start with `x`, so `x` alone would not do.
     */
    private static function wrong(string $token): string
    {
        return ('x' === $token[0] ? 'y' : 'x') . substr($token, 1);
    }
}
