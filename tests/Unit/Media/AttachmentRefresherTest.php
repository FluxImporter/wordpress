<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\RefreshesAttachments;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The per-job refresh of expiring attachment links (template-format.md §12.2, Wave 3; EmDash's `cachedRefresher`):
 * the job's source provider is asked once per `refresh` reference, at most `MAX` times per job, and anything but a
 * fresh link is null.
 */
final class AttachmentRefresherTest extends TestCase
{
    public function test_the_contract_values(): void
    {
        self::assertSame(1000, AttachmentRefresher::MAX);
        self::assertSame(300, AttachmentRefresher::LEAD_SECONDS);
        self::assertSame([400, 401, 403, 404, 410], AttachmentRefresher::STATUSES);
    }

    public function test_asks_the_provider_with_the_sources_config_and_secrets(): void
    {
        $provider = self::provider(static fn (string $ref): array => ['url' => 'https://files.test/' . $ref, 'expiresAt' => '2026-12-01T13:00:00.000Z']);
        $refresher = AttachmentRefresher::forJob($provider, ['dataSource' => 'ds1'], ['token' => 'secret_x']);

        self::assertTrue($refresher->active());
        self::assertSame(
            ['url' => 'https://files.test/block:b1', 'expiresAt' => '2026-12-01T13:00:00.000Z'],
            $refresher->refresh('block:b1'),
        );
        self::assertSame([[['dataSource' => 'ds1'], ['token' => 'secret_x'], 'block:b1']], $provider->calls);
    }

    public function test_caches_refreshes_by_ref_and_stops_after_max(): void
    {
        $provider = self::provider(static fn (string $ref): array => ['url' => 'https://files.test/' . $ref]);
        $refresher = AttachmentRefresher::forJob($provider, [], []);

        for ($i = 0; $i < AttachmentRefresher::MAX; ++$i) {
            self::assertSame(['url' => 'https://files.test/r' . $i], $refresher->refresh('r' . $i));
        }
        self::assertSame(['url' => 'https://files.test/r7'], $refresher->refresh('r7'), 'a cached ref costs nothing');
        self::assertCount(AttachmentRefresher::MAX, $provider->calls);
        self::assertSame(AttachmentRefresher::MAX, $refresher->made());

        self::assertNull($refresher->refresh('r' . AttachmentRefresher::MAX), 'the 1001st is refused');
        self::assertCount(AttachmentRefresher::MAX, $provider->calls, 'without a call');
    }

    public function test_the_count_carries_across_the_steps_of_a_job(): void
    {
        $provider = self::provider(static fn (string $ref): array => ['url' => 'https://files.test/' . $ref]);

        $refresher = AttachmentRefresher::forJob($provider, [], [], AttachmentRefresher::MAX - 1);

        self::assertSame(['url' => 'https://files.test/a'], $refresher->refresh('a'));
        self::assertNull($refresher->refresh('b'));
        self::assertSame(AttachmentRefresher::MAX, $refresher->made());
        self::assertCount(1, $provider->calls);
    }

    public function test_a_null_answer_is_cached_too(): void
    {
        $provider = self::provider(static fn (string $ref): ?array => null);
        $refresher = AttachmentRefresher::forJob($provider, [], []);

        self::assertNull($refresher->refresh('gone'));
        self::assertNull($refresher->refresh('gone'));
        self::assertCount(1, $provider->calls, 'no refresh is made twice for one attachment');
    }

    public function test_a_thrown_error_or_a_malformed_answer_is_null(): void
    {
        $answers = [
            static fn (): array => throw new RuntimeException('licence inactive'),
            static fn (): array => ['url' => ''],
            static fn (): array => ['url' => 7],
            static fn (): array => [],
        ];
        foreach ($answers as $i => $answer) {
            $refresher = AttachmentRefresher::forJob(self::provider($answer), [], []);
            self::assertNull($refresher->refresh('r'), (string) $i);
        }
        $odd = AttachmentRefresher::forJob(self::provider(static fn (): array => ['url' => 'https://f.test/a', 'expiresAt' => 5]), [], []);
        self::assertSame(['url' => 'https://f.test/a'], $odd->refresh('r'), 'an expiresAt that is not text is left out');
    }

    public function test_without_a_provider_or_one_that_cannot_refresh_nothing_is_asked(): void
    {
        $none = AttachmentRefresher::forJob(null, [], []);
        self::assertFalse($none->active());
        self::assertNull($none->refresh('block:b1'));
        self::assertSame(0, $none->made());

        $plain = new class implements SourceProviderInterface {
            public function kind(): string
            {
                return 'plain';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return FetchStepResult::more([]);
            }
        };
        $refresher = AttachmentRefresher::forJob($plain, [], []);
        self::assertFalse($refresher->active());
        self::assertNull($refresher->refresh('block:b1'));
    }

    /**
     * A provider that refreshes with `$answer` and records each call.
     *
     * @param \Closure(string): (array<string, mixed>|null) $answer
     */
    private static function provider(\Closure $answer): SourceProviderInterface&RefreshesAttachments
    {
        return new class ($answer) implements SourceProviderInterface, RefreshesAttachments {
            /** @var list<array{array<string, mixed>, array<string, string>, string}> */
            public array $calls = [];

            /**
             * @param \Closure(string): (array<string, mixed>|null) $answer
             */
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function kind(): string
            {
                return 'refreshing';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return FetchStepResult::more([]);
            }

            public function refreshAttachment(array $config, array $secrets, string $refresh): ?array
            {
                $this->calls[] = [$config, $secrets, $refresh];
                /** @var array{url: string, expiresAt?: string}|null */
                return ($this->answer)($refresh);
            }
        };
    }
}
