<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class MappingTransforms
{
    /** @var array<string, callable(mixed): mixed> */
    private array $registry;

    public function __construct()
    {
        $defaults = [
            'trim'       => static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v,
            'lowercase'  => static fn (mixed $v): mixed => is_string($v) ? strtolower($v) : $v,
            'uppercase'  => static fn (mixed $v): mixed => is_string($v) ? strtoupper($v) : $v,
            'strip_tags' => static fn (mixed $v): mixed => is_string($v) ? wp_strip_all_tags($v) : $v,
            'absint'     => static fn (mixed $v): mixed => absint($v),
            'intval'     => static fn (mixed $v): mixed => (int) $v,
            'to_bool'    => static fn (mixed $v): mixed => (bool) $v,
        ];

        /** @var array<string, callable(mixed): mixed> $registry */
        $registry = apply_filters('flux_importer/mapping_transforms', $defaults);
        $this->registry = $registry;
    }

    public function apply(string $name, mixed $value): mixed
    {
        if (! isset($this->registry[$name])) {
            return $value;
        }

        return ($this->registry[$name])($value);
    }

    public function has(string $name): bool
    {
        return isset($this->registry[$name]);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->registry);
    }
}
