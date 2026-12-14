<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

interface AiClientInterface
{
    /**
     * One completion: the assistant's text for a system prompt and a user message, waiting at most `$timeout`
     * seconds (null for the client's own limit).
     *
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the provider could not be reached, refused the
     *                                                         request, or answered without text.
     */
    public function complete(string $system, string $user, ?int $timeout = null): string;
}
