<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Security\TimeLimitedOAuthProtocol;

/**
 * `FakeOAuthProtocol` as a newer Flux Importer Pro's protocol: it also implements `TimeLimitedOAuthProtocol`, whose
 * calls answer as `refresh()` and `clientCredentials()` do and are logged with their time limit
 * (`refreshWithin 15`).
 */
final class FakeTimeLimitedOAuthProtocol extends FakeOAuthProtocol implements TimeLimitedOAuthProtocol
{
    public function refreshWithin(array $credential, ?string $clientSecret, string $refreshToken, int $timeoutSeconds): array
    {
        $this->calls['refreshWithin']++;
        $this->log[] = 'refreshWithin ' . $timeoutSeconds;

        return null === $this->onRefresh
            ? ['accessToken' => 'new-access']
            : ($this->onRefresh)($credential, $clientSecret, $refreshToken);
    }

    public function clientCredentialsWithin(array $credential, string $clientSecret, int $timeoutSeconds): array
    {
        $this->calls['clientCredentialsWithin']++;
        $this->log[] = 'clientCredentialsWithin ' . $timeoutSeconds;

        return null === $this->onClientCredentials
            ? ['accessToken' => 'test-client-access-not-real']
            : ($this->onClientCredentials)($credential, $clientSecret);
    }
}
