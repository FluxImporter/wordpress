<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of `tests/Fixtures/shared/value-cases.json` (EmDash's `fieldConverter`) converts to the same value, or
 * fails with the same code, here. Values compare as JavaScript writes them, so 1500 and 1500.0 are the same number.
 */
final class ValueCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/value-cases.json';

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $json = file_get_contents(self::FIXTURE);
        self::assertIsString($json);
        $cases = JsonValue::decode($json);
        self::assertIsArray($cases);

        $rows = [];
        foreach ($cases as $i => $case) {
            $label = sprintf('%03d %s %s', $i, $case['mapping']['type'], JsonValue::encode($case['input'] ?? null));
            $rows[$label] = [$case];
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(181, self::cases());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_value_case(array $case): void
    {
        /** @var array<string, mixed> $mapping */
        $mapping = $case['mapping'];
        /** @var array<string, mixed>|null $target */
        $target = $case['target'] ?? null;
        $convert = ValueConverters::forMapping($mapping, $target, (string) ($case['siteTimezone'] ?? 'UTC'));

        $result = $convert($case['input'] ?? null);

        if (array_key_exists('error', $case)) {
            self::assertFalse($result['ok'], 'Expected an error, got ' . JsonValue::encode($result['value'] ?? null));
            self::assertSame($case['error']['code'], $result['code'], (string) ($result['message'] ?? ''));
            return;
        }
        self::assertTrue($result['ok'], ($result['code'] ?? '') . ': ' . ($result['message'] ?? ''));
        self::assertSame(JsonValue::encode($case['output']), JsonValue::encode($result['value']));
    }
}
