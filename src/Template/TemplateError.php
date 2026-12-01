<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use RuntimeException;

/**
 * Why a template could not be saved, imported, exported or deleted: EmDash's code in lower case
 * (`template_changed`, `invalid_file`, `remap_update_fields`, …), the HTTP status, and details such as `problems`,
 * `revision` or `scheduleIds`.
 */
final class TemplateError extends RuntimeException
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status = 400,
        private readonly array $data = []
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }
}
