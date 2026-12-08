<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

use Closure;
use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiRequestException;

/**
 * Asks for a JSON object and, when the answer is not one, asks once more with the
 * previous answer quoted — then gives up with a clean failure.
 *
 * With a deadline (the route's time limit less a margin), each attempt waits at most
 * the time left, and the second one is not made when less than `RETRY_MIN` seconds
 * remain: the request then ends with a clear failure instead of being killed by the
 * host mid-call.
 */
final class StructuredCompletion
{
    public const RETRY_INSTRUCTION =
        'Your previous answer was not a valid JSON object. Return only the JSON object, '
        . 'with no prose and no code fence.';

    /** Seconds a second attempt needs at least; with less left, none is made. */
    public const RETRY_MIN = 30;

    public const NO_TIME_MESSAGE = 'The AI provider answered too slowly to ask it again within this request. '
        . 'Try again, or choose a faster model.';

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param AiClientInterface     $client   The provider.
     * @param float|null            $deadline When the request must be done, in seconds since the epoch; null for none.
     * @param Closure(): float|null $now      The clock, in seconds.
     */
    public function __construct(
        private readonly AiClientInterface $client,
        private readonly ?float $deadline = null,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /**
     * The answer as a JSON object. A second answer that still isn't one throws `AiBadResponseException` (from
     * `JsonAnswer::parse`).
     *
     * @return array<string, mixed>
     * @throws AiRequestException When the client could not be reached or refused the request, or no time is left
     *                            to ask again.
     */
    public function ask(string $system, string $user): array
    {
        $first = $this->client->complete($system, $user, $this->left());
        try {
            return JsonAnswer::parse($first);
        } catch (AiBadResponseException) {
            $left = $this->left();
            if (null !== $left && $left < self::RETRY_MIN) {
                throw new AiRequestException(self::NO_TIME_MESSAGE);
            }
            $retry = $user . "\n\n" . self::RETRY_INSTRUCTION . "\n\nYour previous answer:\n" . $first;

            return JsonAnswer::parse($this->client->complete($system, $retry, $left));
        }
    }

    /** Whole seconds left before the deadline (at least 1), or null without one. */
    private function left(): ?int
    {
        return null === $this->deadline ? null : max(1, (int) floor($this->deadline - ($this->now)()));
    }
}
