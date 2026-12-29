<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use FluxImporter\Template\ValueConverters;

/**
 * An attachment object (template-format.md §12.2; EmDash's `attachmentOf`, `engine/media.ts`): what the API
 * connectors write for a file, with a string `url` and a string `id` of 1 to 200 characters. `filename`, `type` and
 * `size` are read only when they have their type; other keys are ignored. The media map knows it by its `id`, so a
 * changed `url` (Airtable's expire and change on every fetch) still finds the attachment stored before.
 *
 * Wave 3 adds two optional keys for links that expire (Notion's last an hour): `expiresAt`, an ISO 8601 time with `Z`
 * or an offset (any other value is ignored, as if absent), and `refresh`, an opaque reference of 1 to 500 characters
 * that the source's provider turns into a fresh URL (`AttachmentRefresher`); a `refresh` that isn't one makes the
 * value no attachment, as a bad `id` does.
 *
 * Wave 7 adds `auth` (template-format.md §12.3): the string `"source"` says the file's URL needs the source's
 * credentials, which the job's source provider supplies as an `Authorization` header (`DownloadAuthoriser`). Any other
 * value, or another type, is ignored as if absent. It doesn't change the media key.
 */
final class Attachment
{
    public const MAX_ID_LENGTH = 200;

    /** The media map key's prefix for an attachment (`MediaUrl::KEY_PREFIX` is a URL's), so the two never collide. */
    public const KEY_PREFIX = 'a';

    public const MAX_REFRESH_LENGTH = 500;

    /** The one `auth` value that counts: the URL needs the source's credentials. */
    public const AUTH_SOURCE = 'source';

    /** An ISO 8601 date and time with `Z` or an offset (`2026-12-01T13:00:00.000Z`). */
    private const ISO_TIME = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/D';

    private function __construct(
        public readonly string $id,
        public readonly string $url,
        public readonly ?string $filename,
        public readonly ?string $type,
        public readonly int|float|null $size,
        public readonly ?string $expiresAt = null,
        public readonly ?string $refresh = null,
        public readonly ?string $auth = null
    ) {
    }

    /**
     * The attachment a value (in `JsonValue::decode` form) is, or null when it isn't one.
     */
    public static function of(mixed $raw): ?self
    {
        if (! is_array($raw) || array_is_list($raw)) {
            return null;
        }
        $id = $raw['id'] ?? null;
        $url = $raw['url'] ?? null;
        if (! is_string($id) || ! is_string($url)) {
            return null;
        }
        $length = mb_strlen($id, 'UTF-8');
        if ($length < 1 || $length > self::MAX_ID_LENGTH) {
            return null;
        }
        $refresh = $raw['refresh'] ?? null;
        if (null !== $refresh && ! self::isRef($refresh)) {
            return null;
        }
        $expiresAt = $raw['expiresAt'] ?? null;
        $filename = $raw['filename'] ?? null;
        // Trimmed as EmDash's `filename?.trim()` trims it: JavaScript's whitespace, not PHP's.
        $filename = is_string($filename) ? ValueConverters::jsTrim($filename) : '';
        $filename = '' === $filename ? null : $filename;
        $type = $raw['type'] ?? null;
        $size = $raw['size'] ?? null;

        return new self(
            $id,
            $url,
            $filename,
            is_string($type) ? $type : null,
            is_int($size) || is_float($size) ? $size : null,
            is_string($expiresAt) && null !== self::expiry($expiresAt) ? $expiresAt : null,
            $refresh,
            self::AUTH_SOURCE === ($raw['auth'] ?? null) ? self::AUTH_SOURCE : null,
        );
    }

    /**
     * Whether a value is a `refresh` reference: text of 1 to 500 characters (code points, as an `id`'s are counted).
     *
     * @phpstan-assert-if-true string $value
     */
    public static function isRef(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $length = mb_strlen($value, 'UTF-8');

        return $length >= 1 && $length <= self::MAX_REFRESH_LENGTH;
    }

    /**
     * The Unix time an `expiresAt` names, or null when it isn't an ISO 8601 date and time with `Z` or an offset.
     */
    public static function expiry(string $text): ?float
    {
        if (1 !== preg_match(self::ISO_TIME, $text, $m)) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute] = $m;
        $second = '' === $m[6] ? '00' : $m[6];
        $valid = checkdate((int) $month, (int) $day, (int) $year)
            && (int) $hour <= 23 && (int) $minute <= 59 && (int) $second <= 59;
        if (! $valid) {
            return null;
        }
        $zone = 'Z' === $m[8] ? '+00:00' : substr($m[8], 0, 3) . ':' . substr($m[8], -2);
        $time = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:sP',
            sprintf('%s-%s-%s %s:%s:%s%s', $year, $month, $day, $hour, $minute, $second, $zone),
        );
        if (false === $time) {
            return null;
        }

        return $time->getTimestamp() + ('' === $m[7] ? 0.0 : (float) ('0' . $m[7]));
    }

    /**
     * The media map key: `a` and the SHA-256 of the id in hex. WordPress keeps it in the attachment's meta
     * `MediaImporter::META_MEDIA_KEY`.
     */
    public function key(): string
    {
        return self::keyOf($this->id);
    }

    /**
     * The media map key of an attachment id (an `<img data-flux-attachment-id>`'s too).
     */
    public static function keyOf(string $id): string
    {
        return self::KEY_PREFIX . hash('sha256', $id);
    }
}
