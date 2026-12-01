<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * A destination registered under a field-key prefix (template-format.md §3, `<prefix>:<name>`), through the
 * `flux_importer/field_prefixes` filter. The importer validates the key against entityTypes() and hands the
 * converted value to write() once the entity exists.
 */
interface PrefixedFieldInterface
{
    /**
     * @return list<string> The entities the prefix writes to: `post`, `user`, `term`.
     */
    public function entityTypes(): array;

    /**
     * @param string $entity `post`, `user` or `term`.
     * @param int    $id     The entity's id.
     * @param string $name   The key after the prefix and its colon, unchanged.
     * @param mixed  $value  The converted value (null when empty).
     */
    public function write(string $entity, int $id, string $name, mixed $value): void;
}
