<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\AiSettings;
use FluxImporter\Ai\MappingProvider;
use FluxImporter\Ai\SuggestPayload;
use FluxImporter\Ai\SuggestReply;
use FluxImporter\Expressions\JsonValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared cases `ai-suggest-cases.json` (emdash `plugin/ai/*`): what a mapping suggestion sends a provider and how
 * its answer is read, case for case as EmDash does it.
 */
final class SuggestParityTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $assoc = null;

    private static ?object $objects = null;

    private static mixed $js = null;

    private static function text(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/shared/ai-suggest-cases.json');
    }

    /**
     * The file with objects as arrays.
     *
     * @return array<string, mixed>
     */
    private static function assoc(): array
    {
        return self::$assoc ??= (array) json_decode(self::text(), true);
    }

    /** The file with objects as `stdClass`, as a provider's answer is decoded. */
    private static function objects(): object
    {
        return self::$objects ??= (object) json_decode(self::text(), false);
    }

    /** The file as the engine reads records: `{}` kept apart from `[]`. */
    private static function js(): mixed
    {
        return self::$js ??= JsonValue::decode(self::text());
    }

    /**
     * Objects as arrays, for comparing.
     */
    private static function plain(mixed $value): mixed
    {
        return json_decode((string) json_encode($value), true);
    }

    public function test_the_prompt_and_schema_are_emdash_s(): void
    {
        $file = self::assoc();

        self::assertSame($file['system'], SuggestReply::SYSTEM_PROMPT);
        self::assertSame($file['schema'], SuggestReply::schema());
        self::assertSame($file['payloadMaxBytes'], SuggestPayload::PAYLOAD_MAX_BYTES);
        self::assertSame($file['maxTokens'], MappingProvider::MAX_TOKENS);
        self::assertSame($file['defaultModel'], AiSettings::DEFAULT_MODEL);
        self::assertSame($file['fallbackBeta'], MappingProvider::FALLBACK_BETA);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function payloads(): iterable
    {
        foreach (self::assoc()['payloads'] as $i => $case) {
            yield (string) $case['name'] => [(int) $i];
        }
    }

    #[DataProvider('payloads')]
    public function test_payload_matches_emdash(int $i): void
    {
        /** @var array<string, mixed> $case */
        $case = self::assoc()['payloads'][$i];
        /** @var array<string, mixed> $js */
        $js = self::js();
        $rows = [];
        foreach ($js['payloads'][$i]['sample']['rows'] as $row) {
            $rows[] = is_array($row) ? $row : [];
        }

        $built = SuggestPayload::build(
            $case['collection'],
            $case['fields'],
            ['format' => $case['sample']['format'], 'keys' => $case['sample']['keys'], 'rows' => $rows],
            $case['keys'],
        );

        $expected = $case['expected'];
        self::assertSame($expected['ok'], $built['ok']);
        self::assertSame($expected['steps'], $built['steps']);
        self::assertSame($expected['warnings'], $built['warnings']);
        if (! $built['ok']) {
            return;
        }
        self::assertSame($expected['user'], SuggestPayload::userMessage($built['data']));
        self::assertSame($expected['sent'], $built['sent']);
        self::assertSame($expected['fieldsSent'], array_column($built['fieldsSent'], 'slug'));
        self::assertSame($expected['keysSent'], $built['keysSent']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function replies(): iterable
    {
        foreach (self::assoc()['replies']['cases'] as $i => $case) {
            yield (string) $case['name'] => [(int) $i];
        }
    }

    #[DataProvider('replies')]
    public function test_reply_matches_emdash(int $i): void
    {
        $file = self::assoc()['replies'];
        $case = $file['cases'][$i];
        $reply = self::objects()->replies->cases[$i]->reply;

        $validated = SuggestReply::validate(
            $reply,
            $file['fields'],
            $file['keys'],
            ['format' => $file['sample']['format'], 'keys' => $file['sample']['keys'], 'rows' => $file['sample']['rows']],
            $case['context']['keyColumn'],
            $case['context']['keepKey'],
            $case['context']['keepSlug'],
        );

        self::assertSame($case['expected'], $validated);
    }

    public function test_anthropic_request_matches_emdash(): void
    {
        $request = [
            'system' => SuggestReply::SYSTEM_PROMPT,
            'user' => "<import_data>\n{}\n</import_data>",
            'schema' => SuggestReply::schema(),
            'timeoutMs' => 20000,
        ];
        foreach (self::assoc()['anthropic']['params'] as $case) {
            $expected = $case['params'];
            $betas = $expected['betas'] ?? [];
            unset($expected['betas']);

            $params = MappingProvider::anthropicParams($case['model'], $request);

            self::assertSame($expected, $params['body'], $case['model']);
            self::assertSame($betas, $params['betas'], $case['model']);
        }
    }

    public function test_anthropic_envelopes_read_as_emdash_reads_them(): void
    {
        foreach (self::objects()->anthropic->messages as $i => $case) {
            $expected = self::assoc()['anthropic']['messages'][$i]['outcome'];

            self::assertSame($expected, self::plain(MappingProvider::readMessage($case->body)), $case->name);
        }
    }

    public function test_openai_envelopes_read_as_emdash_reads_them(): void
    {
        foreach (self::objects()->openai->completions as $i => $case) {
            $expected = self::assoc()['openai']['completions'][$i]['outcome'];

            self::assertSame(
                $expected,
                self::plain(MappingProvider::readCompletion($case->body, 'model-x', 200)),
                $case->name,
            );
        }
        foreach (self::assoc()['openai']['tokenField'] as $case) {
            self::assertSame($case['field'], MappingProvider::tokenField($case['baseUrl']), $case['baseUrl']);
        }
    }

    public function test_timeouts_and_status_codes_are_emdash_s(): void
    {
        foreach (self::assoc()['timeouts'] as $case) {
            self::assertSame($case['ms'], MappingProvider::timeoutMs($case['fields']));
        }
        foreach (self::assoc()['statuses'] as $case) {
            self::assertSame($case['code'], MappingProvider::codeForStatus($case['status']), (string) $case['status']);
        }
    }
}
