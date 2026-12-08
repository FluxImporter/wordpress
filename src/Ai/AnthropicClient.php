<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

/**
 * Test connection and Detect with AI against Anthropic. Current models think by default, so the answer is the first
 * `text` block, never `content[0]`, and thinking tokens count against `max_tokens`. No sampling parameter is sent:
 * the API version (`AnthropicAuth::VERSION`) refuses them.
 */
final class AnthropicClient extends AbstractHttpClient
{
    public const API_VERSION = AnthropicAuth::VERSION;
    public const MAX_TOKENS  = 16000;

    /** A call that may think for a while: EmDash's longest suggestion timeout. */
    public const COMPLETE_TIMEOUT = 90;

    public function complete(string $system, string $user, ?int $timeout = null): string
    {
        $wait = null === $timeout ? self::COMPLETE_TIMEOUT : max(1, min(self::COMPLETE_TIMEOUT, $timeout));
        $data = $this->request('POST', '/messages', [
            'model'      => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'system'     => $system,
            'messages'   => [['role' => 'user', 'content' => $user]],
        ], $wait);
        if ('refusal' === ($data['stop_reason'] ?? null)) {
            throw new AiRequestException('The AI provider declined to answer.');
        }
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (is_array($block) && 'text' === ($block['type'] ?? null) && is_string($block['text'] ?? null)) {
                return $block['text'];
            }
        }
        throw new AiRequestException('The AI provider returned no text.');
    }

    public function listModels(): array
    {
        return $this->idsFrom($this->request('GET', '/models'));
    }

    protected function headers(): array
    {
        return AnthropicAuth::headers($this->apiKey);
    }
}
