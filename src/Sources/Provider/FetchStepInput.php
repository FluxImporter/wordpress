<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

use Closure;

/**
 * What a provider's `fetchStep()` gets (EmDash `ProviderFetchInput`, `sources/provider.ts:121-141`, in steps).
 *
 * - `config`: the source's config as `parseConfig` returned it. The URL source's is `{url, credentialHeader?}`.
 * - `secrets`: each credential `config.credentials` names, by its secret's name (the URL source: `credential`).
 * - `previous`: the last successful fetch while its staged file exists; never with `force`.
 * - `cursor`: what this provider returned with `more` from the previous step; null on the first step, which is the
 *   only one that may send conditional requests. A provider keeps its own state here between steps (a resume offset's
 *   validators, or a paged fetch's next page).
 * - `partPath`: the file this fetch writes to. It holds what earlier steps wrote; a provider appends to it, or empties
 *   it to start again. Only the runner moves it into the staged store, and only once the provider says it is complete.
 * - `now`: the clock, in seconds.
 */
final class FetchStepInput
{
    /**
     * @param array<string, mixed>      $config
     * @param array<string, string>     $secrets
     * @param array<string, mixed>|null $cursor
     * @param Closure(): float          $now
     */
    public function __construct(
        public readonly array $config,
        public readonly array $secrets,
        public readonly ?LastFetch $previous,
        public readonly bool $force,
        public readonly ?array $cursor,
        public readonly string $partPath,
        public readonly FetchLimits $limits,
        public readonly Closure $now
    ) {
    }

    public function now(): float
    {
        return (float) ($this->now)();
    }
}
