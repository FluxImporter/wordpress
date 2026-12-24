<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\RecordPlanner;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of `tests/Fixtures/shared/slug-cases.json` (template-format.md §1, ruling 12-24) reads to the same slug
 * here, or fails with the same code for the field `slug`. A missing, null or blank value writes no slug, so it is no
 * mapping to compare either; non-blank text with nothing left after slugify still fails `empty_slug`. The create and
 * update plans run on WordPress (`tests/WordPress/Jobs/BlankSlugTest.php`).
 */
final class SlugCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/slug-cases.json';

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $json = file_get_contents(self::FIXTURE);
        self::assertIsString($json);
        $cases = JsonValue::decode($json);
        $templates = JsonValue::decodeTemplate($json);
        self::assertIsArray($cases);
        self::assertIsArray($templates);

        $rows = [];
        foreach ($cases as $i => $case) {
            $case['slug'] = $templates[$i]['slug'];
            $input = array_key_exists('input', $case) ? JsonValue::encode($case['input']) : '(missing)';
            $rows[sprintf('%02d %s %s', $i, $input, null === $case['entry'] ? 'create' : 'update')] = [$case];
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(40, self::cases());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_slug_case(array $case): void
    {
        $raw = [
            'version' => 1,
            'source' => ['format' => 'json'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'slug' => $case['slug'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ];
        self::assertSame([], array_map('strval', (new TemplateValidator())->validate($raw)));
        $record = ['k' => 'K1', 'title' => 'Desk'];
        if (array_key_exists('input', $case)) {
            $record['v'] = $case['input'];
        }

        $t = Template::fromValidated($raw);
        $engine = new TemplateEngine(new PortableTextHtml(static fn (string $html): string => $html));
        $out = $engine->map($t, JsonValue::decode(JsonValue::encode($record)), new MapContext());

        if (array_key_exists('error', $case)) {
            self::assertSame(
                [['slug', $case['error']['code']]],
                array_map(static fn (array $e): array => [$e['field'], $e['code']], $out->errors),
            );
            return;
        }
        self::assertSame([], $out->errors);
        self::assertSame($case['output'], $out->slug);
        self::assertSame(null !== $case['output'], array_key_exists('slug', RecordPlanner::mappedValues($t, $out)));
    }
}
