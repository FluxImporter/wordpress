<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Ai\AiClientInterface;
use FluxImporter\Ai\Exceptions\AiRequestException;

final class FakeAiClient implements AiClientInterface
{
    /** @var list<string> Answers returned in order; an empty list throws like a failed request. */
    public array $answers = [];

    /** @var list<array{system: string, user: string}> */
    public array $calls = [];

    /** @var list<string> */
    public array $models = [];

    public string $modelName = 'fake-model';

    public function complete(string $system, string $user): string
    {
        $this->calls[] = ['system' => $system, 'user' => $user];
        if ([] === $this->answers) {
            throw new AiRequestException('The AI provider answered 500.');
        }
        return (string) array_shift($this->answers);
    }

    public function listModels(): array
    {
        return $this->models;
    }

    public function model(): string
    {
        return $this->modelName;
    }
}
