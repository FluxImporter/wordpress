<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

/**
 * The one HTTP call every provider client makes, and the rules around it: a JSON
 * body, a 60-second timeout, and every failure turned into an AiRequestException
 * whose message carries the provider's own words with the API key redacted.
 */
abstract class AbstractHttpClient implements AiClientInterface
{
    public const TIMEOUT = 60;

    public function __construct(
        protected readonly string $baseUrl,
        protected readonly string $apiKey,
        protected readonly string $model
    ) {
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @return array<string, string> Provider-specific auth headers.
     */
    abstract protected function headers(): array;

    // phpcs:disable SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation -- param order
    /**
     * @param  string                    $method
     * @param  string                    $path
     * @param  array<string, mixed>|null $body   Encoded as JSON when given.
     * @param  int                       $timeout Seconds to wait for the answer.
     * @return array<string, mixed> The decoded response body.
     * @throws AiRequestException When the provider could not be reached, answered outside 2xx, or the body is not
     *                            valid JSON.
     */
    // phpcs:enable SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation
    protected function request(string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT): array
    {
        $args = [
            'method'  => $method,
            'headers' => array_merge(
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                $this->headers(),
            ),
            'timeout' => $timeout,
        ];
        if (null !== $body) {
            $args['body'] = (string) wp_json_encode($body);
        }

        $response = wp_remote_request(rtrim($this->baseUrl, '/') . $path, $args);
        if (is_wp_error($response)) {
            throw new AiRequestException(
                $this->redact('Could not reach the AI provider: ' . $response->get_error_message()),
            );
        }

        $code    = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $detail = is_array($decoded) ? $this->errorMessage($decoded) : '';
            throw new AiRequestException($this->redact(
                sprintf('The AI provider answered %d%s', $code, '' !== $detail ? ': ' . $detail : '.'),
            ));
        }
        if (! is_array($decoded)) {
            throw new AiRequestException('The AI provider returned a response that is not JSON.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Both providers list models as {"data": [{"id": "..."}]}.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    protected function idsFrom(array $data): array
    {
        $ids = [];
        foreach ((array) ($data['data'] ?? []) as $row) {
            if (is_array($row) && isset($row['id']) && is_string($row['id'])) {
                $ids[] = $row['id'];
            }
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function errorMessage(array $decoded): string
    {
        $error = $decoded['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }
        if (is_string($error)) {
            return $error;
        }
        return '';
    }

    private function redact(string $message): string
    {
        if ('' === $this->apiKey) {
            return $message;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- redaction variant, not a URL
        $variants = array_unique([$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)]);
        usort($variants, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return str_ireplace($variants, '***', $message);
    }
}
