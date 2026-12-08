<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

/**
 * The one auth and version scheme of every Anthropic call: Test connection, Detect with AI and mapping suggestions
 * (Ruling 63). The key goes in `x-api-key`, the documented raw-HTTP form, which gateways that read only `X-Api-Key`
 * accept too; EmDash's SDK sends it as `Authorization: Bearer` instead, which api.anthropic.com also accepts. Nothing
 * else sends the key anywhere.
 */
final class AnthropicAuth
{
    /** The API version every call asks for; on it, sampling parameters (`temperature`, `top_p`, `top_k`) are a 400. */
    public const VERSION = '2026-10-21';

    /**
     * The headers that authenticate a call and name its API version.
     *
     * @return array{x-api-key: string, anthropic-version: string}
     */
    public static function headers(string $key): array
    {
        return ['x-api-key' => $key, 'anthropic-version' => self::VERSION];
    }
}
