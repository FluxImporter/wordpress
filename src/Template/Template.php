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
    /** A child template's mapping of its parent link: the job writes it, no source value is read (§13.2). */
    public const PARENT_LINK = '__parentLink';

    /** A child template's key naming its map (`child()`); never in a template a user saves. */
    private const CHILD_OF = '__childOf';

    /** @var array<string, self> */
    private array $childTemplates = [];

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
     * The child maps (template-format.md §13), by name in template order; empty without `children`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function children(): array
    {
        $maps = [];
        foreach (self::map($this->template['children'] ?? []) as $name => $map) {
            $maps[(string) $name] = self::map($map);
        }

        return $maps;
    }

    /**
     * The template a child map writes its children with (EmDash's `childTemplateOf`): the map's target, key, slug
     * and fields, plus its `parent` field, which the job fills with the parent post's ID (`PARENT_LINK`); the
     * template's `source` without its filter, which selects parent records only (§13.1, review C1); and of the rules
     * only `mode` and `protectEdited` (§13.3). It has no owner, taxonomies, dates or children. Built once per map.
     */
    public function child(string $name): self
    {
        if (isset($this->childTemplates[$name])) {
            return $this->childTemplates[$name];
        }
        $map = $this->children()[$name] ?? [];
        $source = $this->source();
        unset($source['filter']);
        $fields = self::map($map['fields'] ?? []);
        $parent = is_string($map['parent'] ?? null) ? $map['parent'] : '';
        if ('' !== $parent) {
            $fields[$parent] = ['type' => 'number', self::PARENT_LINK => true];
        }
        $rules = array_intersect_key($this->rules(), ['mode' => true, 'protectEdited' => true]);
        $child = array_filter([
            'version' => 1,
            'source' => $source,
            'target' => $map['target'] ?? null,
            'key' => $map['key'] ?? [],
            'slug' => $map['slug'] ?? null,
            'fields' => $fields,
            'rules' => [] === $rules ? null : $rules,
            self::CHILD_OF => $name,
        ], static fn (mixed $v): bool => null !== $v);
        $this->childTemplates[$name] = new self($child);

        return $this->childTemplates[$name];
    }

    /** The child map a child template writes for (`child()`), or null for a template of its own. */
    public function childMap(): ?string
    {
        $name = $this->template[self::CHILD_OF] ?? null;

        return is_string($name) ? $name : null;
    }

    /** A child template's parent link field (the map's `parent`), or null. */
    public function parentField(): ?string
    {
        foreach ($this->fields() as $name => $mapping) {
            if (true === ($mapping[self::PARENT_LINK] ?? false)) {
                return (string) $name;
            }
        }

        return null;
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
