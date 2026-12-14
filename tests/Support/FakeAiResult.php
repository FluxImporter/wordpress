<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * A stand-in for the AI Client's `GenerativeAiResult`: the methods `MappingProvider::read()` uses.
 */
final class FakeAiResult
{
    public function __construct(
        private readonly ?string $text,
        private readonly string $finish = 'stop',
        private readonly string $model = 'fake-model',
        private readonly int $input = 10,
        private readonly int $output = 5
    ) {
    }

    /**
     * A result whose text is `$reply` as JSON.
     */
    public static function json(mixed $reply, string $model = 'fake-model'): self
    {
        return new self((string) json_encode($reply), 'stop', $model);
    }

    /**
     * @return list<object>
     */
    public function getCandidates(): array
    {
        $finish = $this->finish;

        return [new class ($finish) {
            public function __construct(private readonly string $finish)
            {
            }

            public function getFinishReason(): string
            {
                return $this->finish;
            }
        }];
    }

    public function toText(): string
    {
        if (null === $this->text) {
            throw new \RuntimeException('No text content found in first candidate');
        }

        return $this->text;
    }

    public function getModelMetadata(): object
    {
        $model = $this->model;

        return new class ($model) {
            public function __construct(private readonly string $model)
            {
            }

            public function getId(): string
            {
                return $this->model;
            }
        };
    }

    public function getTokenUsage(): object
    {
        $input = $this->input;
        $output = $this->output;

        return new class ($input, $output) {
            public function __construct(private readonly int $input, private readonly int $output)
            {
            }

            public function getPromptTokens(): int
            {
                return $this->input;
            }

            public function getCompletionTokens(): int
            {
                return $this->output;
            }
        };
    }
}
