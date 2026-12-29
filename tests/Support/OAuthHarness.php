<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthTokenSource;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\SecretBox;

/**
 * The OAuth machinery over `OptionsDb`, `FakeClock` and `FakeOAuthProtocol`, registered as Pro would register it.
 * Waiting costs no real time: the token store's sleep moves the clock, and `$slept` records each wait.
 */
final class OAuthHarness
{
    public const KEY = 'test key material, at least 32 characters long';

    public readonly FakeClock $clock;

    public readonly OptionsDb $db;

    public readonly OAuthTokenStore $tokens;

    public readonly CredentialStore $credentials;

    public readonly FakeOAuthProtocol $protocol;

    /** @var list<float> */
    public array $slept = [];

    public function __construct(bool $register = true, ?FakeClock $clock = null, ?FakeOAuthProtocol $protocol = null)
    {
        $this->clock = $clock ?? new FakeClock(1_796_126_400.0);
        $this->db = new OptionsDb();
        $GLOBALS['wpdb'] = $this->db;
        $box = static fn (): SecretBox => SecretBox::fromMaterial(self::KEY);
        $this->tokens = new OAuthTokenStore($this->db, $box, $this->clock->reader(), function (float $seconds): void {
            $this->slept[] = $seconds;
            $this->clock->advance($seconds);
        });
        $this->credentials = new CredentialStore($box, $this->tokens);
        $this->protocol = $protocol ?? new FakeOAuthProtocol();
        OAuthProtocols::clear();
        if ($register) {
            OAuthProtocols::register($this->protocol);
        }
    }

    /**
     * @param float|null $deadline The fetch's deadline, as `OAuthTokenSource` takes it.
     * @param int|null   $requestSeconds     A header call's token request seconds (null for a fetch's).
     * @param int|null   $writeMarginSeconds A header call's write margin (null for a fetch's).
     */
    public function source(
        string $name,
        ?float $deadline = null,
        ?int $requestSeconds = null,
        ?int $writeMarginSeconds = null
    ): OAuthTokenSource {
        return new OAuthTokenSource(
            $name,
            $this->credentials,
            $this->tokens,
            OAuthProtocols::get(),
            $this->clock->reader(),
            $deadline,
            $requestSeconds,
            $writeMarginSeconds,
        );
    }

    /**
     * A generic sign-in credential `$name`.
     */
    public function signIn(string $name = 'api', string $clientId = 'flux-fixture-client'): void
    {
        $this->credentials->setOAuth($name, CredentialStore::OAUTH_CODE, [
            'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
            'tokenUrl'     => 'https://auth.example.com/oauth/token',
            'clientId'     => $clientId,
            'scope'        => 'catalog.read',
        ], 'test-client-secret-not-real');
    }

    /**
     * Stores `$tokens` for `$name` as completion would, holding its lock.
     *
     * @param array<string, mixed> $tokens
     */
    public function connect(string $name, array $tokens): void
    {
        $identity = (string) $this->tokens->identity($name);
        $this->tokens->withLock($name, fn (float $deadline): string => $this->tokens->write($name, $tokens, $identity, $deadline));
    }

    public function cleanup(): void
    {
        OAuthProtocols::clear();
    }
}
