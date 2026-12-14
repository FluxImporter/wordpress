<?php

/**
 * What PHPStan needs to know of WordPress 7.0's AI Client, which the WordPress stubs don't have yet: the functions,
 * the prompt builder's methods the plugin calls (proxied through `__call` in core), and the result's getters. Copied
 * from WordPress 7.2's `wp-includes/ai-client.php`, `class-wp-ai-client-prompt-builder.php` and `php-ai-client/`.
 */

namespace {
    function wp_supports_ai(): bool
    {
    }

    /**
     */
    function wp_ai_client_prompt(mixed $prompt = null): WP_AI_Client_Prompt_Builder
    {
    }

    /**
     * @method self using_system_instruction(string $systemInstruction)
     * @method self using_max_tokens(int $maxTokens)
     * @method self as_json_response(?array<string, mixed> $schema = null)
     * @method bool is_supported_for_text_generation()
     * @method \WordPress\AiClient\Results\DTO\GenerativeAiResult|WP_Error generate_text_result()
     * @method string|WP_Error generate_text()
     */
    class WP_AI_Client_Prompt_Builder
    {
    }
}

namespace WordPress\AiClient\Results\DTO {
    class GenerativeAiResult
    {
        /**
         * @return list<Candidate>
         */
        public function getCandidates(): array
        {
        }

        public function toText(): string
        {
        }

        public function getTokenUsage(): TokenUsage
        {
        }

        public function getModelMetadata(): \WordPress\AiClient\Providers\Models\DTO\ModelMetadata
        {
        }
    }

    class Candidate
    {
        public function getFinishReason(): \WordPress\AiClient\Results\Enums\FinishReasonEnum
        {
        }
    }

    class TokenUsage
    {
        public function getPromptTokens(): int
        {
        }

        public function getCompletionTokens(): int
        {
        }
    }
}

namespace WordPress\AiClient\Results\Enums {
    class FinishReasonEnum
    {
        public function __toString(): string
        {
        }
    }
}

namespace WordPress\AiClient\Providers\Models\DTO {
    class ModelMetadata
    {
        public function getId(): string
        {
        }
    }
}
