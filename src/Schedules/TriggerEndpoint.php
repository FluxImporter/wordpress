<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Storage\Repositories\TemplateRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The push trigger (WordPress Task 29; `docs/shared/schedule-trigger.md`; EmDash `triggerSchedule`):
 * `POST flux-importer/v1/schedules/trigger?id=<id>` with the schedule's token in `X-Flux-Trigger-Token` marks the
 * schedule due, as Run now does, and asks for a tick at once.
 *
 * The route checks its own token, as the real-cron endpoint does, so a webhook needs no WordPress login. The checks
 * run in the contract's order: the body's size (413), the token (401), the interval (429), then Run now's pause and
 * busy checks (409). A wrong token, no token, an unknown schedule and one without a trigger get one 401, so a 429 or
 * 409 tells nothing without the token. Refusals carry fixed messages, never a job ID. The token is read from its
 * header only and is never logged or answered; the body is never parsed.
 *
 * A webhook never starts a user import (WordPress.org review, round 2): a schedule whose template imports users gets
 * no token, and a token it has is refused with `trigger_users_refused` (403), after the token check. The due mark a
 * trigger sets says `by: "trigger"`, so the scheduler also refuses the run when the schedule moved to a user template
 * after the trigger (`Scheduler::TRIGGER_USERS_CODE`).
 */
final class TriggerEndpoint extends BaseEndpoint
{
    public const ROUTE = 'schedules/trigger';

    /** The header that carries the token; WordPress reads header names in any case. */
    public const HEADER = 'X-Flux-Trigger-Token';

    /** The token's random bytes (base64url, 43 characters). */
    public const TOKEN_BYTES = 32;

    /** The largest body taken and ignored (Ruling 36); a larger one is 413 before the token. */
    public const BODY_MAX_BYTES = 65536;

    /** After an accepted trigger, the schedule's next one is refused this long. */
    public const INTERVAL_SECONDS = 60;

    private const WRITE_ATTEMPTS = 5;

    /** What a schedule id looks like; anything else is an unknown schedule without a database read. */
    private const ID = '/^[A-Za-z0-9-]{1,64}$/D';

    /** What a token looks like. A repeated header, which arrives joined by a comma, never does. */
    private const TOKEN = '/^[A-Za-z0-9_-]{1,128}$/D';

    /** What a hash is compared with when the schedule or its hash is missing, so each refusal costs the same. */
    private const NO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** A due mark's `by` when a webhook set it; Run now and the clock leave it out. */
    public const BY = 'trigger';

    /** The refusal of a schedule whose template imports users. */
    public const USERS_CODE = 'trigger_users_refused';

    public const USERS_MESSAGE = 'This schedule imports users, and a webhook can\'t start a user import. An '
        . 'administrator can start it with Run now.';

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param ScheduleRepository    $schedules The schedules.
     * @param ScheduleJobs          $jobs      The runner's jobs, for the busy check a launch makes.
     * @param TemplateRepository    $templates The templates, to refuse a schedule that imports users.
     * @param Closure(): float|null $now       The clock, in seconds.
     */
    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly ScheduleJobs $jobs,
        private readonly TemplateRepository $templates,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function register(): void
    {
        // Registered before `schedules/<id>`, which would otherwise take this path as an id.
        $this->registerRoute(self::ROUTE, [
            'methods'             => 'POST',
            'callback'            => [$this, 'trigger'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * A new token and the hash that is stored; the token is answered once and kept nowhere.
     *
     * @return array{token: string, hash: string}
     */
    public static function newToken(): array
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of random bytes
        $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');

        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    /**
     * The trigger's URL for the schedule, on the site's REST address.
     */
    public static function url(string $id): string
    {
        return add_query_arg('id', $id, rest_url(self::NAMESPACE . '/' . self::ROUTE));
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function trigger(WP_REST_Request $request): WP_REST_Response
    {
        // A request without a body has none (null) before it is read.
        if (strlen((string) $request->get_body()) > self::BODY_MAX_BYTES) {
            return self::refusal('body_too_large', 'The body is over 64 KiB; the trigger ignores bodies', 413);
        }
        $query = $request->get_query_params();
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        $given = $request->get_header(self::HEADER);
        $token = is_string($given) && 1 === preg_match(self::TOKEN, $given) ? $given : '';
        $row = 1 === preg_match(self::ID, $id) ? $this->schedules->find($id) : null;
        $stored = is_string($row['triggerTokenHash'] ?? null) ? $row['triggerTokenHash'] : null;
        $matches = hash_equals($stored ?? self::NO_HASH, hash('sha256', $token));
        if (null === $row || null === $stored || '' === $token || ! $matches) {
            return self::unauthorized();
        }
        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            // Checked again after a lost write: a rotation, another trigger, a pause or a launch may have won it.
            if (null === $row || $stored !== $row['triggerTokenHash']) {
                return self::unauthorized();
            }
            if (self::importsUsers($this->templates, (string) $row['templateId'])) {
                return self::refusal(self::USERS_CODE, self::USERS_MESSAGE, 403);
            }
            $now = ($this->now)();
            $wait = self::wait($row, $now);
            if ($wait > 0) {
                $retry = (string) max(1, min(self::INTERVAL_SECONDS, (int) ceil($wait)));
                return self::refusal('too_many_triggers', sprintf(
                    'This schedule was triggered less than %d seconds ago; try again in %s %s',
                    self::INTERVAL_SECONDS,
                    $retry,
                    '1' === $retry ? 'second' : 'seconds',
                ), 429, ['Retry-After' => $retry]);
            }
            if (! $row['enabled']) {
                return self::refusal('schedule_paused', 'The schedule is paused', 409);
            }
            if (is_array($row['current']) || null !== $this->jobs->active((string) $row['templateId'])) {
                return self::refusal(
                    'schedule_busy',
                    'The schedule or its template is being imported; try again when the run ends',
                    409,
                );
            }
            $at = Scheduler::iso($now);
            $due = is_array($row['due']) ? $row['due'] : [];
            $mark = ['at' => is_string($due['at'] ?? null) ? $due['at'] : $at];
            if (true === ($due['force'] ?? null)) {
                $mark['force'] = true;
            }
            // Only a mark this webhook made says so: one Run now or the clock set first stays theirs.
            if ([] === $due || self::BY === ($due['by'] ?? null)) {
                $mark['by'] = self::BY;
            }
            $written = $this->schedules->write($id, (int) $row['version'], ['due' => $mark, 'lastTriggerAt' => $at]);
            if (null !== $written) {
                self::tickNow();
                return new WP_REST_Response(['due' => $mark['at']], 202);
            }
            $row = $this->schedules->find($id);
        }

        return self::refusal('conflict', 'The schedule kept changing; try again', 409);
    }

    /**
     * Whether the template imports users.
     */
    public static function importsUsers(TemplateRepository $templates, string $templateId): bool
    {
        $template = $templates->find($templateId)['template'] ?? null;
        $plain = null === $template ? null : json_decode(JsonValue::encode($template), true);

        return 'user' === ($plain['target']['entity'] ?? null);
    }

    /**
     * As Run now: a tick at once. WP-Cron is woken too, so a site without visitors runs it; a site on real cron
     * (`DISABLE_WP_CRON`) runs it at its next cron call.
     */
    private static function tickNow(): void
    {
        wp_schedule_single_event(time(), Scheduler::HOOK, ['now']);
        if (! defined('DISABLE_WP_CRON') || ! DISABLE_WP_CRON) {
            spawn_cron();
        }
    }

    /**
     * The seconds left before the schedule takes another trigger; 0 or less when it takes one now.
     *
     * @param array<string, mixed> $row
     */
    private static function wait(array $row, float $now): float
    {
        $last = is_string($row['lastTriggerAt'] ?? null) ? strtotime($row['lastTriggerAt']) : false;

        return false === $last ? 0.0 : min((float) self::INTERVAL_SECONDS, $last + self::INTERVAL_SECONDS - $now);
    }

    private static function unauthorized(): WP_REST_Response
    {
        return self::refusal('unauthorized', 'A valid X-Flux-Trigger-Token header is required', 401);
    }

    /**
     * A refusal in WordPress's REST error shape, with headers a `WP_Error` can't carry (`Retry-After`).
     *
     * @param string                $code    The error code.
     * @param string                $message A fixed message.
     * @param int                   $status  The HTTP status.
     * @param array<string, string> $headers Extra headers.
     */
    private static function refusal(string $code, string $message, int $status, array $headers = []): WP_REST_Response
    {
        return new WP_REST_Response(
            ['code' => $code, 'message' => $message, 'data' => ['status' => $status]],
            $status,
            $headers,
        );
    }
}
