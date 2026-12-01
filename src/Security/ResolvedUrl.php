<?php

declare(strict_types=1);

namespace FluxImporter\Security;

/**
 * A URL the guard checked, with the address it checked: the request goes to `ip` and nowhere else (spec U10).
 */
final class ResolvedUrl
{
    public function __construct(
        public readonly string $url,
        public readonly string $host,
        public readonly string $ip,
        public readonly int $port,
        public readonly string $scheme
    ) {
    }

    /**
     * The `CURLOPT_RESOLVE` entry that pins the address: `host:port:ip`, an IPv6 address in brackets.
     */
    public function curlResolve(): string
    {
        $ip = str_contains($this->ip, ':') ? '[' . $this->ip . ']' : $this->ip;

        return sprintf('%s:%d:%s', $this->host, $this->port, $ip);
    }

    /**
     * Scheme, host and port: a redirect elsewhere drops the credential header (`net.ts:298-300`).
     */
    public function origin(): string
    {
        return sprintf('%s://%s:%d', $this->scheme, $this->host, $this->port);
    }
}
