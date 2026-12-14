<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;
use Throwable;
use WP_Error;

/**
 * A completion through WordPress's AI Client (`CoreAi`), for Detect with AI.
 */
final class CoreAiClient implements AiClientInterface
{
    /** The most tokens an answer may take. */
    public const MAX_TOKENS = 4096;

    public function __construct(private readonly CoreAi $ai)
    {
    }

    public function complete(string $system, string $user, ?int $timeout = null): string
    {
        try {
            $text = $this->ai->prompt($user, null === $timeout ? null : (float) $timeout)
                ->using_system_instruction($system)
                ->using_max_tokens(self::MAX_TOKENS)
                ->generate_text();
        } catch (Throwable) {
            throw new AiRequestException(self::message('ai_provider_error'));
        }
        if ($text instanceof WP_Error) {
            throw new AiRequestException(self::message(MappingProvider::errorCode($text)));
        }
        if (! is_string($text) || '' === trim($text)) {
            throw new AiRequestException(self::message('ai_invalid_output'));
        }

        return $text;
    }

    /**
     * A failure in plain words; never the provider's own text, which may echo what it was sent.
     */
    private static function message(string $code): string
    {
        return match ($code) {
            'ai_not_configured' => CoreAi::MESSAGES[CoreAi::NO_PROVIDER],
            'ai_timeout' => 'The AI provider did not answer in time. Try again.',
            'ai_auth_failed' => 'The AI provider refused the connection\'s key. Check it under Settings → Connectors.',
            'ai_billing' => 'The AI provider asks for payment or credit.',
            'ai_provider_rate_limited' => 'The AI provider is limiting requests. Try again later.',
            'ai_truncated' => 'The AI provider\'s answer was cut short.',
            'ai_invalid_output' => 'The AI provider answered without text.',
            'ai_provider_rejected' => 'The AI provider rejected the request.',
            default => 'The AI provider failed. Try again.',
        };
    }
}
