<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `slugify` on decomposed (NFD) text, as EmDash gives it (`engine/template.ts` `slugify`: NFKD, then U+0300-U+036F
 * removed). The expected slugs come from that function under Node. NFD text is common in macOS exports; the shared
 * `value-cases.json` has no NFD case yet, so these are candidates for it.
 */
final class SlugifyTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cases(): array
    {
        return [
            'NFD accents'               => ["Cre\u{300}me bru\u{302}le\u{301}e", 'creme-brulee'],
            'a mark between letters'    => ["x\u{301}y", 'xy'],
            'a leading mark'            => ["\u{301}leading", 'leading'],
            'NFD and precomposed mixed' => ["\u{C5}ngstro\u{308}m Caf\u{E9}", 'angstrom-cafe'],
            'NFD n, a circled digit'    => ["n\u{303} \u{2460} Stra\u{DF}e", 'n-1-stra-e'],
            'stacked marks'             => ["e\u{327}\u{301}\u{302}z", 'ez'],
            'precomposed, unchanged'    => ["Cr\u{E8}me br\u{FB}l\u{E9}e", 'creme-brulee'],
        ];
    }

    #[DataProvider('cases')]
    public function test_slugify_matches_emdash(string $text, string $slug): void
    {
        self::assertSame($slug, ValueConverters::slugify($text));
    }
}
