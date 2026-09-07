<?php

declare(strict_types=1);

namespace FluxImporter\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Importer\UniqueFieldResolver;

final class ImporterValidator
{
    public function __construct(
        private readonly SourceFactory $factory,
        private readonly SourceRegistry $registry
    ) {
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, string> Field-keyed error codes. Empty array = valid.
     */
    public function validateForPublish(array $row): array
    {
        $errors = [];

        $type = (string) ($row['source_type'] ?? '');
        if ('' === $type) {
            $errors['source_type'] = 'required';
        } elseif (! $this->registry->has($type)) {
            $errors['source_type'] = 'unknown';
        }

        $config = $row['source_config'] ?? null;
        if (! is_array($config)) {
            $errors['source_config'] = 'required';
        } elseif (! isset($errors['source_type'])) {
            try {
                if (! $this->factory->create($type, $config)->validate()) {
                    $errors['source_config'] = 'invalid';
                }
            } catch (SourceFactoryException) {
                $errors['source_config'] = 'invalid';
            }
        }

        $mapping = $row['field_mapping'] ?? null;
        if (! is_array($mapping) || [] === $mapping) {
            $errors['field_mapping'] = 'required';
        }

        if (is_array($mapping) && array_key_exists('filters', $mapping)) {
            $filters = $mapping['filters'];
            $filtersValid = is_array($filters) && array_is_list($filters);
            if ($filtersValid) {
                foreach ($filters as $rule) {
                    if (! is_array($rule) || '' === (string) ($rule['field'] ?? '')) {
                        $filtersValid = false;
                        break;
                    }
                }
            }
            if (! $filtersValid) {
                $errors['filters'] = 'invalid';
            }
        }

        $entityType = (string) ($row['entity_type'] ?? 'post');
        if (! in_array($entityType, ['post', 'user', 'term'], true)) {
            $errors['entity_type'] = 'unknown';
        }

        // Each destination has one thing it cannot run without. The Destination step only
        // renders a post-type selector for posts and a taxonomy selector for terms, so
        // demanding post_type of a user or term importer names a field the user never saw.
        if ('post' === $entityType && '' === (string) ($row['post_type'] ?? '')) {
            $errors['post_type'] = 'required';
        }
        if ('term' === $entityType) {
            $settings = is_array($row['settings'] ?? null) ? $row['settings'] : [];
            if ('' === (string) ($settings['taxonomy'] ?? '')) {
                $errors['taxonomy'] = 'required';
            }
        }

        // Identity may be carried either by field_mapping.unique_fields (what the wizard
        // writes) or by the legacy singular column. UniqueFieldResolver is the same
        // precedence the import engine applies, so the gate agrees with the run.
        $identityMapping = is_array($row['field_mapping'] ?? null) ? $row['field_mapping'] : [];
        if ([] === UniqueFieldResolver::resolve($row, $identityMapping)) {
            $errors['unique_field'] = 'required';
        }

        return $errors;
    }
}
