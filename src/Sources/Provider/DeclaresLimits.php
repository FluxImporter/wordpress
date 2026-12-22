<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * A provider whose fetches need more than the usual 120 s in all (connectors.md §6 and D17; EmDash
 * `SourceProvider.totalMs`). Notion paces itself at about 3 requests a second, so it declares 240 s.
 *
 * `FetchRunner` uses it as the fetch's `FetchLimits::totalSeconds`, summed over its steps as always. Per-request
 * limits don't change. A provider that declares less than 120 s or more than 270 s is refused when it registers
 * (`ProviderRegistry`): 270 s stays under Node's default `server.requestTimeout` of 300 s on EmDash, and both
 * platforms keep the same rule.
 */
interface DeclaresLimits
{
    public const MIN_TOTAL_SECONDS = 120;

    public const MAX_TOTAL_SECONDS = 270;

    /**
     * The fetch's total, in seconds: 120 to 270.
     */
    public function totalSeconds(): int;
}
