<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

/**
 * One mapping-suggestion call to the configured AI provider (EmDash `callProvider`). A call never throws: every
 * failure is an `ai_*` code, and nothing the provider said is kept, so an error body that echoes the key can't reach
 * an answer or a log.
 *
 * @phpstan-type Ready array{provider: string, model: string, key: string, baseUrl: string}
 * @phpstan-type Request array{system: string, user: string, schema: array<string, mixed>, timeoutMs: int}
 * @phpstan-type Outcome array{ok: true, value: mixed, model: string, status: int,
 *     usage?: array{input: int, output: int}}|array{ok: false, code: string, status?: int}
 */
interface MappingProviderInterface
{
    /**
     * @param  Ready   $ai
     * @param  Request $request
     * @return Outcome
     */
    public function call(array $ai, array $request): array;
}
