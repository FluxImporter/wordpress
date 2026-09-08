<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\JsonAnswer;
use PHPUnit\Framework\TestCase;

final class JsonAnswerTest extends TestCase
{
    public function test_parses_a_bare_object(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse(' {"a": 1} '));
    }

    public function test_strips_a_code_fence(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse("```json\n{\"a\": 1}\n```"));
        self::assertSame(['a' => 1], JsonAnswer::parse("```\n{\"a\": 1}\n```"));
    }

    public function test_tolerates_prose_around_the_object(): void
    {
        self::assertSame(['a' => 1], JsonAnswer::parse("Here is the mapping:\n{\"a\": 1}\nLet me know."));
    }

    public function test_rejects_lists_scalars_and_garbage(): void
    {
        foreach (['[1,2]', '"text"', '42', 'not json at all', ''] as $bad) {
            try {
                JsonAnswer::parse($bad);
                self::fail('expected AiBadResponseException for ' . $bad);
            } catch (AiBadResponseException $e) {
                self::assertStringContainsString('JSON object', $e->getMessage());
            }
        }
    }
}
