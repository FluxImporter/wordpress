<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of `tests/Fixtures/shared/media-cases.json` (template-format.md §12.2; EmDash's `mediaUrlConverter`)
 * gives the same media request (`url`, `key`), the same empty value, or the same error code here, for an `image` and
 * a `file` mapping alike: text, an attachment, or a list whose first item is an attachment.
 */
final class MediaCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/media-cases.json';

    private const ATTACHMENT = ['id' => 'att1', 'url' => 'https://dl.example/a.png?x=1', 'filename' => 'Chair.png'];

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
            $input = array_key_exists('input', $case) ? JsonValue::encode($case['input']) : '(missing)';
            $rows[sprintf('%02d %s', $i, substr($input, 0, 60))] = [$case];
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(13, self::cases());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_media_case(array $case): void
    {
        /** @var array<string, mixed> $expected */
        $expected = $case['output'];
        foreach (['image', 'file'] as $type) {
            $out = self::map($type, $case['input'] ?? null);

            if (isset($expected['error'])) {
                self::assertSame([$expected['error']['code']], array_column($out->errors, 'code'), $type);
                continue;
            }
            self::assertSame([], $out->errors, $type);
            $got = $out->fields['f'];
            if (true === ($expected['empty'] ?? false)) {
                self::assertNull($got, $type);
                continue;
            }
            self::assertSame(
                ['url' => $expected['url'], 'key' => $expected['key']],
                null === $got ? null : ['url' => $got['url'], 'key' => $got['key']],
                $type,
            );
        }
    }

    public function test_an_attachment_carries_its_filename_and_an_expr_picks_another_item(): void
    {
        $out = self::map('image', [self::ATTACHMENT, ['id' => 'att2', 'url' => 'https://dl.example/b.png']], 'v[1]');

        self::assertSame([], $out->errors);
        self::assertSame(
            ['url' => 'https://dl.example/b.png', 'alt' => null, 'key' => 'a' . hash('sha256', 'att2'), 'filename' => null],
            $out->fields['f'],
        );
        self::assertSame('Chair.png', self::map('file', self::ATTACHMENT)->fields['f']['filename'] ?? null);
    }

    public function test_a_value_that_is_not_an_attachment_says_what_it_found(): void
    {
        self::assertSame(
            'Expected a URL as text or an attachment, found an object',
            self::map('image', ['url' => 'https://dl.example/a.png'])->errors[0]['message'] ?? null,
        );
        self::assertSame(
            'Expected a URL as text or an attachment, found an array',
            self::map('file', [['url' => 'https://dl.example/a.png'], self::ATTACHMENT])->errors[0]['message'] ?? null,
            'only the first item counts',
        );
    }

    /**
     * @return \FluxImporter\Template\MappedRecord
     */
    private static function map(string $type, mixed $value, ?string $expr = null)
    {
        $mapping = null === $expr ? ['type' => $type, 'from' => 'v'] : ['type' => $type, 'expr' => $expr];
        $t = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'fields' => ['f' => $mapping],
        ]);
        $engine = new TemplateEngine(new PortableTextHtml(static fn (string $html): string => $html));

        return $engine->map($t, JsonValue::decode(JsonValue::encode(['k' => '1', 'v' => $value])), new MapContext());
    }
}
