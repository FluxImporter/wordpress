<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\JsonValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Every case of `tests/Fixtures/shared/jsonata-cases.json` (the EmDash engine's outputs) gives the
 * same outcome here, with `spikes/jsonata/run.php`'s rules: a value matches as JSON (an empty
 * object is not an empty array), no result matches no result, and an expected error matches an
 * error with the same JSONata code, or with the same text when EmDash's message is its own (a
 * template policy). The cases listed below differ on purpose; each must still differ, so a fix
 * removes its entry.
 *
 * @expected-difference c546 An object keyed exactly "0" to "n-1" is decoded by PHP to a list, so the plugin reads it as an array ($type differs); listed in the fixtures README as a known platform difference.
 * @expected-difference c547 An object keyed exactly "0" to "n-1" is decoded by PHP to a list, so the plugin reads it as an array ($count differs); listed in the fixtures README as a known platform difference.
 * @expected-difference c548 An object keyed exactly "0" to "n-1" is decoded by PHP to a list, so the plugin reads it as an array ($string differs); listed in the fixtures README as a known platform difference.
 * @expected-difference c549 An object keyed exactly "0" to "n-1" is decoded by PHP to a list, so the plugin reads it as an array (o.`0` differs); listed in the fixtures README as a known platform difference.
 */
final class SharedCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/jsonata-cases.json';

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
        foreach ($cases as $case) {
            $rows[$case['id'] . ' ' . $case['expr']] = [$case];
        }

        return $rows;
    }

    /**
     * @return array<string, string> case id => reason
     */
    private static function expectedDifferences(): array
    {
        $doc = (string) (new ReflectionClass(self::class))->getDocComment();
        preg_match_all('/@expected-difference (c\d+) (.+)$/m', $doc, $matches, PREG_SET_ORDER);

        $differences = [];
        foreach ($matches as $match) {
            $differences[$match[1]] = trim($match[2]);
        }

        return $differences;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(593, self::cases());
    }

    public function test_expected_differences_name_real_cases(): void
    {
        $ids = array_map(static fn (array $row): string => $row[0]['id'], self::cases());

        foreach (array_keys(self::expectedDifferences()) as $id) {
            self::assertContains($id, $ids);
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_shared_case(array $case): void
    {
        $mismatch = $this->mismatch($case);
        $difference = self::expectedDifferences()[$case['id']] ?? null;

        if (null !== $difference) {
            self::assertNotNull($mismatch, "{$case['id']} now matches EmDash: remove its @expected-difference");

            return;
        }

        self::assertNull($mismatch, (string) $mismatch);
    }

    /**
     * Why PHP's outcome differs from EmDash's, or null when it doesn't.
     *
     * @param array<string, mixed> $case
     */
    private function mismatch(array $case): ?string
    {
        $expected = $case['expected'];
        $compiled = (new ExpressionCompiler())->compile($case['expr']);

        if ('compile_error' === $expected['status']) {
            if (! is_string($compiled)) {
                return "expected a compile problem like '{$expected['message']}', but it compiled";
            }

            return $this->sameFailure($expected['message'], $compiled) ? null
                : "expected the problem '{$expected['message']}', got '{$compiled}'";
        }

        if (! $compiled instanceof CompiledExpression) {
            return "expected it to compile, got the problem '{$compiled}'";
        }

        $result = $compiled->evaluate($case['input']);

        if ('error' === $expected['status']) {
            if ($result->ok) {
                return "expected the failure '{$expected['message']}', got " . $this->describe($result->undefined, $result->value);
            }

            return $this->sameFailure($expected['message'], $result->message) ? null
                : "expected the failure '{$expected['message']}', got '{$result->message}'";
        }

        if (! $result->ok) {
            return "expected a result, got the failure '{$result->message}'";
        }

        $wantUndefined = (bool) ($expected['undefined'] ?? false);
        $want = $this->describe($wantUndefined, $expected['value'] ?? null);
        $got = $this->describe($result->undefined, $result->value);

        return $want === $got ? null : "expected {$want}, got {$got}";
    }

    private function describe(bool $undefined, mixed $value): string
    {
        return $undefined ? 'no result' : JsonValue::encode($value);
    }

    /**
     * EmDash's JSONata failures match by code; its own messages (template policies) match as text.
     */
    private function sameFailure(string $expected, string $actual): bool
    {
        if (1 === preg_match('/^JSONata ([A-Z]\d{4})\b/', $expected, $want)) {
            return 1 === preg_match('/^JSONata ([A-Z]\d{4})\b/', $actual, $got) && $want[1] === $got[1];
        }

        return $expected === $actual;
    }
}
