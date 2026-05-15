<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

// Array params carry PHPStan-style generics; Squiz/Slevomat conflict on promoted @param list.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class DestinationPayload
{
    /**
     * @param array<string, mixed>       $coreFields
     * @param array<string, mixed>       $meta
     * @param array<string, list<mixed>> $taxAssignments
     */
    public function __construct(
        public readonly string $compositeIdentity,
        public readonly string $importerId,
        public readonly string $title,
        public readonly string $content,
        public readonly array $coreFields,
        public readonly array $meta,
        public readonly array $taxAssignments,
        public readonly string $entityHint
    ) {
    }
}

// phpcs:enable
