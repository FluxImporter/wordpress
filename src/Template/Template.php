<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * A template that passed TemplateValidator::validate(). It is kept exactly as given, so the keys WordPress ignores
 * (`collection`, `locale`, `bylines`, `translationOf`) come back unchanged from toArray() (template-format.md §5).
 * The accessors apply template v1's defaults when they read: `source.format` is `csv`.
 */
final class Template
{
    /**
     * @param array<int|string, mixed> $template
     */
    private function __construct(private readonly array $template)
    {
    }

    /**
     * @param array<int|string, mixed> $template A template that passed TemplateValidator::validate().
     */
    public static function fromValidated(array $template): self
    {
        return new self($template);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function toArray(): array
    {
        return $this->template;
    }

    public function format(): string
    {
        return (string) ($this->source()['format'] ?? 'csv');
    }

    /**
     * @return array<string, mixed>
     */
    public function source(): array
    {
        return self::map($this->template['source'] ?? []);
    }

    public function records(): ?string
    {
        $records = $this->source()['records'] ?? null;

        return is_string($records) ? $records : null;
    }

    public function filter(): ?string
    {
        $filter = $this->source()['filter'] ?? null;

        return is_string($filter) ? $filter : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function key(): array
    {
        return self::map($this->template['key'] ?? []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function slug(): ?array
    {
        return isset($this->template['slug']) ? self::map($this->template['slug']) : null;
    }

    /**
     * PHP keeps a numeric key such as "2024" as an integer: cast a key to string before passing it on.
     *
     * @return array<int|string, array<string, mixed>> Field target => mapping, in template order.
     */
    public function fields(): array
    {
        $fields = [];
        foreach (self::map($this->template['fields'] ?? []) as $name => $mapping) {
            $fields[(string) $name] = self::map($mapping);
        }

        return $fields;
    }

    /**
     * PHP keeps a numeric name such as "2024" as an integer: cast a key to string before passing it on.
     *
     * @return array<int|string, array<string, mixed>> Taxonomy name => mapping.
     */
    public function taxonomies(): array
    {
        $taxonomies = [];
        foreach (self::map($this->template['taxonomies'] ?? []) as $name => $mapping) {
            $taxonomies[(string) $name] = self::map($mapping);
        }

        return $taxonomies;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function publishAt(): ?array
    {
        return isset($this->template['publishAt']) ? self::map($this->template['publishAt']) : null;
    }

    /**
     * The entry's original published date (template-format.md §11).
     *
     * @return array<string, mixed>|null
     */
    public function publishedAt(): ?array
    {
        return isset($this->template['publishedAt']) ? self::map($this->template['publishedAt']) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::map($this->template['rules'] ?? []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function target(): ?array
    {
        return isset($this->template['target']) ? self::map($this->template['target']) : null;
    }

    /** `post`, `user` or `term`; null when the template has no target yet. */
    public function entity(): ?string
    {
        $entity = $this->target()['entity'] ?? null;

        return is_string($entity) ? $entity : null;
    }

    public function owner(): ?string
    {
        $owner = $this->rules()['owner'] ?? null;

        return is_string($owner) ? $owner : null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->template);
    }

    /**
     * An object of the template as a PHP array; an empty object (`stdClass`) is an empty array.
     *
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }
}
