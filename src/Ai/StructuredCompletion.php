<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;

/**
 * Asks for a JSON object and, when the answer is not one, asks once more with the
 * previous answer quoted — then gives up with a clean failure.
 */
final class StructuredCompletion
{
    public const RETRY_INSTRUCTION =
        'Your previous answer was not a valid JSON object. Return only the JSON object, '
        . 'with no prose and no code fence.';

    public function __construct(private readonly AiClientInterface $client)
    {
    }

    /**
     * @return array<string, mixed>
     * @throws AiBadResponseException When a second answer is still not a JSON object.
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the client could not be reached or refused
     *                                                         the request.
     */
    public function ask(string $system, string $user): array
    {
        $first = $this->client->complete($system, $user);
        try {
            return JsonAnswer::parse($first);
        } catch (AiBadResponseException) {
            $retry = $user . "\n\n" . self::RETRY_INSTRUCTION . "\n\nYour previous answer:\n" . $first;
            return JsonAnswer::parse($this->client->complete($system, $retry));
        }
    }
}
