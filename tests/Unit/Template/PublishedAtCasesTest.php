<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of `tests/Fixtures/shared/published-at-cases.json` (template-format.md §11.1) reads to the same instant,
 * or fails with the same code for the field `publishedAt`, here. A case marked `noTimezone` gives the job warning
 * `published_date_no_timezone`, and a case without the mark doesn't.
 */
final class PublishedAtCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/published-at-cases.json';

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
            $case['publishedAt'] = $templates[$i]['publishedAt'];
            $input = array_key_exists('input', $case) ? JsonValue::encode($case['input']) : '(missing)';
            $rows[sprintf('%02d %s', $i, $input)] = [$case];
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(57, self::cases());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_published_at_case(array $case): void
    {
        $raw = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'k']],
            'publishedAt' => $case['publishedAt'],
        ];
        self::assertSame([], array_map('strval', (new TemplateValidator())->validate($raw)));
        $record = ['k' => '1'];
        if (array_key_exists('input', $case)) {
            $record['v'] = $case['input'];
        }
        $ctx = new MapContext(
            (string) ($case['siteTimezone'] ?? 'UTC'),
            (int) (new \DateTimeImmutable((string) $case['now']))->format('Uv'),
        );

        $engine = new TemplateEngine(new PortableTextHtml(static fn (string $html): string => $html));
        $out = $engine->map(Template::fromValidated($raw), JsonValue::decode(JsonValue::encode($record)), $ctx);

        self::assertTrue($out->hasPublishedAt);
        if (array_key_exists('error', $case)) {
            self::assertNull($out->publishedAt);
            self::assertSame(
                [['publishedAt', $case['error']['code']]],
                array_map(static fn (array $e): array => [$e['field'], $e['code']], $out->errors),
            );
            return;
        }
        self::assertSame([], $out->errors);
        self::assertSame($case['output'], $out->publishedAt);
        self::assertSame(true === ($case['noTimezone'] ?? false), $out->publishedAtNoTimezone);
    }
}
