<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Security;

use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthCallback;
use FluxImporter\Security\OAuthComplete;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthStart;
use FluxImporter\Security\OAuthStates;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeOAuthProtocol;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The OAuth machinery over the real options table, with a fake clock whose waits cost no real time and a fake
 * protocol registered as Flux Importer Pro registers its own.
 */
abstract class OAuthTestCase extends TestCase
{
    protected FakeClock $clock;

    protected OAuthTokenStore $tokens;

    protected CredentialStore $credentials;

    protected OAuthStates $states;

    protected FakeOAuthProtocol $protocol;

    /** @var (\Closure(): void)|null Runs after each of the token store's waits: another request's turn. */
    protected ?\Closure $onSleep = null;

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $this->clock = new FakeClock(1_796_126_400.0);
        $box = static fn (): SecretBox => SecretBox::fromWordPress();
        $this->tokens = new OAuthTokenStore($wpdb, $box, $this->clock->reader(), function (float $seconds): void {
            $this->clock->advance($seconds);
            if (null !== $this->onSleep) {
                ($this->onSleep)();
            }
        });
        $this->credentials = new CredentialStore($box, $this->tokens);
        $this->states = new OAuthStates($wpdb, $this->clock->reader());
        $this->protocol = new FakeOAuthProtocol();
        OAuthProtocols::register($this->protocol);
    }

    protected function tearDown(): void
    {
        OAuthProtocols::clear();
        parent::tearDown();
    }

    protected function admin(string $login = 'oauth-admin'): int
    {
        $id = wp_insert_user([
            'user_login' => $login . '-' . wp_rand(),
            'user_pass'  => wp_generate_password(),
            'role'       => 'administrator',
        ]);
        self::assertIsInt($id);

        return $id;
    }

    protected function signIn(string $name = 'example-api', string $clientId = 'flux-fixture-client'): void
    {
        $this->credentials->setOAuth($name, CredentialStore::OAUTH_CODE, [
            'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
            'tokenUrl'     => 'https://auth.example.com/oauth/token',
            'clientId'     => $clientId,
            'scope'        => 'catalog.read',
        ], 'test-client-secret-not-real');
    }

    protected function start(): OAuthStart
    {
        return new OAuthStart($this->credentials, $this->tokens, $this->states, $this->clock->reader());
    }

    protected function complete(): OAuthComplete
    {
        return new OAuthComplete($this->credentials, $this->tokens, $this->states, $this->clock->reader());
    }

    protected function oauthCallback(): OAuthCallback
    {
        return new OAuthCallback($this->states, $this->credentials);
    }

    /**
     * Starts a sign-in as `$user` and brings the provider's callback back with `$code`: what the browser does
     * between Connect and the Sources tab.
     *
     * @return array{state: string, tabSecret: string, location: string}
     */
    protected function signedIn(int $user, string $name = 'example-api', string $code = 'test-code-not-real'): array
    {
        wp_set_current_user($user);
        $started = $this->start()->start($name, $user);
        $location = $this->oauthCallback()->respond('code=' . rawurlencode($code) . '&state=' . rawurlencode($started['state']));

        return ['state' => $started['state'], 'tabSecret' => $started['tabSecret'], 'location' => $location];
    }

    /**
     * The `oauth` and `state` parameters of a Location.
     *
     * @return array<string, string>
     */
    protected static function query(string $location): array
    {
        parse_str((string) wp_parse_url($location, PHP_URL_QUERY), $query);

        return array_map('strval', $query);
    }
}
