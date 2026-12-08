<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * How a fetch step ended: `more` (call again with this cursor), `unchanged` (the previous staged file stays) or
 * `changed` (the part file is complete; the runner checks its size and hash and moves it into the staged store).
 *
 * `pin` (`withPin()`): values to keep in the source's config, such as an SFTP host key from the first successful key
 * exchange (EmDash `ProviderFetchResult.pin`). `FetchRunner` adds only the keys the config lacks, re-parsed with the
 * provider's `parseConfig`, and lists them in the row's `pinnedKeys`.
 */
final class FetchStepResult
{
    public const MORE = 'more';

    public const UNCHANGED = 'unchanged';

    public const CHANGED = 'changed';

    /**
     * @param array<string, mixed>|null  $cursor
     * @param array<string, string>|null $pin
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?array $cursor,
        public readonly ?LastFetch $fetch,
        public readonly ?array $pin = null
    ) {
    }

    /**
     * This result with `$pin`: config values for the runner to keep (see the class).
     *
     * @param array<string, string> $pin
     */
    public function withPin(array $pin): self
    {
        return new self($this->kind, $this->cursor, $this->fetch, $pin);
    }

    /**
     * @param array<string, mixed> $cursor
     */
    public static function more(array $cursor): self
    {
        return new self(self::MORE, $cursor, null);
    }

    public static function unchanged(LastFetch $fetch): self
    {
        return new self(self::UNCHANGED, null, $fetch);
    }

    public static function changed(LastFetch $fetch): self
    {
        return new self(self::CHANGED, null, $fetch);
    }
}
