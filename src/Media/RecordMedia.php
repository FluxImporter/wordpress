<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;

/**
 * One record's media (EmDash's `lookupRecordMedia`, `obtainRecordMedia` and `portable-text-images.ts`; parity slice 9,
 * spec I12, I14): its `image` and `file` mappings and the images of its `portableText` HTML, looked up without the
 * network, then, in a real run whose plan writes, downloaded. The record is updated as it goes: `media` gets the
 * attachment ids, the HTML points at the stored images, and failures become its errors or warnings.
 *
 * An image in the HTML with an attachment id (`data-flux-attachment-id`, Wave 3) is known by the attachment's media
 * key, as an attachment object is, and its refresh data goes with its download; the HTML is stored without those
 * attributes, whether its images are imported or not (template-format.md §12.2). An attachment's `auth` (Wave 7), or
 * such an image's `data-flux-attachment-auth`, goes with its download too (template-format.md §12.3).
 *
 * @phpstan-type Image array{url: string, alt: ?string, field: string, fail: ?string, key: ?string, ref: ?string,
 *     expiresAt: ?string, auth: ?string}
 */
final class RecordMedia
{
    /** A record keeps at most this many distinct images in its HTML (EmDash's `MAX_PORTABLE_TEXT_IMAGES`). */
    public const MAX_IMAGES = 50;

    /**
     * @var array<string, array{kind: string, url: string, alt: ?string, refresh: bool, key: ?string,
     *     filename: ?string, ref: ?string, expiresAt: ?string, auth: ?string}> By mapping name; `key`, `filename`,
     *     `ref` (its `refresh` reference), `expiresAt` and `auth` are an attachment object's (template-format.md
     *     §12.2, §12.3), null for a URL given as text.
     */
    private array $fields = [];

    /** @var array<string, string> Each `portableText` field's HTML as converted, by mapping name. */
    private array $html = [];

    /** @var array<string, Image> Each image by its identity (its attachment's media key, else its URL), in order. */
    private array $images = [];

    /** @var array<string, array{id: int, src: string}> */
    private array $stored = [];

    /** @var array<string, true> */
    private array $dropped = [];

    /** @var array<string, true> */
    private array $waiting = [];

    /** @var array<string, true> The fields warned of images the HTML API could not remove. */
    private array $unremoved = [];

    private function __construct(private readonly MappedRecord $mapped)
    {
    }

    /**
     * The record's media, or null when it has none.
     */
    public static function of(Template $t, MappedRecord $mapped): ?self
    {
        $media = new self($mapped);
        foreach ($t->fields() as $name => $mapping) {
            $name = (string) $name;
            $type = (string) ($mapping['type'] ?? '');
            $value = $mapped->fields[$name] ?? null;
            if (('image' === $type || 'file' === $type) && is_array($value) && is_string($value['url'] ?? null)) {
                $key = is_string($value['key'] ?? null) ? $value['key'] : '';
                $attachment = str_starts_with($key, Attachment::KEY_PREFIX);
                $media->fields[$name] = [
                    'kind' => $type,
                    'url' => $value['url'],
                    'alt' => is_string($value['alt'] ?? null) ? $value['alt'] : null,
                    'refresh' => true === ($mapping['refresh'] ?? false),
                    'key' => $attachment ? $key : null,
                    'filename' => is_string($value['filename'] ?? null) ? $value['filename'] : null,
                    'ref' => $attachment && is_string($value['refresh'] ?? null) ? $value['refresh'] : null,
                    'expiresAt' => $attachment && is_string($value['expiresAt'] ?? null) ? $value['expiresAt'] : null,
                    'auth' => $attachment && Attachment::AUTH_SOURCE === ($value['auth'] ?? null)
                        ? Attachment::AUTH_SOURCE
                        : null,
                ];
            }
            if ('portableText' !== $type || ! is_string($value) || 'skip' === ($mapping['images'] ?? 'import')) {
                continue;
            }
            $images = HtmlImages::images($value);
            if ([] === $images) {
                // No image to import, but maybe one without a source that still carries an attachment's attributes.
                if (false !== stripos($value, 'data-flux-attachment-')) {
                    $mapped->fields[$name] = HtmlImages::rewrite($value, [], []);
                }
                continue;
            }
            $media->html[$name] = $value;
            $fail = 'fail' === ($mapping['imageErrors'] ?? 'drop');
            foreach ($images as $identity => $image) {
                if (! isset($media->images[$identity])) {
                    $media->images[$identity] = [
                        'url' => $image['url'],
                        'alt' => $image['alt'],
                        'field' => $name,
                        'fail' => $fail ? $name : null,
                        'key' => $image['key'],
                        'ref' => $image['refresh'],
                        'expiresAt' => $image['expiresAt'],
                        'auth' => $image['auth'],
                    ];
                } elseif ($fail && null === $media->images[$identity]['fail']) {
                    $media->images[$identity]['fail'] = $name;
                }
            }
        }

        return [] === $media->fields && [] === $media->html ? null : $media;
    }

    /**
     * Looks every URL up without the network (spec I12): a hit is the attachment, unless the mapping refreshes and a
     * real run hasn't asked again in this job; a miss waits for a download. An attachment object is looked up by its
     * key, so a changed URL still hits. A lookup's failure fails the record (an
     * image of a field with `imageErrors: "fail"`) or drops the image.
     */
    public function lookup(MediaImporter $media, bool $dryRun): void
    {
        foreach ($this->fields as $name => $f) {
            $found = $media->lookup($f['url'], $f['kind'], $f['key']);
            if (null !== $found->warning) {
                $this->mapped->addError($name, $found->warning['code'], $found->warning['message']);
                continue;
            }
            $stays = null !== $found->attachmentId
                && ($dryRun || ! $f['refresh'] || $media->refreshedByJob($f['url'], $f['key']));
            $this->mapped->media[$name] = $stays ? (int) $found->attachmentId : $f['url'];
            $this->notice($name, $found);
        }
        $over = array_slice($this->images, self::MAX_IMAGES, null, true);
        foreach (array_slice($this->images, 0, self::MAX_IMAGES, true) as $identity => $image) {
            $this->settle((string) $identity, $image, $media->lookup($image['url'], 'image', $image['key']));
        }
        if ([] !== $over) {
            $this->limit($over);
        }
        $this->rewrite();
    }

    /**
     * Whether a URL waits for a download.
     */
    public function waiting(): bool
    {
        foreach ($this->mapped->media as $value) {
            if (is_string($value)) {
                return true;
            }
        }

        return [] !== $this->waiting;
    }

    /**
     * Downloads what waits (spec I12): the mappings first, stopping at the first failure, which fails the record; then
     * the images in document order, stopping at the first that fails the record. `$parentPostId` is the post the
     * record updates (0 for a create).
     *
     * @return bool Whether the record can still be written.
     * @throws MediaDeferred    When the step has no time left for the next download.
     * @throws MediaConfigError When the site can't store uploads.
     */
    public function obtain(MediaImporter $media, int $parentPostId): bool
    {
        foreach ($this->fields as $name => $f) {
            if (! is_string($this->mapped->media[$name] ?? null)) {
                continue;
            }
            $got = $media->fromUrl(
                $f['url'],
                $f['alt'],
                $f['refresh'],
                $parentPostId,
                $f['kind'],
                $f['key'],
                $f['filename'],
                $f['ref'],
                $f['expiresAt'],
                Attachment::AUTH_SOURCE === $f['auth'],
            );
            if (null !== $got->warning || null === $got->attachmentId) {
                $warning = $got->warning ?? ['code' => 'media_upload_failed', 'message' => 'No attachment was stored'];
                $this->mapped->addError($name, $warning['code'], $warning['message']);
                return false;
            }
            $this->mapped->media[$name] = $got->attachmentId;
            $this->notice($name, $got);
        }
        foreach (array_keys($this->waiting) as $identity) {
            $image = $this->images[$identity];
            $got = $media->fromUrl(
                $image['url'],
                $image['alt'],
                false,
                $parentPostId,
                'image',
                $image['key'],
                null,
                $image['ref'],
                $image['expiresAt'],
                Attachment::AUTH_SOURCE === $image['auth'],
            );
            unset($this->waiting[$identity]);
            $this->settle($identity, $image, $got);
            if ($this->mapped->failed()) {
                // An image of a field with `imageErrors: "fail"` failed: nothing more is downloaded (EmDash returns at
                // the first such failure; fix round 1, M2).
                return false;
            }
        }
        $this->rewrite();

        return ! $this->mapped->failed();
    }

    /**
     * Notes each attachment the record uses on it, once the record is written (Ruling 39; fix round 2, N1): a
     * rollback of the job that created one keeps it.
     */
    public function usedBy(MediaImporter $media): void
    {
        foreach ($this->ids() as $id) {
            $media->used($id);
        }
    }

    /**
     * Gives the post the record created the attachments it stored for it.
     */
    public function attachTo(MediaImporter $media, int $postId): void
    {
        foreach ($this->ids() as $id) {
            $media->attach($id, $postId);
        }
    }

    /**
     * The attachments the record uses.
     *
     * @return list<int>
     */
    private function ids(): array
    {
        $ids = array_column($this->stored, 'id');
        foreach ($this->mapped->media as $value) {
            if (is_int($value)) {
                $ids[] = $value;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Tells the record what the attachment's result notes (`media_sizes_skipped`).
     */
    private function notice(string $field, MediaResult $result): void
    {
        if (null !== $result->notice) {
            $this->mapped->addWarning($field, $result->notice['code'], $result->notice['message']);
        }
    }

    /**
     * @param Image $image
     */
    private function settle(string $identity, array $image, MediaResult $found): void
    {
        $url = $image['url'];
        if (null !== $found->warning) {
            $message = str_starts_with($found->warning['message'], $url)
                ? $found->warning['message']
                : PortableTextHtml::shownUrl($url) . ': ' . $found->warning['message'];
            if (null !== $image['fail']) {
                $this->mapped->addError($image['fail'], $found->warning['code'], $message);
            } else {
                $this->dropped[$identity] = true;
                $this->mapped->addWarning($image['field'], 'image_dropped', $found->warning['code'] . ': ' . $message);
            }
            return;
        }
        if (null === $found->attachmentId) {
            $this->waiting[$identity] = true;
            return;
        }
        $this->stored[$identity] = ['id' => $found->attachmentId, 'src' => (string) $found->url];
        $this->notice($image['field'], $found);
    }

    /**
     * The images past the record's limit (EmDash's `limitPortableText`): the record fails `portable_text_limit` when a
     * field using one says `imageErrors: "fail"`; else they are left out.
     *
     * @param array<string, Image> $over
     */
    private function limit(array $over): void
    {
        $message = sprintf(
            'The record has %d distinct images; at most %d are kept',
            count($this->images),
            self::MAX_IMAGES,
        );
        foreach ($over as $image) {
            if (null !== $image['fail']) {
                $this->mapped->addError($image['fail'], 'portable_text_limit', $message);
                return;
            }
        }
        foreach (array_keys($over) as $identity) {
            $this->dropped[(string) $identity] = true;
        }
        $first = $over[(string) array_key_first($over)];
        $this->mapped->addWarning($first['field'], 'image_dropped', $message . sprintf('; left out %d', count($over)));
    }

    private function rewrite(): void
    {
        foreach ($this->html as $name => $html) {
            $unremoved = 0;
            $this->mapped->fields[$name] = HtmlImages::rewrite($html, $this->stored, $this->dropped, $unremoved);
            if ($unremoved > 0 && ! isset($this->unremoved[$name])) {
                $this->unremoved[$name] = true;
                $warning = PortableTextHtml::unremoved($unremoved);
                $this->mapped->addWarning($name, $warning['code'], $warning['message']);
            }
        }
    }
}
