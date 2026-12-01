<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use RuntimeException;

/**
 * Why a job could not be created or run: a code the REST routes and the CLI report (`template_not_found`,
 * `invalid_template`, `filter_rewrite_needed`, …), the HTTP status, and details such as `problems`.
 */
final class JobException extends RuntimeException
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $data = []
    ) {
        parent::__construct($message);
    }
}
