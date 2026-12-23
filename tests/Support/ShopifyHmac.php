<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * Shopify's callback `hmac` by connectors.md §10.9's rule, for the fake protocol: the free plugin leaves the check to
 * Flux Importer Pro, and the replay of the callback cases needs one that agrees with `shopify-callback-hmac.json`.
 */
final class ShopifyHmac
{
    public static function verify(string $rawQuery, string $secret): bool
    {
        $pieces = array_values(array_filter(explode('&', explode('#', $rawQuery, 2)[0]), static fn (string $p): bool => '' !== $p));
        $hmacs = [];
        $kept = [];
        foreach ($pieces as $i => $piece) {
            $name = explode('=', $piece, 2)[0];
            if ('hmac' === $name) {
                $hmacs[] = substr($piece, 5);
                continue;
            }
            if ('signature' === $name) {
                continue;
            }
            $kept[] = [$name, $i, $piece];
        }
        if (1 !== count($hmacs) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $hmacs[0])) {
            return false;
        }
        usort($kept, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: $a[1] <=> $b[1]);
        $message = implode('&', array_map(static fn (array $k): string => $k[2], $kept));

        return hash_equals(hash_hmac('sha256', $message, $secret), $hmacs[0]);
    }
}
