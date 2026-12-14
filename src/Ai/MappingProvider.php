<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use stdClass;
use Throwable;
use WP_Error;

/**
 * The mapping-suggestion call, made through WordPress's AI Client (`CoreAi`): one prompt with the system instruction,
 * a JSON answer against the reply schema, no retry. Which provider and model answer is the site's choice (Settings →
 * Connectors). Nothing the provider says is kept but the reply it was asked for: a failure is a code.
 *
 * @phpstan-import-type Ready from MappingProviderInterface
 * @phpstan-import-type Request from MappingProviderInterface
 * @phpstan-import-type Outcome from MappingProviderInterface
 */
final class MappingProvider implements MappingProviderInterface
{
    public const MAX_TOKENS = 16000;

    /** The longest answer read. */
    public const RESPONSE_MAX_BYTES = 262144;

    public function __construct(private readonly CoreAi $ai)
    {
    }

    /** EmDash `aiTimeoutMs`: 20 s, plus 0.6 s for each field sent, at most 90 s. */
    public static function timeoutMs(int $fieldsSent): int
    {
        return min(90000, 20000 + 600 * $fieldsSent);
    }

    /** The code for a provider's HTTP status (EmDash `codeForStatus`). */
    public static function codeForStatus(int $status): string
    {
        return match (true) {
            401 === $status, 403 === $status => 'ai_auth_failed',
            402 === $status => 'ai_billing',
            408 === $status => 'ai_timeout',
            429 === $status => 'ai_provider_rate_limited',
            $status >= 400 && $status < 500 => 'ai_provider_rejected',
            default => 'ai_provider_error',
        };
    }

    public function call(array $ai, array $request): array
    {
        unset($ai);
        try {
            $result = $this->ai->prompt($request['user'], $request['timeoutMs'] / 1000)
                ->using_system_instruction($request['system'])
                ->using_max_tokens(self::MAX_TOKENS)
                ->as_json_response($request['schema'])
                ->generate_text_result();
        } catch (Throwable) {
            return ['ok' => false, 'code' => 'ai_provider_error'];
        }
        if ($result instanceof WP_Error) {
            return ['ok' => false, 'code' => self::errorCode($result)];
        }

        return self::read($result);
    }

    /**
     * The outcome of a result from the AI Client (`GenerativeAiResult`): its finish reason first, then its text as
     * a JSON object.
     *
     * @param  \WordPress\AiClient\Results\DTO\GenerativeAiResult $result
     * @return Outcome
     */
    public static function read(object $result): array
    {
        $fail = static fn (string $code): array => ['ok' => false, 'code' => $code, 'status' => 200];
        try {
            $candidates = $result->getCandidates();
            $finish = isset($candidates[0]) ? (string) $candidates[0]->getFinishReason() : '';
            if ('content_filter' === $finish) {
                return $fail('ai_refused');
            }
            if ('length' === $finish) {
                return $fail('ai_truncated');
            }
            $text = $result->toText();
        } catch (Throwable) {
            return $fail('ai_invalid_output');
        }
        if (strlen($text) > self::RESPONSE_MAX_BYTES) {
            return $fail('ai_invalid_output');
        }
        $decoded = self::decode(trim($text));
        if (! $decoded['ok'] || ! $decoded['value'] instanceof stdClass) {
            return $fail('ai_invalid_output');
        }
        try {
            $model = (string) $result->getModelMetadata()->getId();
            $usage = $result->getTokenUsage();
            $counts = self::usageOf($usage->getPromptTokens(), $usage->getCompletionTokens());
        } catch (Throwable) {
            $model = '';
            $counts = [];
        }

        return ['ok' => true, 'value' => $decoded['value'], 'model' => $model, 'status' => 200] + $counts;
    }

    /**
     * JSON text as `JSON.parse` reads it, objects as `stdClass`.
     *
     * @return array{ok: bool, value: mixed}
     */
    public static function decode(string $text): array
    {
        $value = json_decode($text, false, 512);

        return ['ok' => JSON_ERROR_NONE === json_last_error(), 'value' => $value];
    }

    /**
     * The code for an AI Client error. Its message is never kept: a provider's error text may echo what it was sent.
     */
    public static function errorCode(WP_Error $error): string
    {
        $code = (string) $error->get_error_code();
        if ('prompt_prevented' === $code) {
            return 'ai_not_configured';
        }
        if ('prompt_token_limit_reached' === $code) {
            return 'ai_truncated';
        }
        $data = $error->get_error_data();
        $status = is_array($data) && is_numeric($data['status'] ?? null) ? (int) $data['status'] : 0;
        $message = strtolower($error->get_error_message());
        if ('prompt_network_error' === $code) {
            return str_contains($message, 'timed out') || str_contains($message, 'curl error 28')
                ? 'ai_timeout'
                : 'ai_provider_error';
        }
        if ('prompt_client_error' === $code || 'prompt_upstream_server_error' === $code) {
            return self::codeForStatus($status);
        }
        if ('prompt_invalid_argument' === $code || 'prompt_builder_error' === $code) {
            // No model the connected providers offer can answer this prompt (`as_json_response()` included).
            return str_contains($message, 'no models found') ? 'ai_not_configured' : 'ai_provider_rejected';
        }

        return 'ai_provider_error';
    }

    /**
     * Token counts, kept only when both are non-negative integers.
     *
     * @return array{usage?: array{input: int, output: int}}
     */
    private static function usageOf(mixed $input, mixed $output): array
    {
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            return [];
        }

        return ['usage' => ['input' => $input, 'output' => $output]];
    }
}
