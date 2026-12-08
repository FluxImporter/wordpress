<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiRequestException;

final class OpenAiClient extends AbstractHttpClient
{
    public function complete(string $system, string $user, ?int $timeout = null): string
    {
        $wait = null === $timeout ? self::TIMEOUT : max(1, min(self::TIMEOUT, $timeout));
        $data = $this->request('POST', '/chat/completions', [
            'model'       => $this->model,
            'temperature' => 0.2,
            'max_tokens'  => 2048,
            'messages'    => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ], $wait);
        $text = $data['choices'][0]['message']['content'] ?? null;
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
        return ['Authorization' => 'Bearer ' . $this->apiKey];
    }
}
