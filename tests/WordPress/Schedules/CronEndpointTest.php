<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Schedules\CronToken;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST flux-importer/v1/cron` and `cron/token` (spec C14): the real-cron endpoint checks its own token.
 */
final class CronEndpointTest extends TestCase
{
    public function test_refuses_wrong_token(): void
    {
        $none = $this->cron(null);
        self::assertSame(401, $none->get_status(), 'no token set');
        self::assertSame('unauthorized', $none->get_data()['code']);

        wp_set_current_user(1);
        $made = $this->call('POST', '/cron/token');
        self::assertSame(201, $made->get_status());
        $token = (string) $made->get_data()['token'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertSame(['exists' => true], $this->call('GET', '/cron/token')->get_data(), 'never shown again');
        self::assertSame(hash('sha256', $token), get_option(CronToken::OPTION));
        wp_set_current_user(0);

        foreach ([null, '', 'wrong', strtoupper($token), hash('sha256', $token), $token . 'x'] as $given) {
            $refused = $this->cron($given);
            self::assertSame(401, $refused->get_status(), (string) wp_json_encode($given));
            self::assertSame('unauthorized', $refused->get_data()['code']);
            self::assertStringNotContainsString($token, (string) wp_json_encode($refused->get_data()));
        }

        $ran = $this->cron($token);
        self::assertSame(200, $ran->get_status(), (string) wp_json_encode($ran->get_data()));
        self::assertSame(['more' => false], $ran->get_data());

        // Only an administrator makes or revokes the token.
        foreach ([['POST', '/cron/token'], ['GET', '/cron/token'], ['DELETE', '/cron/token']] as [$method, $route]) {
            self::assertSame(401, $this->call($method, $route)->get_status(), $method . ' ' . $route);
        }
        wp_set_current_user(1);
        self::assertSame(['revoked' => true], $this->call('DELETE', '/cron/token')->get_data());
        wp_set_current_user(0);
        self::assertSame(401, $this->cron($token)->get_status(), 'a revoked token is refused');
    }

    private function cron(?string $token): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', '/flux-importer/v1/cron');
        if (null !== $token) {
            $request->set_header('X-Flux-Cron-Token', $token);
        }

        return rest_ensure_response(rest_do_request($request));
    }

    private function call(string $method, string $route): WP_REST_Response
    {
        return rest_ensure_response(rest_do_request(new WP_REST_Request($method, '/flux-importer/v1' . $route)));
    }
}
