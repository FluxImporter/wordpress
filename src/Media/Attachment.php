<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use FluxImporter\Template\ValueConverters;

/**
 * An attachment object (template-format.md §12.2; EmDash's `attachmentOf`, `engine/media.ts`): what the API
 * connectors write for a file, with a string `url` and a string `id` of 1 to 200 characters. `filename`, `type` and
 * `size` are read only when they have their type; other keys are ignored. The media map knows it by its `id`, so a
 * changed `url` (Airtable's expire and change on every fetch) still finds the attachment stored before.
 */
final class Attachment
{
    public const MAX_ID_LENGTH = 200;

    /** The media map key's prefix for an attachment (`MediaUrl::KEY_PREFIX` is a URL's), so the two never collide. */
    public const KEY_PREFIX = 'a';

    private function __construct(
        public readonly string $id,
        public readonly string $url,
        public readonly ?string $filename,
        public readonly ?string $type,
        public readonly int|float|null $size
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
        );
    }

    /**
     * The media map key: `a` and the SHA-256 of the id in hex. WordPress keeps it in the attachment's meta
     * `MediaImporter::META_MEDIA_KEY`.
     */
    public function key(): string
    {
        return self::KEY_PREFIX . hash('sha256', $this->id);
    }
}
