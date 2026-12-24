<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * One record after the template (EmDash's `applyTemplate` result): the key, the slug, each field's converted value
 * by target, the term paths by taxonomy (`null` clears the taxonomy), the publication time and the published date as
 * UTC ISO, and what went wrong. A record with `errors` is not written; one that is `filtered` is skipped.
 */
final class MappedRecord
{
    public ?string $key = null;

    /** Null when the template maps no slug or the value is missing, null or blank: no slug is written. */
    public ?string $slug = null;

    /**
     * An `image` or `file` mapping's value is `{url, alt}`, or null for an empty URL (parity slice 9).
     *
     * @var array<string, mixed>
     */
    public array $fields = [];

    /**
     * Each `image` or `file` mapping's attachment once its URL is looked up (`RecordMedia`): the attachment id, or the
     * URL while it waits for a download. An empty mapping has none.
     *
     * @var array<string, int|string>
     */
    public array $media = [];

    /**
     * Each term as its path from the root, by taxonomy name; a numeric name such as "2024" is an integer key.
     *
     * @var array<int|string, list<list<string>>|null>
     */
    public array $taxonomies = [];

    /** Absent when the template maps no publishAt; then `hasPublishAt` is false. */
    public ?string $publishAt = null;

    public bool $hasPublishAt = false;

    /**
     * The original published date as a UTC ISO instant truncated to its second (template-format.md §11); null when
     * the value is empty or `publishAt` schedules the record. `hasPublishedAt` is false when the template maps none.
     */
    public ?string $publishedAt = null;

    public bool $hasPublishedAt = false;

    /** Whether a date was read from a value that named no timezone, under no `tz` (D17), written or not. */
    public bool $publishedAtNoTimezone = false;

    public bool $filtered = false;

    /** @var list<array{field: string, code: string, message: string}> */
    public array $errors = [];

    /** @var list<array{field: string, code: string, message: string}> */
    public array $warnings = [];

    public function failed(): bool
    {
        return [] !== $this->errors;
    }

    public function addError(string $field, string $code, string $message): void
    {
        $this->errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }

    public function addWarning(string $field, string $code, string $message): void
    {
        $this->warnings[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
