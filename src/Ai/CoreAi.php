<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use Closure;
use Throwable;

/**
 * The AI the plugin uses: WordPress's own AI Client (WordPress 7.0 and later), never a provider of its own. The
 * site's administrator connects a provider under Settings → Connectors; the plugin keeps no key, model or provider.
 * Below WordPress 7.0 there is no AI Client, and the AI features are off: everything else works as it does with them.
 *
 * Whether a prompt can run is asked as WordPress asks it: `wp_supports_ai()` (the `WP_AI_SUPPORT` constant and the
 * `wp_supports_ai` filter) and the prompt builder's `is_supported_for_text_generation()`, which makes no request.
 */
final class CoreAi
{
    /** Why the AI can't be used: WordPress is older than 7.0. */
    public const UNSUPPORTED = 'unsupported';

    /** Why the AI can't be used: the site turned AI off (`wp_supports_ai()`). */
    public const OFF = 'off';

    /** Why the AI can't be used: no connected provider can generate text. */
    public const NO_PROVIDER = 'no_provider';

    /** The message for a reason, shown where the AI would be. */
    public const MESSAGES = [
        self::UNSUPPORTED => 'AI suggestions need WordPress 7.0 or later.',
        self::OFF => 'AI is turned off on this site.',
        self::NO_PROVIDER => 'Connect an AI provider under Settings → Connectors to use AI suggestions.',
    ];

    /** @var Closure(string): \WP_AI_Client_Prompt_Builder */
    private readonly Closure $prompt;

    /**
     * @param (Closure(string): \WP_AI_Client_Prompt_Builder)|null $prompt Makes a prompt builder for a user message;
     *                                                                  `wp_ai_client_prompt()` by default.
     */
    public function __construct(?Closure $prompt = null)
    {
        $this->prompt = $prompt ?? static fn (string $user): object => wp_ai_client_prompt($user);
    }

    /**
     * Whether this WordPress has the AI Client (7.0 and later).
     */
    public static function present(): bool
    {
        return function_exists('wp_ai_client_prompt') && function_exists('wp_supports_ai');
    }

    /**
     * Why no prompt can run now (`UNSUPPORTED`, `OFF` or `NO_PROVIDER`), or null when one can.
     */
    public function unavailable(): ?string
    {
        if (! self::present()) {
            return self::UNSUPPORTED;
        }
        if (! wp_supports_ai()) {
            return self::OFF;
        }
        try {
            // Any text: an empty prompt is refused before the check (the builder can't make a message of it).
            $supported = $this->prompt('Hello')->is_supported_for_text_generation();
        } catch (Throwable) {
            $supported = false;
        }

        return true === $supported ? null : self::NO_PROVIDER;
    }

    /**
     * A prompt builder for `$user`, waiting at most `$timeout` seconds for the provider (WordPress's default without
     * one).
     *
     * @return \WP_AI_Client_Prompt_Builder
     */
    public function prompt(string $user, ?float $timeout = null): object
    {
        if (null === $timeout) {
            return ($this->prompt)($user);
        }
        // The builder reads its timeout from this filter as it is made; the filter is only on while it is.
        $limit = static fn (): float => $timeout;
        add_filter('wp_ai_client_default_request_timeout', $limit, PHP_INT_MAX);
        try {
            return ($this->prompt)($user);
        } finally {
            remove_filter('wp_ai_client_default_request_timeout', $limit, PHP_INT_MAX);
        }
    }

    /**
     * The settings payload's view of the AI: whether it can be used and, when it can't, why.
     *
     * @return array{available: bool, reason: string|null, message: string|null}
     */
    public function status(): array
    {
        $reason = $this->unavailable();

        return [
            'available' => null === $reason,
            'reason' => $reason,
            'message' => null === $reason ? null : self::MESSAGES[$reason],
        ];
    }
}
