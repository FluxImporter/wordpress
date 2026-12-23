<?php

declare(strict_types=1);

namespace FluxImporter\Security;

use RuntimeException;

/**
 * What `OAuthProtocol::refresh()` and `exchange()` throw when the token endpoint answers `invalid_grant`
 * (connectors.md §10.7): on refresh the core sets `needsReconnect`, on code exchange completion answers
 * `invalid_grant`. It carries no provider text.
 */
final class OAuthInvalidGrant extends RuntimeException
{
}
