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
 * The values an `image` or `file` mapping takes (template-format.md §12.2): text, an attachment, or a list whose first
 * item is an attachment, each giving the media request (`url`, `key`); empty; or the error code. These are the cases
 * the shared `media-cases.json` lists, as the contract defines them.
 */
final class MediaCasesTest extends TestCase
{
    private const ATTACHMENT = ['id' => 'att1', 'url' => 'https://dl.example/a.png?x=1', 'filename' => 'Chair.png'];

    /**
     * @return array<string, array{0: mixed, 1: array{url: string, key: string}|string|null}>
     */
    public static function cases(): array
    {
        $second = ['id' => 'att2', 'url' => 'https://dl.example/b.png'];
        $attachmentRequest = ['url' => 'https://dl.example/a.png?x=1', 'key' => 'a' . hash('sha256', 'att1')];

        return [
            'text' => [
                ' https://cdn.example/a%7e.png#f ',
                ['url' => 'https://cdn.example/a~.png', 'key' => 'u' . hash('sha256', 'https://cdn.example/a~.png')],
            ],
            'an attachment' => [self::ATTACHMENT, $attachmentRequest],
            'a list of two attachments' => [[self::ATTACHMENT, $second], $attachmentRequest],
            'an empty list' => [[], null],
            'a list of strings' => [['https://cdn.example/a.png', 'https://cdn.example/b.png'], 'not_scalar'],
            'an object without id' => [['url' => 'https://dl.example/a.png'], 'not_scalar'],
            'an id of 201 characters' => [['id' => str_repeat('x', 201), 'url' => 'https://dl.example/a.png'], 'not_scalar'],
            'an attachment with an ftp: URL' => [['id' => 'att1', 'url' => 'ftp://dl.example/a.png'], 'invalid_media_url'],
            'null' => [null, null],
            'a number' => [42, 'not_scalar'],
        ];
    }

    /**
     * @param array{url: string, key: string}|string|null $expected
     */
    #[DataProvider('cases')]
    public function test_media_case(mixed $value, array|string|null $expected): void
    {
        foreach (['image', 'file'] as $type) {
            $out = self::map($type, $value);

            if (is_string($expected)) {
                self::assertSame([$expected], array_column($out->errors, 'code'), $type);
                continue;
            }
            self::assertSame([], $out->errors, $type);
            $got = $out->fields['f'];
            self::assertSame(
                $expected,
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
