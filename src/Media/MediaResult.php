<?php

declare(strict_types=1);

namespace FluxImporter\Media;

/**
 * What a media URL became (parity slice 9; the interface Task 13's block layouts use): the attachment and its URL, or
 * why there is none (`warning`, EmDash's media error codes). Both null with no warning is a lookup's miss: the URL
 * map has no attachment for it yet. `notice` is something to tell about an attachment that is used all the same
 * (`media_sizes_skipped`).
 */
final class MediaResult
{
    /**
     * @param array{code: string, message: string}|null $warning
     * @param array{code: string, message: string}|null $notice
     */
    public function __construct(
        public readonly ?int $attachmentId,
        public readonly ?string $url,
        public readonly ?array $warning,
        public readonly ?array $notice = null
    ) {
    }

    public static function failed(string $code, string $message): self
    {
        return new self(null, null, ['code' => $code, 'message' => $message]);
    }

    public static function miss(): self
    {
        return new self(null, null, null);
    }

    public function ok(): bool
    {
        return null !== $this->attachmentId;
    }
}
