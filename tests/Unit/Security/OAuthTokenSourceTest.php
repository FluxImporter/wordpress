<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use DateTimeImmutable;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthCallback;
use FluxImporter\Security\OAuthInvalidGrant;
use FluxImporter\Security\OAuthStart;
use FluxImporter\Security\OAuthStates;
use FluxImporter\Security\OAuthTokenSource;
use FluxImporter\Security\SecretBox;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\OAuthHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The token source (connectors.md §10.5; Review Focus 1: one refresh at a time, never retried once sent).
 */
final class OAuthTokenSourceTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/shared/oauth/token';

    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = new OAuthHarness();
        $this->h->signIn('api');
        $this->h->connect('api', ['accessToken' => 'old-access', 'refreshToken' => 'old-refresh', 'expiresAt' => (int) $this->h->clock->now - 5]);
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_concurrent_get_makes_one_refresh(): void
    {
        $a = $this->h->source('api');
        $b = $this->h->source('api');
        $waited = null;
        $this->h->protocol->onRefresh = function () use ($b, &$waited): array {
            // B asks while A's refresh is in flight: it yields rather than refreshing too.
            try {
                $b->get();
            } catch (ProviderError $e) {
                $waited = $e;
            }
            return ['accessToken' => 'new-access', 'refreshToken' => 'rotated', 'expiresAt' => (int) $this->h->clock->now + 3600];
        };

        self::assertSame('new-access', $a->get());
        self::assertInstanceOf(ProviderError::class, $waited);
        self::assertSame($this->h->clock->now + 2.0, $waited->retryAt);
        self::assertSame(503, $waited->httpStatus);
        self::assertSame('new-access', $b->get());
        self::assertSame(1, $this->h->protocol->calls['refresh']);
        self::assertSame('rotated', $this->h->tokens->read('api')['refreshToken'] ?? null);
    }

    public function test_refresh_not_retried_after_send(): void
    {
        $this->h->protocol->onRefresh = static function (): array {
            throw new ProviderError('CONNECT_FAILED', 'auth.example.com answered HTTP 502. The refresh may have succeeded; try again, and reconnect if it keeps failing');
        };

        try {
            $this->h->source('api')->get();
            self::fail('The refresh should have failed');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
        }
        self::assertSame(1, $this->h->protocol->calls['refresh']);
        self::assertSame('old-refresh', $this->h->tokens->read('api')['refreshToken'] ?? null, 'the stored token is kept');
        self::assertNotNull($this->h->tokens->tryLock('api'), 'the lock was released');
    }

    public function test_refresh_timeout_then_next_caller_invalid_grant_shows_reconnect(): void
    {
        $calls = 0;
        $this->h->protocol->onRefresh = function () use (&$calls): array {
            if (1 === ++$calls) {
                $this->h->clock->advance(30);
                throw new ProviderError('CONNECT_FAILED', 'The refresh may have succeeded; try again, and reconnect if it keeps failing');
            }
            // The provider had rotated the token: the stored one is refused.
            throw new OAuthInvalidGrant();
        };
        try {
            $this->h->source('api')->get();
            self::fail('The first refresh should have timed out');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
        }

        try {
            $this->h->source('api')->get();
            self::fail('The second caller should be told to reconnect');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
        }
        self::assertTrue($this->h->tokens->read('api')['needsReconnect'] ?? false);
        self::assertTrue($this->h->credentials->list()[0]['needsReconnect'] ?? false);
    }

    public function test_invalid_grant_sets_needs_reconnect(): void
    {
        $this->h->protocol->onRefresh = static function (): array {
            throw new OAuthInvalidGrant();
        };

        try {
            $this->h->source('api')->get();
            self::fail('The refresh should have failed');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
            self::assertStringContainsString('Reconnect api', $e->getMessage());
            self::assertStringNotContainsString('old-refresh', $e->getMessage());
        }
        self::assertTrue($this->h->tokens->read('api')['needsReconnect'] ?? false);
        // Every later use fails the same way, without asking the provider again.
        try {
            $this->h->source('api')->get();
            self::fail('A credential that needs reconnecting was used');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
        }
        self::assertSame(1, $this->h->protocol->calls['refresh']);
    }

    public function test_a_sign_in_marked_for_reconnect_under_the_lock_gives_no_token_even_a_fresh_looking_one(): void
    {
        // Between the first read and the lock, another request marks the sign-in for reconnect, with a token that
        // looks fresh (step 2: Reconnect comes before another holder's token).
        $identity = (string) $this->h->tokens->identity('api');
        $this->h->db->before = function (string $sql) use ($identity): void {
            if (! str_contains($sql, 'flux_importer_oauth_lock_')) {
                return;
            }
            $this->h->db->before = null;
            $this->h->tokens->write('api', [
                'accessToken'    => 'other-access',
                'refreshToken'   => 'old-refresh',
                'expiresAt'      => (int) $this->h->clock->now + 3600,
                'needsReconnect' => true,
            ], $identity, $this->h->clock->now + 80);
        };

        try {
            $this->h->source('api')->get();
            self::fail('A sign-in marked for reconnect gave a token');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
            self::assertStringContainsString('Reconnect api', $e->getMessage());
        }
        self::assertNull($this->h->db->before, 'the mark landed between the reads');
        self::assertSame(0, $this->h->protocol->calls['refresh']);
        self::assertNotNull($this->h->tokens->tryLock('api'), 'the lock was released');
    }

    public function test_get_asks_the_gate_first(): void
    {
        $this->h->protocol->gate = static function (): void {
            throw new ProviderError('LICENCE_LAPSED', 'Your Flux Importer Pro licence has lapsed', 403);
        };

        try {
            $this->h->source('api')->get();
            self::fail('A lapsed licence used a token');
        } catch (ProviderError $e) {
            self::assertSame('LICENCE_LAPSED', $e->errorCode);
        }
        self::assertSame(0, $this->h->protocol->calls['refresh']);
    }

    public function test_token_source_carries_kind_and_profile(): void
    {
        $this->h->credentials->setOAuth('sheets', 'oauth2-code', ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');
        $this->h->credentials->setOAuth('shop', 'oauth2-client', ['profile' => 'shopify', 'shop' => 'flux-fixture.myshopify.com', 'clientId' => 'test-shopify-client-not-real'], 'test-shopify-secret-not-real');

        self::assertSame(['oauth2-code', 'generic'], [$this->h->source('api')->kind(), $this->h->source('api')->profile()]);
        self::assertSame(['oauth2-code', 'google'], [$this->h->source('sheets')->kind(), $this->h->source('sheets')->profile()]);
        self::assertSame(['oauth2-client', 'shopify'], [$this->h->source('shop')->kind(), $this->h->source('shop')->profile()]);
        self::assertSame(0, $this->h->protocol->calls['refresh'] + $this->h->protocol->calls['requireLicence'], 'no token was asked for');
        try {
            $this->h->source('gone')->kind();
            self::fail('A missing credential has a kind');
        } catch (ProviderError $e) {
            self::assertSame('CREDENTIAL_MISSING', $e->errorCode);
        }
    }

    public function test_a_shopify_token_source_carries_its_shop_and_others_none(): void
    {
        // connectors.md §2.8, D51: the Shopify connector refuses a credential made for another store, before any request.
        $this->h->credentials->setOAuth('shop', 'oauth2-client', ['profile' => 'shopify', 'shop' => 'Flux-Fixture.myshopify.com', 'clientId' => 'test-shopify-client-not-real'], 'test-shopify-secret-not-real');
        $this->h->credentials->setOAuth('sheets', 'oauth2-code', ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');

        self::assertSame('flux-fixture.myshopify.com', $this->h->source('shop')->shop());
        self::assertNull($this->h->source('sheets')->shop());
        self::assertNull($this->h->source('api')->shop());
        self::assertSame(0, $this->h->protocol->calls['refresh'] + $this->h->protocol->calls['requireLicence'], 'no token was asked for');
        try {
            $this->h->source('gone')->shop();
            self::fail('A missing credential has a shop');
        } catch (ProviderError $e) {
            self::assertSame('CREDENTIAL_MISSING', $e->errorCode);
        }
    }

    public function test_fresh_token_is_used_and_invalidate_refreshes_once(): void
    {
        $this->h->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $this->h->clock->now + 61]);
        $source = $this->h->source('api');
        self::assertSame('t1', $source->get());
        self::assertSame(0, $this->h->protocol->calls['refresh']);
        $this->h->protocol->onRefresh = static fn (): array => ['accessToken' => 't2', 'expiresAt' => 1_900_000_000];
        self::assertSame('t2', $source->invalidate());
        self::assertSame(1, $this->h->protocol->calls['refresh']);
        self::assertSame('r1', $this->h->tokens->read('api')['refreshToken'] ?? null, 'no refresh token in the answer: kept');
    }

    public function test_invalidate_on_a_source_that_never_gave_a_token_refreshes(): void
    {
        // The stored token looks fresh, but the caller was refused with it: the stored token is the stale one.
        $this->h->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $this->h->clock->now + 3600]);
        $this->h->protocol->onRefresh = static fn (): array => ['accessToken' => 't2', 'expiresAt' => 1_900_000_000];

        self::assertSame('t2', $this->h->source('api')->invalidate());
        self::assertSame(1, $this->h->protocol->calls['refresh']);
        self::assertSame('t2', $this->h->tokens->read('api')['accessToken'] ?? null);
    }

    public function test_no_refresh_starts_near_the_deadline(): void
    {
        // 39 s left: less than a token request (30 s) and the write margin (10 s).
        $source = $this->h->source('api', $this->h->clock->now + 39.0);

        try {
            $source->get();
            self::fail('A refresh started near the deadline');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
            self::assertStringContainsString('fetch again', $e->getMessage());
        }
        self::assertSame(0, $this->h->protocol->calls['refresh'], 'nothing was sent, so nothing was rotated');
        self::assertSame('old-refresh', $this->h->tokens->read('api')['refreshToken'] ?? null);
        $held = $this->h->tokens->tryLock('api');
        self::assertNotNull($held, 'the lock was released');
        $this->h->tokens->release('api', $held['token']);

        // With 40 s left it starts.
        $this->h->protocol->onRefresh = static fn (): array => ['accessToken' => 'new-access', 'refreshToken' => 'new-refresh'];
        self::assertSame('new-access', $this->h->source('api', $this->h->clock->now + 40.0)->get());
    }

    public function test_near_the_deadline_get_answers_a_stored_token_that_has_not_expired_yet(): void
    {
        // 30 s left on the token: inside the 60 s skew, so it would be refreshed, but not expired.
        $this->h->connect('api', ['accessToken' => 'old-access', 'refreshToken' => 'old-refresh', 'expiresAt' => (int) $this->h->clock->now + 30]);
        $source = $this->h->source('api', $this->h->clock->now + 39.0);

        self::assertSame('old-access', $source->get(), 'it may outlast the fetch');
        self::assertSame(0, $this->h->protocol->calls['refresh']);

        // invalidate() never takes it: the provider refused that token.
        try {
            $source->invalidate();
            self::fail('invalidate() answered the refused token');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
        }
        self::assertSame(0, $this->h->protocol->calls['refresh']);

        // Once it has expired, get() fails as before.
        $this->h->clock->advance(31.0);
        try {
            $this->h->source('api', $this->h->clock->now + 39.0)->get();
            self::fail('An expired token was answered');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
        }
        self::assertSame(0, $this->h->protocol->calls['refresh']);
        self::assertSame('old-refresh', $this->h->tokens->read('api')['refreshToken'] ?? null);
    }

    public function test_a_refresh_answered_after_the_fetchs_deadline_still_writes_the_rotated_token(): void
    {
        $deadline = $this->h->clock->now + 45.0;
        $this->h->protocol->onRefresh = function (): array {
            // The provider answers 50 s later: past the fetch's deadline, still inside the lock's life.
            $this->h->clock->advance(50.0);
            return ['accessToken' => 'new-access', 'refreshToken' => 'rotated-refresh', 'expiresAt' => (int) $this->h->clock->now + 3600];
        };

        $token = $this->h->source('api', $deadline)->get();

        self::assertSame('new-access', $token);
        self::assertGreaterThan($deadline, $this->h->clock->now);
        self::assertSame(1, $this->h->protocol->calls['refresh']);
        self::assertSame('rotated-refresh', $this->h->tokens->read('api')['refreshToken'] ?? null, 'the rotated token is kept');
    }

    public function test_reconnect_error_survives_a_lost_needs_reconnect_write(): void
    {
        $this->h->protocol->onRefresh = function (): array {
            $this->h->db->failUpserts = PHP_INT_MAX;
            throw new OAuthInvalidGrant();
        };

        try {
            $this->h->source('api')->get();
            self::fail('The refresh should have failed');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode, 'not the lost write\'s CONNECT_FAILED');
            self::assertStringContainsString('Reconnect api', $e->getMessage());
        }
        $this->h->db->failUpserts = 0;
        self::assertNotNull($this->h->tokens->tryLock('api'), 'the lock was released');
    }

    public function test_answer_times_become_epoch_seconds(): void
    {
        self::assertSame(1_796_130_000, OAuthTokenSource::epochSeconds(1_796_130_000));
        self::assertSame(1_796_130_000, OAuthTokenSource::epochSeconds(1_796_130_000.75));
        self::assertSame(1_796_130_000, OAuthTokenSource::epochSeconds('1796130000'));
        self::assertSame(1_796_130_000, OAuthTokenSource::epochSeconds(1_796_130_000_123), 'milliseconds');
        foreach ([null, 'soon', 0, -5, true, [], INF] as $none) {
            self::assertNull(OAuthTokenSource::epochSeconds($none));
        }
        $tokens = OAuthTokenSource::fromAnswer(
            ['accessToken' => 'a', 'refreshToken' => 'r', 'expiresAt' => 1_796_130_000_000, 'refreshExpiresAt' => '1796200000'],
            null,
            null,
        );
        self::assertSame(1_796_130_000, $tokens['expiresAt']);
        self::assertSame(1_796_200_000, $tokens['refreshExpiresAt']);
    }

    public function test_pkce_challenge_matches_the_shared_vectors(): void
    {
        $vectors = self::json(__DIR__ . '/../../Fixtures/shared/oauth/pkce.json');
        self::assertNotEmpty($vectors);
        foreach ($vectors as $vector) {
            self::assertSame($vector['challenge'], OAuthStart::challenge((string) $vector['verifier']), (string) $vector['name']);
        }
    }

    public function test_disconnect_deletes_tokens_even_when_revoke_fails(): void
    {
        $this->h->credentials->setOAuth('sheets', 'oauth2-code', ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');
        $this->h->connect('sheets', ['accessToken' => 'test-google-access-not-real', 'refreshToken' => 'test-google-refresh-not-real']);
        $this->h->protocol->onRevoke = static function (): void {
            throw new ProviderError('CONNECT_FAILED', 'oauth2.googleapis.com answered HTTP 500');
        };
        $start = new OAuthStart($this->h->credentials, $this->h->tokens, new OAuthStates($this->h->db, $this->h->clock->reader()), $this->h->clock->reader());

        self::assertSame('failed', $start->disconnect('sheets'));

        self::assertSame('test-google-refresh-not-real', $this->h->protocol->revoked[0]['token'] ?? null);
        self::assertNull($this->h->tokens->read('sheets'));
    }

    public function test_callback_answers_error_and_deletes_the_record_when_the_keys_cannot_open_the_secret(): void
    {
        $this->h->credentials->setOAuth('shop', 'oauth2-code', ['profile' => 'shopify', 'shop' => 'flux-fixture.myshopify.com', 'clientId' => 'test-shopify-client-not-real'], 'test-shopify-secret-not-real');
        $states = new OAuthStates($this->h->db, $this->h->clock->reader());
        $states->create('test-state', ['credential' => 'shop', 'profile' => 'shopify', 'shop' => 'flux-fixture.myshopify.com', 'userId' => 7, 'createdAt' => (int) $this->h->clock->now]);
        $GLOBALS['wp_test_current_user_id'] = 7;
        // The site's keys changed: nothing sealed opens.
        $locked = new CredentialStore(static function (): SecretBox {
            throw new CredentialError('CREDENTIALS_UNAVAILABLE', 'The site\'s keys are unusable', 500);
        }, $this->h->tokens);

        try {
            $location = (new OAuthCallback($states, $locked))->respond('code=test-code-not-real&shop=flux-fixture.myshopify.com&state=test-state');
        } finally {
            unset($GLOBALS['wp_test_current_user_id']);
        }

        self::assertStringEndsWith('&oauth=error', $location);
        self::assertNull($states->read('test-state'));
    }

    /**
     * The core layer of the shared token cases (fixtures README, "Which layer checks what"): each case replayed
     * through a protocol that answers its `answer` (or `tokens`, or its error), checking the token state the carry-over
     * rules write, `needsReconnect`, the completion result and the reconnect message.
     *
     * @return array<string, array{string}>
     */
    public static function tokenCases(): array
    {
        $cases = [];
        foreach (glob(self::FIXTURES . '/*/exchange.json') ?: [] as $file) {
            $name = basename(dirname($file));
            $cases[$name] = [$name];
        }
        ksort($cases);

        return $cases;
    }

    #[DataProvider('tokenCases')]
    public function test_token_cases_core_layer(string $case): void
    {
        $exchange = self::json(self::FIXTURES . "/{$case}/exchange.json");
        $expected = self::json(self::FIXTURES . "/{$case}/expected.json");
        $h = new OAuthHarness(true, new FakeClock((float) self::time($exchange['now'])));
        try {
            $name = (string) $exchange['name'];
            $credential = $exchange['credential'];
            $kind = (string) $credential['kind'];
            unset($credential['kind']);
            $h->credentials->setOAuth($name, $kind, $credential, $exchange['secrets']['clientSecret'] ?? null);
            if (null !== ($exchange['stored'] ?? null)) {
                $h->connect($name, self::times($exchange['stored']));
            }
            $answer = array_key_exists('answer', $expected) ? $expected['answer'] : ($expected['tokens'] ?? null);
            $respond = static function () use ($answer, $expected): array {
                if (true === ($answer['invalidGrant'] ?? false)) {
                    throw new OAuthInvalidGrant();
                }
                if (isset($expected['error'])) {
                    throw new ProviderError((string) $expected['error'], 'The provider failed: ' . $expected['messageIncludes']);
                }
                return self::times((array) $answer);
            };
            $h->protocol->onRefresh = $respond;
            $h->protocol->onClientCredentials = $respond;
            $h->protocol->onExchange = $respond;
            $h->protocol->onRevoke = static function () use ($answer): void {
                if (true === ($answer['revokeFailed'] ?? false)) {
                    // The protocol's masked error for no answer, a timeout or any other status.
                    throw new ProviderError('CONNECT_FAILED', 'oauth2.googleapis.com didn\'t revoke the sign-in');
                }
            };
            if (isset($expected['tokens']['scope']) && ! isset($answer['scope']) && ! isset($credential['scope'])) {
                // The answer names no scope: the profile's fixed one was requested and is stored.
                $h->protocol->fixedScopes[(string) $credential['profile']] = $expected['tokens']['scope'];
            }

            [$result, $error] = self::replay($h, $name, (string) $exchange['grant'], $exchange);

            if (array_key_exists('result', $expected)) {
                self::assertSame($expected['result'], $result['result'] ?? null);
                self::assertNull($h->tokens->read($name));
                return;
            }
            if (isset($expected['error'])) {
                self::assertInstanceOf(ProviderError::class, $error);
                self::assertSame($expected['error'], $error->errorCode);
                self::assertStringContainsString((string) $expected['messageIncludes'], $error->getMessage());
                foreach ($expected['messageExcludes'] ?? [] as $text) {
                    self::assertStringNotContainsString((string) $text, $error->getMessage());
                }
                self::assertSame(true === ($expected['needsReconnect'] ?? false), true === ($h->tokens->read($name)['needsReconnect'] ?? false));
                return;
            }
            self::assertNull($error, null === $error ? '' : $error->getMessage());
            if ('revoke' === $exchange['grant']) {
                // Disconnect reports the revoke as delete does (connectors.md §10.5).
                self::assertArrayHasKey('revoke', $expected, 'a revoke case says what the core reports');
                self::assertSame($expected['revoke'], $result['revoke'] ?? null);
            }
            $tokens = $h->tokens->read($name);
            if (null === $expected['tokens']) {
                self::assertNull($tokens);
                return;
            }
            self::assertIsArray($tokens);
            $kept = array_intersect_key($tokens, array_flip(['accessToken', 'refreshToken', 'expiresAt', 'refreshExpiresAt', 'scope']));
            self::assertEquals(self::times($expected['tokens']), $kept);
        } finally {
            $h->cleanup();
        }
    }

    /**
     * @param  array<string, mixed> $exchange
     * @return array{array<string, mixed>|null, ProviderError|null}
     */
    private static function replay(OAuthHarness $h, string $name, string $grant, array $exchange): array
    {
        try {
            if ('authorization_code' === $grant) {
                $start = new \FluxImporter\Security\OAuthStart($h->credentials, $h->tokens, new \FluxImporter\Security\OAuthStates($h->db, $h->clock->reader()), $h->clock->reader());
                $GLOBALS['wp_test_current_user_id'] = 7;
                $started = $start->start($name, 7);
                $states = new \FluxImporter\Security\OAuthStates($h->db, $h->clock->reader());
                $read = $states->read($started['state']);
                self::assertNotNull($read);
                self::assertTrue($states->storeCode($started['state'], $read['raw'], (string) $exchange['input']['code']));
                $complete = new \FluxImporter\Security\OAuthComplete($h->credentials, $h->tokens, $states, $h->clock->reader());
                $result = $complete->complete($started['state'], $started['tabSecret'], 7);
                if ('error' === $result['result']) {
                    return [$result, new ProviderError((string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''))];
                }
                return [$result, null];
            }
            if ('revoke' === $grant) {
                $start = new \FluxImporter\Security\OAuthStart($h->credentials, $h->tokens, new \FluxImporter\Security\OAuthStates($h->db, $h->clock->reader()), $h->clock->reader());
                $revoke = $start->disconnect($name);
                $stored = $exchange['stored'];
                self::assertSame(
                    $stored['refreshToken'] ?? $stored['accessToken'],
                    $h->protocol->revoked[0]['token'] ?? null,
                    'the refresh token, or else the access token, is revoked',
                );
                return [['revoke' => $revoke], null];
            }
            $h->source($name)->get();
            return [null, null];
        } catch (ProviderError $e) {
            return [null, $e];
        }
    }

    /**
     * The fixture's ISO times as the code keeps them: epoch seconds.
     *
     * @param  array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function times(array $state): array
    {
        foreach (['expiresAt', 'refreshExpiresAt'] as $key) {
            if (is_string($state[$key] ?? null)) {
                $state[$key] = self::time($state[$key]);
            }
        }

        return $state;
    }

    private static function time(string $iso): int
    {
        return (new DateTimeImmutable($iso))->getTimestamp();
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
