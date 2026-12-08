<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\SuggestMapper;
use PHPUnit\Framework\TestCase;

final class SuggestMapperTest extends TestCase
{
    /**
     * @param list<string|null> $values
     * @return array<string, mixed>|null
     */
    private static function map(string $type, array $values): ?array
    {
        $rows = array_map(static fn (?string $v): array => null === $v ? [] : ['k' => $v], $values);

        return SuggestMapper::mapping(
            ['slug' => 'f', 'label' => 'F', 'type' => $type, 'required' => false],
            'k',
            ['format' => 'csv', 'keys' => ['k'], 'rows' => $rows],
        );
    }

    public function test_numbers_take_the_first_separators_that_read_every_value(): void
    {
        self::assertSame(['type' => 'number', 'from' => 'k'], self::map('integer', ['1', '2.5']));
        self::assertSame(['type' => 'number', 'from' => 'k', 'thousands' => ','], self::map('number', ['1,234', '12']));
        self::assertSame(
            ['type' => 'number', 'from' => 'k', 'decimal' => ',', 'thousands' => '.'],
            self::map('number', ['1.234,50', '12,00']),
        );
    }

    public function test_dates_take_a_format_unless_day_and_month_first_both_read(): void
    {
        self::assertSame(['type' => 'date', 'from' => 'k'], self::map('datetime', ['2024-03-01', null, '']));
        self::assertSame(['type' => 'date', 'from' => 'k', 'format' => 'dd/MM/yyyy'], self::map('datetime', ['15/04/2024']));
        self::assertSame(['type' => 'date', 'from' => 'k'], self::map('datetime', ['03/04/2024']));
        self::assertSame(['type' => 'date', 'from' => 'k', 'format' => 'unix'], self::map('datetime', ['1700000000']));
    }

    public function test_portable_text_is_html_when_a_value_holds_a_tag(): void
    {
        self::assertSame('html', self::map('portableText', ['<p>Hi</p>'])['format'] ?? null);
        self::assertSame('text', self::map('portableText', ['1 < 2'])['format'] ?? null);
    }

    public function test_only_emdash_s_mapped_types_map(): void
    {
        self::assertSame('text', SuggestMapper::mappingTypeOf('url'));
        self::assertSame('image', SuggestMapper::mappingTypeOf('image'));
        self::assertNull(SuggestMapper::mappingTypeOf('reference'));
        self::assertNull(SuggestMapper::mappingTypeOf('select'), 'WordPress has no option fields');
        self::assertNull(self::map('repeater', ['x']));
    }
}
