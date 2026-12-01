<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * A source kind (EmDash `SourceProvider`, `sources/provider.ts:66-90`), fetched in steps (spec U22). The URL source is
 * the built-in kind `url`; Pro adds others through the filter `flux_importer/source_providers`.
 */
interface SourceProviderInterface
{
    /**
     * Stored on the source row: 1-64 characters from a-z, 0-9 and -.
     */
    public function kind(): string;

    /**
     * Validates and normalises a source's config. The result keeps `credentials`, mapping each secret's name to a
     * stored credential's name; the core checks the map and that each credential exists. A secret's value is never
     * in the config.
     *
     * @param  array<string, mixed> $config
     * @return array<string, mixed>
     * @throws ProviderError With `BAD_CONFIG` (400).
     */
    public function parseConfig(array $config): array;

    /**
     * Runs one step of a fetch, within `$in->limits->stepBudget()`, writing to `$in->partPath`. Any error but a
     * `ProviderError` is `PROVIDER_FAILED`, its message not kept.
     *
     * @throws ProviderError When the fetch fails.
     */
    public function fetchStep(FetchStepInput $in): FetchStepResult;
}
