<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Api\BaseEndpoint;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The real-cron endpoint (spec C14): `POST flux-importer/v1/cron` runs one tick for any caller that sends the token
 * in `X-Flux-Cron-Token`; `cron/token` makes (shown once), checks and revokes it for administrators.
 */
final class CronEndpoint extends BaseEndpoint
{
    public function __construct(private readonly Scheduler $scheduler, private readonly CronToken $token)
    {
    }

    public function register(): void
    {
        // It checks its own token, so a crontab line needs no WordPress login.
        $this->registerRoute('cron', [
            'methods'             => 'POST',
            'callback'            => [$this, 'tick'],
            'permission_callback' => '__return_true',
        ]);
        $this->registerRoute('cron/token', ['methods' => 'GET', 'callback' => [$this, 'status']]);
        $this->registerRoute('cron/token', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('cron/token', ['methods' => 'DELETE', 'callback' => [$this, 'revoke']]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function tick(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $given = $request->get_header(CronToken::HEADER);
        if (! $this->token->verify(is_string($given) ? $given : null)) {
            // The same answer for no token set, none sent and a wrong one.
            return $this->error('unauthorized', 'A valid X-Flux-Cron-Token header is required', 401);
        }
        $this->scheduler->tick();

        return new WP_REST_Response(['more' => $this->scheduler->workLeft()]);
    }

    public function status(): WP_REST_Response
    {
        return new WP_REST_Response(['exists' => $this->token->exists()]);
    }

    public function create(): WP_REST_Response
    {
        return new WP_REST_Response(['token' => $this->token->create()], 201);
    }

    public function revoke(): WP_REST_Response
    {
        $this->token->revoke();

        return new WP_REST_Response(['revoked' => true]);
    }
}
