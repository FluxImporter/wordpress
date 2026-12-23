<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Security;

use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthTokenSource;
use FluxImporter\Security\OAuthTokenStore;

/**
 * The token options on a real options table and object cache (connectors.md §10.4; Review Focus 1).
 */
final class OAuthTokenStoreTest extends OAuthTestCase
{
    public function test_read_bypasses_object_cache(): void
    {
        $this->signIn();
        $this->connect('example-api', ['accessToken' => 'test-access-1-not-real']);
        $option = OAuthTokenStore::optionName('example-api');
        // Another request's stale copy in the object cache, as a persistent cache could hold it.
        wp_cache_set($option, 'stale', 'options');
        wp_cache_set('notoptions', [$option => true], 'options');

        self::assertSame('test-access-1-not-real', $this->tokens->read('example-api')['accessToken'] ?? null);

        $this->connect('example-api', ['accessToken' => 'test-access-2-not-real']);
        self::assertFalse(wp_cache_get($option, 'options'), 'a write drops the cached copy');
        self::assertSame('test-access-2-not-real', $this->tokens->read('example-api')['accessToken'] ?? null);
        global $wpdb;
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option));
        self::assertContains($autoload, ['off', 'no'], 'tokens are never autoloaded');
    }

    public function test_write_to_b_during_a_refresh_keeps_a_new_tokens(): void
    {
        $this->signIn('a');
        $this->signIn('b', 'client-b');
        $this->signIn('c', 'client-c');
        $this->connect('a', ['accessToken' => 'old-a', 'refreshToken' => 'refresh-a', 'expiresAt' => (int) $this->clock->now - 5]);
        $this->protocol->onRefresh = function (): array {
            // While A refreshes, B's tokens are written and the admin edits C, which rewrites the credentials option.
            $this->connect('b', ['accessToken' => 'new-b', 'refreshToken' => 'rotated-b']);
            $this->credentials->setOAuth('c', CredentialStore::OAUTH_CODE, [
                'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
                'tokenUrl'     => 'https://auth.example.com/oauth/token',
                'clientId'     => 'client-c-edited',
            ], null);
            return ['accessToken' => 'new-a', 'refreshToken' => 'rotated-a'];
        };

        $source = new OAuthTokenSource('a', $this->credentials, $this->tokens, $this->protocol, $this->clock->reader());
        self::assertSame('new-a', $source->get());

        self::assertSame('rotated-a', $this->tokens->read('a')['refreshToken'] ?? null);
        self::assertSame('rotated-b', $this->tokens->read('b')['refreshToken'] ?? null);
        self::assertSame('client-c-edited', $this->credentials->info('c')['fields']['clientId'] ?? null);
    }

    /**
     * @param array<string, mixed> $tokens
     */
    private function connect(string $name, array $tokens): void
    {
        $identity = (string) $this->tokens->identity($name);
        $this->tokens->withLock($name, fn (float $deadline): string => $this->tokens->write($name, $tokens, $identity, $deadline));
    }
}
