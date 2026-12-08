<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Ai\AiClientInterface;
use FluxImporter\Ai\Exceptions\AiRequestException;

final class FakeAiClient implements AiClientInterface
{
    /** @var list<string> Answers returned in order; an empty list throws like a failed request. */
    public array $answers = [];

    /** @var list<array{system: string, user: string, timeout: int|null}> */
    public array $calls = [];

    /** The fake clock, in seconds: each call moves it on by the next of `$takes`. */
    public float $now = 1_800_000_000.0;

    /** @var list<float> How long each call takes, in order; a call past the list takes no time. */
    public array $takes = [];

    /** @var list<string> */
    public array $models = [];

    public string $modelName = 'fake-model';

    public function complete(string $system, string $user, ?int $timeout = null): string
    {
        $this->calls[] = ['system' => $system, 'user' => $user, 'timeout' => $timeout];
        $this->now += (float) (array_shift($this->takes) ?? 0.0);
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
