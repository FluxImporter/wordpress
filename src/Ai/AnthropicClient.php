<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

final class AnthropicClient extends AbstractHttpClient
{
    public const API_VERSION = '2023-06-01';
    public const MAX_TOKENS  = 2048;

    public function complete(string $system, string $user): string
    {
        $data = $this->request('POST', '/messages', [
            'model'       => $this->model,
            'max_tokens'  => self::MAX_TOKENS,
            'temperature' => 0.2,
            'system'      => $system,
            'messages'    => [['role' => 'user', 'content' => $user]],
        ]);
        $text = $data['content'][0]['text'] ?? null;
        if (! is_string($text)) {
            throw new AiRequestException('The AI provider returned no message content.');
        }
        return $text;
    }

    public function listModels(): array
    {
        return $this->idsFrom($this->request('GET', '/models'));
    }

    protected function headers(): array
    {
        return ['x-api-key' => $this->apiKey, 'anthropic-version' => self::API_VERSION];
    }
}
