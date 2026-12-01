<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * How a fetch step ended: `more` (call again with this cursor), `unchanged` (the previous staged file stays) or
 * `changed` (the part file is complete; the runner checks its size and hash and moves it into the staged store).
 */
final class FetchStepResult
{
    public const MORE = 'more';

    public const UNCHANGED = 'unchanged';

    public const CHANGED = 'changed';

    /**
     * @param array<string, mixed>|null $cursor
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?array $cursor,
        public readonly ?LastFetch $fetch
    ) {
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
