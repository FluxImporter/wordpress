<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use stdClass;
use WP_Error;

/**
 * The mapping-suggestion call, as EmDash makes it (`plugin/ai/anthropic.ts`, `openai-compatible.ts`, `provider.ts`):
 * one request, no retry, no redirect, a response of at most 256 KiB, structured output against the reply schema. The
 * key goes only in the provider's auth header. Nothing the provider says is kept but the reply it was asked for: a
 * failure is a code.
 *
 * Anthropic gets the request EmDash's pinned SDK sends (`Authorization: Bearer`, `anthropic-version: 2026-10-21`; the
 * effort and the refusal fallback only on the default model). OpenAI gets Chat Completions with a strict JSON schema.
 *
 * @phpstan-import-type Ready from MappingProviderInterface
 * @phpstan-import-type Request from MappingProviderInterface
 * @phpstan-import-type Outcome from MappingProviderInterface
 */
final class MappingProvider implements MappingProviderInterface
{
    public const MAX_TOKENS = 16000;
    public const RESPONSE_MAX_BYTES = 262144;

    /** The API version EmDash's Anthropic SDK (1.5.0) sends. */
    public const ANTHROPIC_VERSION = '2026-10-21';

    /** EmDash `FALLBACK_BETA`: the refusal fallback, sent for the default model only. */
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** The Chat Completions schema name EmDash sends. */
    public const SCHEMA_NAME = 'fluximporter_mapping';

    /** EmDash `aiTimeoutMs`: 20 s, plus 0.6 s for each field sent, at most 90 s. */
    public static function timeoutMs(int $fieldsSent): int
    {
        return min(90000, 20000 + 600 * $fieldsSent);
    }

    /** EmDash `codeForStatus`. */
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

    /** EmDash `tokenField`: OpenAI's own API takes `max_completion_tokens`, other servers `max_tokens`. */
    public static function tokenField(string $baseUrl): string
    {
        $host = wp_parse_url($baseUrl, PHP_URL_HOST);

        return 'api.openai.com' === $host ? 'max_completion_tokens' : 'max_tokens';
    }

    /**
     * EmDash `anthropicParams`, with `betas` sent as the `anthropic-beta` header, as the SDK sends it.
     *
     * @param  string  $model   The model asked.
     * @param  Request $request The request.
     * @return array{body: array<string, mixed>, betas: list<string>}
     */
    public static function anthropicParams(string $model, array $request): array
    {
        $own = AiSettings::DEFAULT_MODEL === $model;
        $format = ['format' => ['type' => 'json_schema', 'schema' => $request['schema']]];
        $body = [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $request['system'],
            'messages' => [['role' => 'user', 'content' => $request['user']]],
            'output_config' => $own ? $format + ['effort' => 'low'] : $format,
        ];
        if ($own) {
            $body['fallbacks'] = 'default';
        }

        return ['body' => $body, 'betas' => $own ? [self::FALLBACK_BETA] : []];
    }

    public function call(array $ai, array $request): array
    {
        $anthropic = 'anthropic' === $ai['provider'];
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $ai['key'],
        ];
        if ($anthropic) {
            $params = self::anthropicParams($ai['model'], $request);
            $headers['anthropic-version'] = self::ANTHROPIC_VERSION;
            if ([] !== $params['betas']) {
                $headers['anthropic-beta'] = implode(',', $params['betas']);
            }
            $url = $ai['baseUrl'] . '/messages';
            $body = $params['body'];
        } else {
            $url = $ai['baseUrl'] . '/chat/completions';
            $body = [
                'model' => $ai['model'],
                'messages' => [
                    ['role' => 'system', 'content' => $request['system']],
                    ['role' => 'user', 'content' => $request['user']],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => ['name' => self::SCHEMA_NAME, 'strict' => true, 'schema' => $request['schema']],
                ],
                self::tokenField($ai['baseUrl']) => self::MAX_TOKENS,
            ];
        }

        $response = wp_remote_request($url, [
            'method' => 'POST',
            'headers' => $headers,
            'body' => (string) wp_json_encode($body),
            'timeout' => $request['timeoutMs'] / 1000,
            'redirection' => 0,
            'limit_response_size' => self::RESPONSE_MAX_BYTES + 1,
        ]);
        if ($response instanceof WP_Error) {
            return ['ok' => false, 'code' => self::transportCode($response)];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status > 299) {
            return ['ok' => false, 'code' => self::codeForStatus($status), 'status' => $status];
        }
        $text = (string) wp_remote_retrieve_body($response);
        if (strlen($text) > self::RESPONSE_MAX_BYTES) {
            return ['ok' => false, 'code' => 'ai_invalid_output', 'status' => $status];
        }
        $decoded = self::decode($text);
        if (! $decoded['ok']) {
            return ['ok' => false, 'code' => 'ai_invalid_output', 'status' => $status];
        }

        return $anthropic
            ? self::readMessage($decoded['value'])
            : self::readCompletion($decoded['value'], $ai['model'], $status);
    }

    /**
     * EmDash `readMessage`: `stop_reason` first; after a fallback block only the text that follows it.
     *
     * @return Outcome
     */
    public static function readMessage(mixed $message): array
    {
        $fail = static fn (string $code): array => ['ok' => false, 'code' => $code, 'status' => 200];
        if (! $message instanceof stdClass) {
            return $fail('ai_invalid_output');
        }
        $stop = $message->stop_reason ?? null;
        if ('refusal' === $stop) {
            return $fail('ai_refused');
        }
        if ('max_tokens' === $stop || 'model_context_window_exceeded' === $stop) {
            return $fail('ai_truncated');
        }
        if ('end_turn' !== $stop) {
            return $fail('ai_invalid_output');
        }
        $blocks = $message->content ?? null;
        if (! is_array($blocks)) {
            return $fail('ai_invalid_output');
        }
        $last = -1;
        foreach ($blocks as $i => $block) {
            if ($block instanceof stdClass && 'fallback' === ($block->type ?? null)) {
                $last = $i;
            }
        }
        $text = '';
        foreach (array_slice($blocks, $last + 1) as $block) {
            if ($block instanceof stdClass && 'text' === ($block->type ?? null) && is_string($block->text ?? null)) {
                $text .= $block->text;
            }
        }
        $decoded = self::decode($text);
        if (! $decoded['ok']) {
            return $fail('ai_invalid_output');
        }
        $usage = $message->usage ?? null;
        $usage = $usage instanceof stdClass ? $usage : new stdClass();
        $model = $message->model ?? null;

        return [
            'ok' => true,
            'value' => $decoded['value'],
            'model' => is_string($model) ? $model : '',
            'status' => 200,
        ] + self::usageOf($usage->input_tokens ?? null, $usage->output_tokens ?? null);
    }

    /**
     * EmDash `readCompletion`: the envelope checked, nothing repaired.
     *
     * @return Outcome
     */
    public static function readCompletion(mixed $body, string $model, int $status): array
    {
        $fail = static fn (string $code): array => ['ok' => false, 'code' => $code, 'status' => $status];
        $choices = $body instanceof stdClass ? ($body->choices ?? null) : null;
        if (! is_array($choices) || [] === $choices) {
            return $fail('ai_invalid_output');
        }
        foreach ($choices as $choice) {
            if (! self::isChoice($choice)) {
                return $fail('ai_invalid_output');
            }
        }
        /** @var stdClass $choice */
        $choice = $choices[0];
        /** @var stdClass $message */
        $message = $choice->message;
        $refusal = $message->refusal ?? null;
        if ((is_string($refusal) && '' !== $refusal) || 'content_filter' === $choice->finish_reason) {
            return $fail('ai_refused');
        }
        if ('length' === $choice->finish_reason) {
            return $fail('ai_truncated');
        }
        if (! is_string($message->content)) {
            return $fail('ai_invalid_output');
        }
        $decoded = self::decode($message->content);
        if (! $decoded['ok']) {
            return $fail('ai_invalid_output');
        }
        $usage = $body->usage ?? null;
        $usage = $usage instanceof stdClass ? $usage : new stdClass();

        return ['ok' => true, 'value' => $decoded['value'], 'model' => $model, 'status' => $status]
            + self::usageOf($usage->prompt_tokens ?? null, $usage->completion_tokens ?? null);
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
     * Token counts, kept only when both are safe non-negative integers.
     *
     * @return array{usage?: array{input: int, output: int}}
     */
    private static function usageOf(mixed $input, mixed $output): array
    {
        $count = static fn (mixed $n): bool => (is_int($n) && $n >= 0 && $n <= 9007199254740991)
            || (is_float($n) && $n >= 0 && $n <= 9007199254740991 && floor($n) === $n);
        if (! $count($input) || ! $count($output)) {
            return [];
        }

        return ['usage' => ['input' => (int) $input, 'output' => (int) $output]];
    }

    /** A choice as EmDash's envelope reads it: `message.content` text or null, `finish_reason` text or null. */
    private static function isChoice(mixed $choice): bool
    {
        if (! $choice instanceof stdClass || ! property_exists($choice, 'finish_reason')) {
            return false;
        }
        $message = $choice->message ?? null;
        if (! $message instanceof stdClass || ! property_exists($message, 'content')) {
            return false;
        }
        $refusal = property_exists($message, 'refusal') ? $message->refusal : null;

        return (null === $message->content || is_string($message->content))
            && (null === $refusal || is_string($refusal))
            && (null === $choice->finish_reason || is_string($choice->finish_reason));
    }

    /** A transport failure: a timeout, or the provider unreachable. The error's own text is never kept. */
    private static function transportCode(WP_Error $error): string
    {
        $message = strtolower($error->get_error_message());

        return str_contains($message, 'timed out') || str_contains($message, 'curl error 28')
            ? 'ai_timeout'
            : 'ai_provider_error';
    }
}
