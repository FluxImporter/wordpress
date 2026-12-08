<?php

declare(strict_types=1);

namespace FluxImporter\Agent;

use RuntimeException;
use WP_Error;

/**
 * A tool's refusal (parity slice 14, spec D1, D21): a code, a message already redacted (`AgentViews::shown`), the HTTP
 * status the REST route answers, and details. EmDash's agent `ServiceError`, as `agentError()` redacts it.
 */
final class AgentError extends RuntimeException
{
    /**
     * @param string               $errorCode The code, such as `dry_run_used`.
     * @param string               $message   What went wrong, already redacted.
     * @param int                  $status    The HTTP status.
     * @param array<string, mixed> $details   What the caller can act on, such as the template's revision.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }

    /**
     * The refusal as WordPress answers it: the code, the message, and `status` and `details` in the data.
     */
    public function toWpError(): WP_Error
    {
        $data = ['status' => $this->status];
        if ([] !== $this->details) {
            $data['details'] = $this->details;
        }

        return new WP_Error($this->errorCode, $this->getMessage(), $data);
    }

    /**
     * `[code] message`, as EmDash's tool errors read.
     */
    public function line(): string
    {
        return sprintf('[%s] %s', $this->errorCode, $this->getMessage());
    }
}
