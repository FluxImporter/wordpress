<?php

declare(strict_types=1);

namespace FluxImporter\Security;

/**
 * Where Flux Importer Pro registers its `OAuthProtocol` (design appendix §10.1). None registered: the free plugin
 * keeps OAuth credentials and refuses to use them with `PRO_REQUIRED` (connectors.md §10.2).
 */
final class OAuthProtocols
{
    private static ?OAuthProtocol $protocol = null;

    public static function register(OAuthProtocol $protocol): void
    {
        self::$protocol = $protocol;
    }

    public static function get(): ?OAuthProtocol
    {
        return self::$protocol;
    }

    /**
     * Forgets the registered protocol (tests, and a Pro that is switched off mid-request).
     */
    public static function clear(): void
    {
        self::$protocol = null;
    }
}
