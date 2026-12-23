<?php

declare(strict_types=1);

namespace FluxImporter\Security;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Sources\Provider\ProviderError;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST flux-importer/v1/oauth/complete` (connectors.md §10.3 step 3, WordPress), with the REST nonce and
 * `manage_options`: `{state, tabSecret}` in, `{result}` out, `result` one of §10.8's names. The Sources tab posts it
 * only for a state it finds in its own `sessionStorage`, so a link someone else sends completes nothing.
 *
 * In order: the record (missing or expired: `expired`); the user who started (`other_user`, the record left to
 * expire); the tab secret, compared in constant time (`expired`, the record deleted); the protocol and the licence
 * gate; then the credential's lock, tried every 500 ms for up to 30 s (`error`, the record left to expire). Holding
 * the lock, it claims the record with a `DELETE`, so only one request goes on; checks the credential still has the
 * identity it had at start (`expired`); exchanges the code and writes the tokens under the lock, so a refresh of the
 * old tokens can't overwrite them.
 */
final class OAuthComplete extends BaseEndpoint
{
    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): float|null $now The clock, in seconds. The lock's wait uses the token store's clock.
     */
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly OAuthTokenStore $tokens,
        private readonly OAuthStates $states,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function register(): void
    {
        $this->registerRoute('oauth/complete', ['methods' => 'POST', 'callback' => [$this, 'route']]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function route(WP_REST_Request $request): WP_REST_Response
    {
        $body = $request->get_json_params();
        $state = is_array($body) && is_string($body['state'] ?? null) ? $body['state'] : '';
        $tabSecret = is_array($body) && is_string($body['tabSecret'] ?? null) ? $body['tabSecret'] : '';

        return new WP_REST_Response($this->complete($state, $tabSecret, get_current_user_id()));
    }

    /**
     * Completes the sign-in of `$state` for `$userId`.
     *
     * @return array{result: string, code?: string, message?: string}
     */
    public function complete(string $state, string $tabSecret, int $userId): array
    {
        $read = $this->states->read($state);
        if (null === $read) {
            return ['result' => 'expired'];
        }
        $record = $read['record'];
        if ($this->states->expired($record) || ! is_string($record['code'] ?? null)) {
            $this->states->delete($state);
            return ['result' => 'expired'];
        }
        if ((int) ($record['userId'] ?? 0) !== $userId) {
            return ['result' => 'other_user'];
        }
        if (! hash_equals((string) ($record['tabSecretHash'] ?? ''), hash('sha256', $tabSecret))) {
            $this->states->delete($state);
            return ['result' => 'expired'];
        }
        $protocol = OAuthProtocols::get();
        if (null === $protocol) {
            $this->states->delete($state);
            return ['result' => 'pro_required'];
        }
        try {
            $protocol->requireLicence();
        } catch (ProviderError $e) {
            return self::failed($e);
        } catch (Throwable) {
            return [
                'result'  => 'error',
                'code'    => 'LICENCE_UNREACHABLE',
                'message' => 'The licence could not be checked',
            ];
        }
        $name = (string) ($record['credential'] ?? '');
        try {
            return $this->tokens->withLock(
                $name,
                fn (float $deadline): array => $this->claimed($protocol, $state, $record, $userId, $deadline),
            );
        } catch (CredentialError $e) {
            return ['result' => 'error', 'code' => $e->errorCode, 'message' => $e->getMessage()];
        }
    }

    /**
     * Under the credential's lock: claims the record, exchanges the code and writes the tokens.
     *
     * @param  array<string, mixed> $record
     * @return array{result: string, code?: string, message?: string}
     */
    private function claimed(OAuthProtocol $protocol, string $state, array $record, int $userId, float $deadline): array
    {
        // The code's 120 s window is checked again: the lock wait may have taken up to 30 s of it.
        if (! $this->states->claim($state) || $this->states->expired($record)) {
            return ['result' => 'expired'];
        }
        $name = (string) $record['credential'];
        try {
            $credential = $this->credentials->oauth($name);
        } catch (CredentialError) {
            $credential = null;
        }
        $identity = (string) ($record['identity'] ?? '');
        $now = null === $credential ? null : CredentialStore::identity($credential['kind'], $credential['fields']);
        if (null === $credential || $now !== $identity) {
            // Edited or deleted since start (connectors.md §10.8).
            return ['result' => 'expired'];
        }
        $fields = $credential['fields'];
        try {
            $answer = $protocol->exchange(
                ['kind' => $credential['kind']] + $fields,
                $credential['clientSecret'],
                (string) $record['code'],
                (string) ($record['verifier'] ?? ''),
                (string) ($record['redirectUri'] ?? ''),
            );
        } catch (OAuthInvalidGrant) {
            return ['result' => 'invalid_grant'];
        } catch (ProviderError $e) {
            return self::failed($e);
        } catch (Throwable) {
            return ['result' => 'error', 'code' => 'AUTH_FAILED', 'message' => 'The sign-in could not be completed'];
        }
        $tokens = OAuthTokenSource::fromAnswer($answer, null, OAuthTokenSource::requestedScope($fields, $protocol));
        if ('' === $tokens['accessToken']) {
            $message = 'The provider didn\'t answer with an OAuth token';
            return ['result' => 'error', 'code' => 'AUTH_FAILED', 'message' => $message];
        }
        $tokens['connectedAt'] = (int) ($this->now)();
        $tokens['connectedBy'] = $userId;
        try {
            $written = $this->tokens->write($name, $tokens, $identity, $deadline);
        } catch (ProviderError $e) {
            return self::failed($e);
        }

        return ['result' => 'written' === $written ? 'connected' : 'expired'];
    }

    /**
     * @return array{result: string, code: string, message: string}
     */
    private static function failed(ProviderError $e): array
    {
        return ['result' => 'error', 'code' => $e->errorCode, 'message' => $e->getMessage()];
    }
}
