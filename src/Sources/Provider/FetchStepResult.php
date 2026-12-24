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
 *
 * `warnings` (`withWarnings()`, connectors.md D49; EmDash `ProviderFetchResult.warnings`): what the run should tell the
 * admin, such as an answered API version that differs or a list cut short, each a plain sentence with quoted text
 * through `quoteSafely`. A step of any kind may give them, `more` included: `FetchRunner` gathers every step's, keeps
 * at most 20 of them, each cut to 500 characters, on the fetch's `LastFetch::$warnings` (never in its `state`), and
 * every job that reads that fetch's file carries them. They never change whether the fetch is unchanged. Give each
 * warning once, in the step it arises (or all on the final step): the steps' lists are joined, not merged, so a step
 * that repeats the warnings so far doubles them.
 */
final class FetchStepResult
{
    public const MORE = 'more';

    public const UNCHANGED = 'unchanged';

    public const CHANGED = 'changed';

    /**
     * @param array<string, mixed>|null  $cursor
     * @param array<string, string>|null $pin
     * @param list<string>               $warnings
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?array $cursor,
        public readonly ?LastFetch $fetch,
        public readonly ?array $pin = null,
        public readonly array $warnings = []
    ) {
    }

    /**
     * This result with `$pin`: config values for the runner to keep (see the class).
     *
     * @param array<string, string> $pin
     */
    public function withPin(array $pin): self
    {
        return new self($this->kind, $this->cursor, $this->fetch, $pin, $this->warnings);
    }

    /**
     * This result with `$warnings`: what the run should tell the admin (see the class).
     *
     * @param list<string> $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return new self($this->kind, $this->cursor, $this->fetch, $this->pin, array_values($warnings));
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
