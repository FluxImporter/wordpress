<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Media\HtmlTags;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `allowedTags` against EmDash, over the shared fixture `allowed-tags-cases.json` (emdash `docs/shared/fixtures/`):
 * the text and the elements `allowedTags` leaves, and the field's `removed_markup` or `unknown_markup`, are EmDash's.
 */
final class AllowedTagsCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/allowed-tags-cases.json';

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        $rows = [];
        foreach ($cases as $case) {
            self::assertIsArray($case);
            $rows[(string) $case['name']] = [$case];
        }

        return $rows;
    }

    public function test_the_fixture_has_the_cases(): void
    {
        self::assertGreaterThanOrEqual(40, count(self::cases()));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_case_matches_emdash(array $case): void
    {
        $out = (new PortableTextHtml())->convert((string) $case['input'], [
            'format' => $case['format'],
            'allowedTags' => $case['allowedTags'],
            'unknownMarkup' => $case['unknownMarkup'],
        ]);
        $expected = $case['expected'];
        self::assertIsArray($expected);
        $issues = [...$out['errors'], ...$out['warnings']];

        self::assertSame(null === $expected['issue'] ? [] : [$expected['issue']], $issues);
        if (null === $expected['text']) {
            self::assertNull($out['html'], 'the field fails, so nothing is written');
            return;
        }
        [$text, $tags] = self::read($out['html'] ?? '');
        self::assertSame($expected['text'], $text, (string) $out['html']);
        self::assertSame($expected['tags'], $tags, (string) $out['html']);
    }

    /**
     * The decoded text, in document order, and the names of the elements, of HTML the importer wrote. The text is
     * decoded from its source, as `get_modifiable_text()` decodes it differently across WordPress versions.
     *
     * @return array{string, list<string>}
     */
    private static function read(string $html): array
    {
        $text = '';
        $tags = [];
        $processor = new HtmlTags($html);
        while ($processor->next_token()) {
            $type = $processor->get_token_type();
            if ('#text' === $type) {
                $text .= html_entity_decode((string) $processor->token(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ('#tag' === $type && ! $processor->is_tag_closer()) {
                $tags[] = strtolower((string) $processor->get_tag());
            }
        }

        return [$text, $tags];
    }
}
