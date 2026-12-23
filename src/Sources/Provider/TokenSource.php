<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * An OAuth credential's access token, for a provider or the URL source (connectors.md §2.8, §10.5). The core owns
 * storage, refresh and the lock; whoever holds a token source only sends what it answers. `kind()` and `profile()`
 * say which credential it is, so a connector can refuse one made for another provider before asking for a token.
 */
interface TokenSource
{
    /**
     * The credential's kind: `oauth2-client` or `oauth2-code`.
     *
     * @throws ProviderError CREDENTIAL_MISSING when the credential is gone.
     */
    public function kind(): string;

    /**
     * The credential's profile: `generic`, `google` or `shopify`.
     *
     * @throws ProviderError CREDENTIAL_MISSING when the credential is gone.
     */
    public function profile(): string;

    /**
     * The access token to send: the stored one while it is more than 60 s from expiry, else a refreshed one.
     *
     * @throws ProviderError PRO_REQUIRED, the licence gate's `LICENCE_*`, AUTH_FAILED, CONNECT_FAILED; or, while
     *                       another request refreshes the credential, CONNECT_FAILED with `retryAt` set (a waiter
     *                       yields instead of sleeping).
     */
    public function get(): string;

    /**
     * After a `401`: a new token, refreshed even though the stored one hasn't expired (unless another request
     * replaced it meanwhile). Called once per request; a second `401` is AUTH_FAILED.
     *
     * @throws ProviderError As get() does.
     */
    public function invalidate(): string;
}
