<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class UniqueFieldResolver
{
    /**
     * @param  array<string, mixed> $importer
     * @param  array<string, mixed> $mapping
     * @return list<string>
     */
    public static function resolve(array $importer, array $mapping): array
    {
        if (
            isset($mapping['unique_fields'])
            && is_array($mapping['unique_fields'])
            && [] !== $mapping['unique_fields']
        ) {
            return array_values(array_map('strval', $mapping['unique_fields']));
        }
        $legacy = (string) ($importer['unique_field'] ?? '');
        return '' === $legacy ? [] : [$legacy];
    }
}
