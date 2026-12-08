<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiRequestException;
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

    public function test_without_a_deadline_each_attempt_uses_the_client_s_own_limit(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['nope', '{"x": 3}'];

        (new StructuredCompletion($client))->ask('s', 'u');

        self::assertSame([null, null], array_column($client->calls, 'timeout'));
    }

    public function test_a_slow_first_answer_leaves_no_time_to_ask_again(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['Sure! Let me think about that.', '{"x": 4}'];
        // The route's deadline is 105 s away; the first answer takes 85 s, leaving 20.
        $client->takes = [85.0];
        $deadline = $client->now + 105.0;
        $completion = new StructuredCompletion($client, $deadline, static fn (): float => $client->now);

        try {
            $completion->ask('s', 'u');
            self::fail('expected AiRequestException');
        } catch (AiRequestException $e) {
            self::assertSame(StructuredCompletion::NO_TIME_MESSAGE, $e->getMessage());
        }
        self::assertCount(1, $client->calls, 'no second call');
        self::assertSame(105, $client->calls[0]['timeout']);
    }

    public function test_a_fast_invalid_answer_still_gets_its_retry_within_the_time_left(): void
    {
        $client = new FakeAiClient();
        $client->answers = ['not json', '{"x": 5}'];
        $client->takes = [10.5];
        $deadline = $client->now + 105.0;

        $answer = (new StructuredCompletion($client, $deadline, static fn (): float => $client->now))->ask('s', 'u');

        self::assertSame(['x' => 5], $answer);
        self::assertSame([105, 94], array_column($client->calls, 'timeout'));
    }
}
