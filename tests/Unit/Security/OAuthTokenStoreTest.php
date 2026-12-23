<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Security\CredentialError;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * The per-credential token options and their lock (connectors.md §10.4; Review Focus 1: a rotated refresh token
 * written until the write lands, and never past the lock).
 */
final class OAuthTokenStoreTest extends TestCase
{
    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = new OAuthHarness();
        $this->h->signIn('api');
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_write_retries_until_written_after_refresh(): void
    {
        $this->h->connect('api', ['accessToken' => 'old-access', 'refreshToken' => 'old-refresh', 'expiresAt' => (int) $this->h->clock->now + 30]);
        $this->h->protocol->onRefresh = function (): array {
            $this->h->db->failUpserts = 6;
            return ['accessToken' => 'new-access', 'refreshToken' => 'rotated'];
        };

        self::assertSame('new-access', $this->h->source('api')->get());

        self::assertSame('rotated', $this->h->tokens->read('api')['refreshToken'] ?? null);
        self::assertSame(0, $this->h->db->failUpserts, 'all six lost writes were tried again');
        self::assertSame(1, $this->h->protocol->calls['refresh']);
    }

    public function test_write_gives_up_10s_before_lock_expiry(): void
    {
        $held = $this->h->tokens->tryLock('api');
        self::assertNotNull($held);
        $taken = $this->h->clock->now;
        $this->h->db->failUpserts = PHP_INT_MAX;
        $identity = (string) $this->h->tokens->identity('api');

        try {
            $this->h->tokens->write('api', ['accessToken' => 'new-access'], $identity, $held['deadline']);
            self::fail('The write should have given up');
        } catch (ProviderError $e) {
            self::assertSame('CONNECT_FAILED', $e->errorCode);
            self::assertStringContainsString('reconnect if the next run fails', $e->getMessage());
            self::assertStringNotContainsString('new-access', $e->getMessage());
        }
        self::assertLessThanOrEqual(80.0, $this->h->clock->now - $taken);
        self::assertGreaterThan(79.0, $this->h->clock->now - $taken);
        // The lock is still held then, so no second refresh starts with the old token.
        self::assertNull($this->h->tokens->tryLock('api'));
    }

    public function test_write_drops_tokens_when_the_identity_changed(): void
    {
        $held = $this->h->tokens->tryLock('api');
        self::assertNotNull($held);
        $identity = (string) $this->h->tokens->identity('api');
        $this->h->tokens->release('api', $held['token']);
        $this->h->signIn('api', 'another-client');

        $held = $this->h->tokens->tryLock('api');
        self::assertNotNull($held);
        self::assertSame('identity-changed', $this->h->tokens->write('api', ['accessToken' => 'x'], $identity, $held['deadline']));
        self::assertNull($this->h->tokens->read('api'));
    }

    public function test_with_lock_waits_30s_then_is_busy(): void
    {
        $held = $this->h->tokens->tryLock('api');
        self::assertNotNull($held);
        $start = $this->h->clock->now;
        try {
            $this->h->tokens->withLock('api', static fn (): bool => true);
            self::fail('The lock was taken twice');
        } catch (CredentialError $e) {
            self::assertSame('OAUTH_BUSY', $e->errorCode);
            self::assertSame(OAuthTokenStore::BUSY_MESSAGE, $e->getMessage());
        }
        self::assertEqualsWithDelta(30.0, $this->h->clock->now - $start, 0.5);
        self::assertSame([0.5], array_values(array_unique($this->h->slept)), 'tried every 500 ms');
    }
}
