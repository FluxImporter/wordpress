<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Security;

use FluxImporter\Security\OAuthInvalidGrant;
use FluxImporter\Security\OAuthStart;
use WP_REST_Request;

/**
 * `POST flux-importer/v1/oauth/complete` (connectors.md §10.3 step 3, §10.8; Review Focus: single use, bound to the
 * user and the tab, and written under the credential's lock).
 */
final class OAuthCompleteTest extends OAuthTestCase
{
    public function test_completes_with_the_tab_secret_and_writes_tokens(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $seen = [];
        $this->protocol->onExchange = static function (array $credential, ?string $secret, string $code, string $verifier, string $redirectUri) use (&$seen): array {
            $seen = compact('code', 'verifier', 'redirectUri', 'secret');
            return ['accessToken' => 'test-access-not-real', 'refreshToken' => 'test-refresh-not-real', 'expiresAt' => 1_796_130_000];
        };

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame(['result' => 'connected'], $answer);
        self::assertSame('test-code-not-real', $seen['code']);
        self::assertSame(OAuthStart::redirectUri(), $seen['redirectUri']);
        self::assertSame('test-client-secret-not-real', $seen['secret']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $seen['verifier']);
        $tokens = $this->tokens->read('example-api');
        self::assertSame('test-refresh-not-real', $tokens['refreshToken'] ?? null);
        self::assertSame('catalog.read', $tokens['scope'] ?? null, 'the requested scope, the answer naming none');
        self::assertSame($admin, $tokens['connectedBy'] ?? null);
        self::assertSame((int) $this->clock->now, $tokens['connectedAt'] ?? null);
        self::assertNull($this->states->read($signedIn['state']), 'single use');
    }

    public function test_another_tabs_secret_is_expired(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $mine = $this->signedIn($admin);

        $answer = $this->complete()->complete($mine['state'], 'another-tabs-secret', $admin);

        self::assertSame(['result' => 'expired'], $answer);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNull($this->states->read($mine['state']), 'the record is deleted');
    }

    public function test_other_user(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $other = $this->admin('other');
        $signedIn = $this->signedIn($admin);

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $other);

        self::assertSame(['result' => 'other_user'], $answer);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNotNull($this->states->read($signedIn['state']), 'left to expire');
    }

    public function test_double_click_exchanges_once(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $inner = null;
        $this->protocol->onExchange = function () use ($signedIn, $admin, &$inner): array {
            // The second click arrives while the first is exchanging.
            $inner = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);
            return ['accessToken' => 'test-access-not-real'];
        };

        $first = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);
        $again = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame('connected', $first['result']);
        self::assertNotSame('connected', $inner['result'] ?? null);
        self::assertSame(['result' => 'expired'], $again);
        self::assertSame(1, $this->protocol->calls['exchange']);
    }

    public function test_complete_writes_under_lock(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $this->protocol->onExchange = function (): array {
            self::assertNull($this->tokens->tryLock('example-api'), 'the lock is held while exchanging');
            return ['accessToken' => 'test-access-not-real'];
        };
        // A refresh holds the lock for 10 s; completion waits for it.
        $held = $this->tokens->tryLock('example-api');
        self::assertNotNull($held);
        $start = $this->clock->now;
        $this->onSleep = function () use ($held, $start): void {
            if ($this->clock->now >= $start + 10) {
                $this->tokens->release('example-api', $held['token']);
            }
        };

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame('connected', $answer['result']);
        self::assertGreaterThanOrEqual(10.0, $this->clock->now - $start);
        self::assertLessThan(11.0, $this->clock->now - $start);
        self::assertSame('test-access-not-real', $this->tokens->read('example-api')['accessToken'] ?? null);
    }

    public function test_complete_gives_up_after_30s_and_keeps_the_record(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        self::assertNotNull($this->tokens->tryLock('example-api'));
        $start = $this->clock->now;

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame('error', $answer['result']);
        self::assertGreaterThanOrEqual(30.0, $this->clock->now - $start);
        self::assertLessThan(31.0, $this->clock->now - $start);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNotNull($this->states->read($signedIn['state']), 'the record stays, to expire');
    }

    public function test_a_code_that_expires_during_the_lock_wait_is_expired(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        // 100 s of the code's 120 s pass; then a refresh holds the lock for 25 s.
        $this->clock->advance(100.0);
        $held = $this->tokens->tryLock('example-api');
        self::assertNotNull($held);
        $start = $this->clock->now;
        $this->onSleep = function () use ($held, $start): void {
            if ($this->clock->now >= $start + 25) {
                $this->tokens->release('example-api', $held['token']);
            }
        };

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame(['result' => 'expired'], $answer);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNull($this->states->read($signedIn['state']), 'claimed, so gone');
    }

    public function test_a_licence_check_that_throws_is_an_error_not_a_crash(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $this->protocol->gate = static function (): void {
            throw new \RuntimeException('licence server timed out');
        };

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        self::assertSame('error', $answer['result']);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNotNull($this->states->read($signedIn['state']), 'left to try again');
    }

    public function test_edited_credential_keeps_no_tokens(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $this->signIn('example-api', 'another-fixture-client');

        $answer = $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin);

        // connectors.md §10.8: a credential edited since start is `expired`.
        self::assertSame(['result' => 'expired'], $answer);
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNull($this->tokens->read('example-api'));
    }

    public function test_invalid_grant_on_exchange(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $this->protocol->onExchange = static function (): array {
            throw new OAuthInvalidGrant();
        };

        self::assertSame(['result' => 'invalid_grant'], $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin));
        self::assertNull($this->tokens->read('example-api'));
    }

    public function test_route_needs_manage_options_and_answers_result(): void
    {
        // The plugin's own route, built from the container: real time.
        $this->clock->now = (float) time();
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin);
        $request = new WP_REST_Request('POST', '/flux-importer/v1/oauth/complete');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['state' => $signedIn['state'], 'tabSecret' => $signedIn['tabSecret']]));

        wp_set_current_user(0);
        self::assertSame(401, rest_do_request($request)->get_status());
        self::assertNotNull($this->states->read($signedIn['state']));

        wp_set_current_user($admin);
        $response = rest_do_request($request);
        self::assertSame(200, $response->get_status());
        self::assertSame(['result' => 'connected'], $response->get_data());
    }
}
