<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * What a successful fetch saves on the source (EmDash `LastFetch`, `sources/fetcher.ts:37-57`). `stagedId` names the
 * staged file (EmDash's `uploadId`); `records` is how many records a job read from it; `state` is a provider's
 * change-detection state, a flat object of strings and finite numbers that no route shows.
 *
 * A URL source's fetch also has `pages`, the page requests it made (1 without the template's `source.paging`), and,
 * when it paged, `paged`: the `Paging::key` of the format, records path and paging it was fetched with (WordPress
 * Task 28), so a job can tell a whole feed from page 1. `contentType` is the media type the server named
 * (`application/jsonl`, lower-case, without parameters), so the wizard can propose a format for an address without a
 * file extension, such as Flux Relay's (`connectors.md` §8.4); the template's `source.format` still decides.
 *
 * `warnings` are a source provider's fetch warnings (`connectors.md` D49; EmDash `LastFetch.warnings`): at most
 * `MAX_WARNINGS`, each at most `MAX_WARNING_CHARS` characters, in the provider's order, which every job that reads this
 * fetch's file carries. Null when the fetch gave none; a provider never sees them in its previous fetch.
 */
final class LastFetch
{
    /** The most warnings a fetch keeps (connectors.md D49). */
    public const MAX_WARNINGS = 20;

    /** The longest warning a fetch keeps, in characters (connectors.md D49). */
    public const MAX_WARNING_CHARS = 500;

    /**
     * @param array<string, string|int|float>|null $state
     * @param list<string>|null                    $warnings
     */
    public function __construct(
        public readonly string $at,
        public readonly int $status,
        public readonly ?string $etag,
        public readonly ?string $lastModified,
        public readonly string $sha256,
        public readonly int $bytes,
        public readonly string $stagedId,
        public readonly ?int $records = null,
        public readonly ?array $state = null,
        public readonly ?int $pages = null,
        public readonly ?string $paged = null,
        public readonly ?string $contentType = null,
        public readonly ?array $warnings = null
    ) {
    }

    /**
     * A provider's warnings as a fetch keeps them (connectors.md D49): the non-blank text entries, the first
     * `MAX_WARNINGS`, each cut to `MAX_WARNING_CHARS` characters; null when none is left.
     *
     * @return list<string>|null
     */
    public static function warningsOf(mixed $warnings): ?array
    {
        if (! is_array($warnings)) {
            return null;
        }
        $kept = [];
        foreach ($warnings as $warning) {
            if (count($kept) >= self::MAX_WARNINGS) {
                break;
            }
            if (is_string($warning) && '' !== trim($warning)) {
                $kept[] = mb_substr($warning, 0, self::MAX_WARNING_CHARS, 'UTF-8');
            }
        }

        return [] === $kept ? null : $kept;
    }

    /**
     * An ISO 8601 time in UTC with milliseconds, as JavaScript's `toISOString()` writes it.
     */
    public static function iso(float $seconds): string
    {
        $whole = (int) floor($seconds);

        return gmdate('Y-m-d\TH:i:s', $whole) . sprintf('.%03dZ', (int) floor(($seconds - $whole) * 1000));
    }

    /**
     * This fetch with other values for some fields (named as the constructor's parameters).
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        $values = array_merge($this->fields(), $changes);

        return new self(
            (string) $values['at'],
            (int) $values['status'],
            null === $values['etag'] ? null : (string) $values['etag'],
            null === $values['lastModified'] ? null : (string) $values['lastModified'],
            (string) $values['sha256'],
            (int) $values['bytes'],
            (string) $values['stagedId'],
            null === $values['records'] ? null : (int) $values['records'],
            is_array($values['state']) ? $values['state'] : null,
            null === $values['pages'] ? null : (int) $values['pages'],
            null === $values['paged'] ? null : (string) $values['paged'],
            null === $values['contentType'] ? null : (string) $values['contentType'],
            self::warningsOf($values['warnings']),
        );
    }

    /**
     * The stored form, without the fields that are not set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter($this->fields(), static fn (mixed $v): bool => null !== $v);
    }

    /**
     * Reads the stored form; null for anything that isn't one.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }
        $types = ['at' => 'is_string', 'status' => 'is_int', 'sha256' => 'is_string', 'bytes' => 'is_int'];
        foreach ($types as $k => $is) {
            if (! $is($data[$k] ?? null)) {
                return null;
            }
        }
        if (! is_string($data['stagedId'] ?? null)) {
            return null;
        }
        $optional = static fn (string $k): ?string => is_string($data[$k] ?? null) ? $data[$k] : null;
        $state = $data['state'] ?? null;

        return new self(
            $data['at'],
            $data['status'],
            $optional('etag'),
            $optional('lastModified'),
            $data['sha256'],
            $data['bytes'],
            $data['stagedId'],
            is_int($data['records'] ?? null) ? $data['records'] : null,
            self::validState($state) && is_array($state) ? $state : null,
            is_int($data['pages'] ?? null) ? $data['pages'] : null,
            $optional('paged'),
            $optional('contentType'),
            self::warningsOf($data['warnings'] ?? null),
        );
    }

    /**
     * Whether `$state` is absent or a flat object of strings and finite numbers (`plugin/sources.ts:557-564`).
     */
    public static function validState(mixed $state): bool
    {
        if (null === $state) {
            return true;
        }
        if (! is_array($state) || (array_is_list($state) && [] !== $state)) {
            return false;
        }
        foreach ($state as $key => $value) {
            $number = (is_int($value) || is_float($value)) && is_finite((float) $value);
            if (! is_string($key) || (! is_string($value) && ! $number)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(): array
    {
        return [
            'at'           => $this->at,
            'status'       => $this->status,
            'etag'         => $this->etag,
            'lastModified' => $this->lastModified,
            'sha256'       => $this->sha256,
            'bytes'        => $this->bytes,
            'stagedId'     => $this->stagedId,
            'records'      => $this->records,
            'state'        => $this->state,
            'pages'        => $this->pages,
            'paged'        => $this->paged,
            'contentType'  => $this->contentType,
            'warnings'     => $this->warnings,
        ];
    }
}
