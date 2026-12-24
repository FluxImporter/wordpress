<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

use Closure;

/**
 * What a provider's `fetchStep()` gets (EmDash `ProviderFetchInput`, `sources/provider.ts:121-141`, in steps).
 *
 * - `sourceId`: the source's UUID, so a provider knows which source it reads; null on an input built without one.
 * - `config`: the source's config as `parseConfig` returned it. The URL source's is `{url, credentialHeader?}`.
 * - `secrets`: each credential `config.credentials` names, by its secret's name (the URL source: `credential`).
 * - `previous`: the last successful fetch while its staged file exists; never with `force`.
 * - `cursor`: what this provider returned with `more` from the previous step; null on the first step, which is the
 *   only one that may send conditional requests. A provider keeps its own state here between steps (a resume offset's
 *   validators, or a paged fetch's next page).
 * - `partPath`: the file this fetch writes to. It holds what earlier steps wrote; a provider appends to it, or empties
 *   it to start again. Only the runner moves it into the staged store, and only once the provider says it is complete.
 * - `now`: the clock, in seconds.
 * - `previousFile()`: the absolute path of `previous`'s staged file, or null (connectors.md §4.2). Providers only read
 *   it: Notion reuses the content of unchanged pages from it.
 * - `tokens()`: a token source for each credential that is an OAuth credential (connectors.md §10.5), by the same
 *   secret name `secrets` would use (the URL source: `credential`). Such a credential has no entry in `secrets`.
 * - `file($field)`: the absolute path of the upload a `file` field names (connectors.md §2.8, §4.2), which can be
 *   asked for more than once. Providers only read it.
 */
final class FetchStepInput
{
    /**
     * @param array<string, mixed>       $config
     * @param array<string, string>      $secrets
     * @param array<string, mixed>|null  $cursor
     * @param Closure(): float           $now
     * @param string|null                $previousPath `previous`'s staged file, when it has one.
     * @param array<string, TokenSource> $tokens       The OAuth credentials' token sources.
     * @param FileFields|null            $files        The file fields' uploads; the site's by default.
     * @param string|null                $sourceId     The source's UUID.
     */
    public function __construct(
        public readonly array $config,
        public readonly array $secrets,
        public readonly ?LastFetch $previous,
        public readonly bool $force,
        public readonly ?array $cursor,
        public readonly string $partPath,
        public readonly FetchLimits $limits,
        public readonly Closure $now,
        private readonly ?string $previousPath = null,
        private readonly array $tokens = [],
        private readonly ?FileFields $files = null,
        public readonly ?string $sourceId = null
    ) {
    }

    /**
     * @return array<string, TokenSource>
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * The absolute path of `previous->stagedId`'s staged file, read-only; null without `previous` (so always with
     * `force`) or when the file is gone.
     */
    public function previousFile(): ?string
    {
        if (null === $this->previous || null === $this->previousPath) {
            return null;
        }
        clearstatcache(true, $this->previousPath);

        return is_file($this->previousPath) ? $this->previousPath : null;
    }

    /**
     * The absolute path of the upload the `file` field `$field` names in the config, in the plugin's protected uploads
     * folder, read-only. It is checked each time it is asked for, never before: a provider that doesn't need the field
     * (the `wordpress` source in `rest` mode) never asks.
     *
     * @throws ProviderError BAD_CONFIG ("Upload the file again") for a field with no upload, or an upload that is gone
     *                       or doesn't match its record.
     */
    public function file(string $field): string
    {
        return ($this->files ?? FileFields::forSite())->resolve($this->config[$field] ?? null);
    }

    public function now(): float
    {
        return (float) ($this->now)();
    }
}
