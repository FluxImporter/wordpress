<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

// Promoted readonly DTO: union status + list<string> need docs; Squiz/Slevomat disagree on scalar @param.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ImportResult
{
    /**
     * @param 'created'|'updated'|'skipped'|'failed' $status
     * @param int|null                                  $postId
     * @param string|null                               $error
     * @param list<string>                              $warnings
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $postId = null,
        public readonly ?string $error = null,
        public readonly array $warnings = []
    ) {
    }

    /**
     * @param int          $postId
     * @param list<string> $warnings
     */
    public static function created(int $postId, array $warnings = []): self
    {
        return new self('created', $postId, null, $warnings);
    }

    /**
     * @param int          $postId
     * @param list<string> $warnings
     */
    public static function updated(int $postId, array $warnings = []): self
    {
        return new self('updated', $postId, null, $warnings);
    }

    /**
     * @param string       $reason
     * @param list<string> $warnings
     */
    public static function skipped(string $reason, array $warnings = []): self
    {
        return new self('skipped', null, $reason, $warnings);
    }

    /**
     * @param string       $error
     * @param list<string> $warnings
     */
    public static function failed(string $error, array $warnings = []): self
    {
        return new self('failed', null, $error, $warnings);
    }
}

// phpcs:enable
