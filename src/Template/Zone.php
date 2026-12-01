<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * A timezone as Luxon reads a zone name: an IANA name in any case (`Europe/paris`), `UTC` or `GMT`, a fixed offset
 * (`UTC+3`, `UTC-04:30`, `+03:00`), and `local` or `system`, which are UTC, the zone a Worker runs in. Offsets are in
 * minutes east of UTC, for an instant in milliseconds.
 */
final class Zone
{
    /** @var array<string, string>|null Lower-cased IANA name => canonical name. */
    private static ?array $names = null;

    private function __construct(
        public readonly string $name,
        private readonly ?DateTimeZone $tz,
        private readonly int $fixed
    ) {
    }

    public static function utc(): self
    {
        return new self('UTC', null, 0);
    }

    /** The zone `$name` names, or null when Luxon would find it invalid. */
    public static function named(string $name): ?self
    {
        $lower = strtolower($name);
        if (in_array($lower, ['utc', 'gmt', 'local', 'system', 'default'], true)) {
            return self::utc();
        }
        if (1 === preg_match('/^utc([+-])([0-9]{1,2})(?::([0-9]{2}))?$/D', $lower, $m)) {
            return self::fixed('-' === $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : 0);
        }
        if (1 === preg_match('/^([+-])([0-9]{2}):?([0-9]{2})$/D', $name, $m)) {
            return self::fixed('-' === $m[1], (int) $m[2], (int) $m[3]);
        }
        $canonical = self::names()[$lower] ?? null;
        if (null === $canonical) {
            return null;
        }
        try {
            return new self($canonical, new DateTimeZone($canonical), 0);
        } catch (Throwable) {
            return null;
        }
    }

    /** A fixed offset, west of UTC when `$negative`: the sign is the text's, so `-00:30` is west of UTC. */
    public static function fixed(bool $negative, int $hours, int $minutes): self
    {
        $total = ($negative ? -1 : 1) * ($hours * 60 + $minutes);
        if (0 === $total) {
            return self::utc();
        }

        return new self('UTC' . self::formatOffset($total, 'narrow'), null, $total);
    }

    /** A fixed offset, as an `Z` token or ISO offset gives one. */
    public static function ofMinutes(int $minutes): self
    {
        return 0 === $minutes ? self::utc() : new self('UTC' . self::formatOffset($minutes, 'narrow'), null, $minutes);
    }

    /** Luxon's `isUniversal`: the offset never changes. */
    public function isUniversal(): bool
    {
        return null === $this->tz;
    }

    public function offset(int $ms): int
    {
        if (null === $this->tz) {
            return $this->fixed;
        }
        $seconds = intdiv($ms - (($ms % 1000 + 1000) % 1000), 1000);

        return intdiv($this->tz->getOffset(new DateTimeImmutable('@' . $seconds)), 60);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->fixed === $other->fixed;
    }

    /**
     * Luxon's offset text: `narrow` (`+5`, `+5:30`), `short` (`+05:00`) or `techie` (`+0500`).
     */
    public static function formatOffset(int $minutes, string $style): string
    {
        $sign = $minutes < 0 ? '-' : '+';
        $hours = intdiv(abs($minutes), 60);
        $rest = abs($minutes) % 60;

        return match ($style) {
            'narrow' => $sign . $hours . ($rest > 0 ? ':' . sprintf('%02d', $rest) : ''),
            'short'  => sprintf('%s%02d:%02d', $sign, $hours, $rest),
            default  => sprintf('%s%02d%02d', $sign, $hours, $rest),
        };
    }

    /**
     * @return array<string, string>
     */
    private static function names(): array
    {
        if (null === self::$names) {
            self::$names = [];
            foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $id) {
                self::$names[strtolower($id)] = $id;
            }
        }

        return self::$names;
    }
}
