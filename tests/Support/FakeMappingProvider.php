<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Ai\MappingProviderInterface;

/**
 * A provider that answers with a set outcome and keeps every request, for the unit suite: no network call.
 *
 * @phpstan-import-type Outcome from MappingProviderInterface
 */
final class FakeMappingProvider implements MappingProviderInterface
{
    /** @var list<array{ai: array<string, string>, request: array<string, mixed>}> */
    public array $calls = [];

    /**
     * @param Outcome $outcome
     */
    public function __construct(private array $outcome)
    {
    }

    /**
     * A provider that answers `$reply` (an object, decoded as `JSON.parse` reads it).
     */
    public static function replying(mixed $reply, string $model = 'claude-opus-5-5'): self
    {
        $value = json_decode((string) json_encode($reply), false);

        return new self(['ok' => true, 'value' => $value, 'model' => $model, 'status' => 200]);
    }

    public function call(array $ai, array $request): array
    {
        $this->calls[] = ['ai' => $ai, 'request' => $request];

        return $this->outcome;
    }
}
