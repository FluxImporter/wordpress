<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use FluxImporter\Sources\Provider\FetchLimits;
use FluxImporter\Sources\Provider\FetchOutcome;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use PHPUnit\Framework\TestCase;

/**
 * The fetch value types: `LastFetch`, `FetchLimits`, `FetchStepResult`, `FetchOutcome` and `ProviderError`.
 */
final class LastFetchTest extends TestCase
{
    public function test_warnings_round_trip_and_a_result_keeps_them_with_its_pin(): void
    {
        // connectors.md D49.
        $fetch = new LastFetch('2026-12-01T10:00:00.250Z', 200, null, null, str_repeat('a', 64), 1, 'x', warnings: ['w']);
        self::assertSame(['w'], $fetch->toArray()['warnings']);
        self::assertEquals($fetch, LastFetch::fromArray(json_decode((string) json_encode($fetch->toArray()), true)));
        self::assertNull($fetch->with(['warnings' => null])->warnings);
        self::assertNull(LastFetch::fromArray(['warnings' => 'w'] + $fetch->toArray())?->warnings);

        $result = FetchStepResult::changed($fetch)->withWarnings(['a'])->withPin(['hostKey' => 'k']);
        self::assertSame(['a'], $result->warnings);
        self::assertSame(['hostKey' => 'k'], $result->pin);
        self::assertSame([], FetchStepResult::more([])->warnings);
    }

    public function test_each_shared_fixture_s_warnings_pass_the_channel_unchanged(): void
    {
        // The fixtures' expected.warnings.json (connectors README, D49): kept as given, in order, within the limits.
        $files = glob(dirname(__DIR__, 3) . '/Fixtures/shared/connectors/*/*/expected.warnings.json') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $warnings = json_decode((string) file_get_contents($file), true);
            self::assertIsArray($warnings, $file);
            self::assertLessThanOrEqual(LastFetch::MAX_WARNINGS, count($warnings), $file);
            self::assertSame($warnings, LastFetch::warningsOf($warnings), $file);
        }
    }

    public function test_round_trips_through_its_stored_form(): void
    {
        $fetch = new LastFetch(
            '2026-12-01T10:00:00.250Z',
            200,
            '"abc"',
            null,
            str_repeat('a', 64),
            12,
            str_repeat('0', 32),
            3,
            ['path' => '/x.csv', 'size' => 12, 'mtime' => 1.5],
            contentType: 'application/jsonl',
        );

        $stored = $fetch->toArray();
        self::assertSame('application/jsonl', $stored['contentType']);
        self::assertSame('application/jsonl', $fetch->with(['status' => 304])->contentType);

        self::assertArrayNotHasKey('lastModified', $stored);
        self::assertEquals($fetch, LastFetch::fromArray(json_decode((string) json_encode($stored), true)));
        self::assertSame(304, $fetch->with(['status' => 304])->status);
        self::assertSame('"abc"', $fetch->with(['status' => 304])->etag);
        self::assertNull(LastFetch::fromArray(['at' => 'x']));
        self::assertNull(LastFetch::fromArray('nope'));
    }

    public function test_state_is_a_flat_object_of_strings_and_finite_numbers(): void
    {
        self::assertTrue(LastFetch::validState(null));
        self::assertTrue(LastFetch::validState(['a' => 'b', 'n' => 1, 'f' => 1.5]));
        self::assertFalse(LastFetch::validState(['a' => ['b']]));
        self::assertFalse(LastFetch::validState(['a' => true]));
        self::assertFalse(LastFetch::validState(['a' => INF]));
        self::assertFalse(LastFetch::validState(['x']));
    }

    public function test_iso_writes_milliseconds_in_utc(): void
    {
        self::assertSame('2023-11-14T22:13:20.500Z', LastFetch::iso(1_700_000_000.5));
    }

    public function test_limits_split_the_total_into_steps(): void
    {
        $first = new FetchLimits(100, 20.0);
        $late = new FetchLimits(100, 20.0, 110.0);

        self::assertSame(15, $first->connectSeconds);
        self::assertSame(120, $first->totalSeconds);
        self::assertSame(20.0, $first->stepBudget());
        self::assertFalse($first->lastStep());
        self::assertSame(10.0, $late->stepBudget());
        self::assertTrue($late->lastStep());
        self::assertSame(0.0, (new FetchLimits(100, 20.0, 130.0))->remainingSeconds());
    }

    public function test_step_results_and_outcomes(): void
    {
        $fetch = new LastFetch('t', 200, null, null, 'h', 1, str_repeat('f', 32));

        self::assertSame(['offset' => 3], FetchStepResult::more(['offset' => 3])->cursor);
        self::assertSame(FetchStepResult::UNCHANGED, FetchStepResult::unchanged($fetch)->kind);
        self::assertSame($fetch, FetchStepResult::changed($fetch)->fetch);
        self::assertSame(['done' => false, 'step' => 2, 'bytes' => 40], (new FetchOutcome(false, 2, 40))->toArray());
        self::assertSame(
            ['done' => true, 'step' => 1, 'changed' => true, 'stagedId' => str_repeat('f', 32), 'bytes' => 1, 'sha256' => 'h'],
            (new FetchOutcome(true, 1, 1, true, $fetch))->toArray(),
        );
    }

    public function test_provider_errors_default_to_503(): void
    {
        self::assertSame(503, (new ProviderError('FETCH_FAILED', 'x'))->httpStatus);
        self::assertSame(400, ProviderError::blocked('x')->httpStatus);
        self::assertSame(400, ProviderError::badConfig('x')->httpStatus);
        self::assertSame(413, ProviderError::tooLarge(5)->httpStatus);
        self::assertSame('The response is larger than the limit of 5 bytes', ProviderError::tooLarge(5)->getMessage());
    }
}
