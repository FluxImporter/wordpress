<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\StructuredCompletion;
use FluxImporter\Tests\Support\FakeAiClient;
use PHPUnit\Framework\TestCase;

final class StructuredCompletionTest extends TestCase
{
    public function test_returns_the_parsed_object_on_the_first_try(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['{"x": 1}'];

        self::assertSame(['x' => 1], (new StructuredCompletion($client))->ask('s', 'u'));
        self::assertCount(1, $client->calls);
    }

    public function test_re_asks_exactly_once_with_the_previous_answer_quoted(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['Sure! Let me think about that.', '{"x": 2}'];

        self::assertSame(['x' => 2], (new StructuredCompletion($client))->ask('s', 'u'));
        self::assertCount(2, $client->calls);
        self::assertSame('s', $client->calls[1]['system']);
        self::assertStringStartsWith('u', $client->calls[1]['user']);
        self::assertStringContainsString(StructuredCompletion::RETRY_INSTRUCTION, $client->calls[1]['user']);
        self::assertStringContainsString('Sure! Let me think about that.', $client->calls[1]['user']);
    }

    public function test_a_second_bad_answer_fails(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['nope', 'still nope'];

        $this->expectException(AiBadResponseException::class);
        (new StructuredCompletion($client))->ask('s', 'u');
        self::assertCount(2, $client->calls);
    }
}
