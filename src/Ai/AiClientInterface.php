<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

interface AiClientInterface
{
    /**
     * One completion: the assistant's text for a system prompt and a user message, waiting at most `$timeout`
     * seconds (never longer than the client's own limit; null for that limit).
     *
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the provider could not be reached, refused the
     *                                                         request, or answered without message content.
     */
    public function complete(string $system, string $user, ?int $timeout = null): string;

    /**
     * @return list<string> Model ids the provider reports for this key.
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the provider could not be reached or refused
     *                                                         the request.
     */
    public function listModels(): array;

    public function model(): string;
}
