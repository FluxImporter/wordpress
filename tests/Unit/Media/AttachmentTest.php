<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Media\Attachment;
use FluxImporter\Media\MediaUrl;
use PHPUnit\Framework\TestCase;

/**
 * An attachment object (template-format.md §12.2): a string `url` and a string `id` of 1 to 200 characters, with
 * `filename`, `type` and `size` read only when they have their type, and its media map key.
 */
final class AttachmentTest extends TestCase
{
    public function test_reads_an_attachment_and_ignores_other_keys(): void
    {
        $a = Attachment::of(self::json(
            ['id' => 'att1', 'url' => 'https://dl.example/a.png', 'filename' => 'Chair.png', 'type' => 'image/png', 'size' => 12, 'width' => 4],
        ));

        self::assertNotNull($a);
        self::assertSame(
            ['att1', 'https://dl.example/a.png', 'Chair.png', 'image/png', 12],
            [$a->id, $a->url, $a->filename, $a->type, $a->size],
        );
    }

    public function test_reads_the_optional_keys_only_with_their_type(): void
    {
        $a = Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'filename' => 5, 'type' => null, 'size' => '3']));

        self::assertNotNull($a);
        self::assertSame([null, null, null], [$a->filename, $a->type, $a->size]);
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'filename' => '  ']))?->filename, 'blank');
        self::assertNull(
            Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'filename' => "\u{00A0}\u{3000}"]))?->filename,
            'blank as JavaScript trims it',
        );
        self::assertSame(
            'Chair.png',
            Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'filename' => "\u{00A0}Chair.png\u{00A0}"]))?->filename,
        );
        self::assertSame(
            "\0",
            Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'filename' => "\0"]))?->filename,
            'JavaScript\'s trim keeps a NUL',
        );
    }

    public function test_refuses_what_is_not_an_attachment(): void
    {
        self::assertNull(Attachment::of(null));
        self::assertNull(Attachment::of('https://dl.example/a.png'));
        self::assertNull(Attachment::of(7));
        self::assertNull(Attachment::of(self::json([['id' => 'a', 'url' => 'u']])), 'a list is not one');
        self::assertNull(Attachment::of(self::json(['url' => 'u'])));
        self::assertNull(Attachment::of(self::json(['id' => 'a'])));
        self::assertNull(Attachment::of(self::json(['id' => 7, 'url' => 'u'])));
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 7])));
        self::assertNull(Attachment::of(self::json(['id' => '', 'url' => 'u'])));
        self::assertNull(Attachment::of(JsonValue::decode('{}')));
    }

    public function test_takes_an_id_of_1_to_200_characters(): void
    {
        self::assertNotNull(Attachment::of(self::json(['id' => str_repeat('x', 200), 'url' => 'u'])));
        self::assertNotNull(
            Attachment::of(self::json(['id' => str_repeat("\u{1F600}", 200), 'url' => 'u'])),
            'characters, not bytes',
        );
        self::assertNull(Attachment::of(self::json(['id' => str_repeat('x', 201), 'url' => 'u'])));
    }

    public function test_reads_expires_at_and_refresh(): void
    {
        $a = Attachment::of(self::json([
            'id' => 'notion:b:b1',
            'url' => 'https://prod-files.test/a.png?sig=1',
            'expiresAt' => '2026-12-01T13:00:00.000Z',
            'refresh' => 'block:b1',
        ]));

        self::assertSame(['2026-12-01T13:00:00.000Z', 'block:b1'], [$a?->expiresAt, $a?->refresh]);
        self::assertSame(
            [null, null],
            [Attachment::of(self::json(['id' => 'a', 'url' => 'u']))?->expiresAt, Attachment::of(self::json(['id' => 'a', 'url' => 'u']))?->refresh],
            'both are optional',
        );
    }

    public function test_refuses_a_refresh_that_is_not_1_to_500_characters(): void
    {
        self::assertNotNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => str_repeat('r', 500)])));
        self::assertNotNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => str_repeat("\u{1F600}", 500)])), 'characters');
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => str_repeat('r', 501)])));
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => ''])));
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => 7])));
        self::assertNull(Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'refresh' => ['block:b1']])));
    }

    public function test_ignores_an_expires_at_that_is_not_an_iso_time_with_a_zone(): void
    {
        foreach (['2026-12-01T13:00:00Z', '2026-12-01T13:00:00.5+02:00', '2026-12-01T13:00+0000'] as $good) {
            self::assertSame($good, Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'expiresAt' => $good]))?->expiresAt, $good);
        }
        foreach (['2026-12-01T13:00:00', '2026-12-01', '2026-02-30T13:00:00Z', 'soon', 1767272400, null] as $bad) {
            $a = Attachment::of(self::json(['id' => 'a', 'url' => 'u', 'expiresAt' => $bad]));
            self::assertNotNull($a, var_export($bad, true));
            self::assertNull($a->expiresAt, var_export($bad, true));
        }
        self::assertSame(1796130000.0, Attachment::expiry('2026-12-01T13:00:00.000Z'));
        self::assertSame(1796122800.5, Attachment::expiry('2026-12-01T13:00:00.5+02:00'));
        self::assertNull(Attachment::expiry('2026-12-01T13:00:00'));
    }

    public function test_keys_by_a_and_the_sha256_of_the_id_apart_from_url_keys(): void
    {
        $a = Attachment::of(self::json(['id' => 'att1', 'url' => 'https://dl.example/a.png']));

        self::assertSame('a35143e7a5239313ee73b81f2f99b785aaed42d9572d1f797dc19fa14aa6b081f', $a?->key());
        self::assertSame('u' . hash('sha256', 'https://x.test/a.png'), MediaUrl::key('https://x.test/a.png'));
        self::assertNotSame(substr((string) $a?->key(), 0, 1), substr(MediaUrl::key('att1'), 0, 1));
    }

    private static function json(mixed $value): mixed
    {
        return JsonValue::decode(JsonValue::encode($value));
    }

    public function test_keeps_auth_only_when_it_is_the_string_source(): void
    {
        $base = ['id' => 'pim:1', 'url' => 'https://pim.example.com/media/1.jpg'];

        self::assertSame('source', Attachment::of($base + ['auth' => 'source'])?->auth);
        foreach ([true, 'Source', 'source ', 1, ['source'], null] as $other) {
            self::assertNull(Attachment::of($base + ['auth' => $other])?->auth, (string) json_encode($other));
        }
        self::assertSame(Attachment::of($base)?->key(), Attachment::of($base + ['auth' => 'source'])?->key(), 'the key is the same');
        $request = MediaUrl::request($base + ['auth' => 'source'], static fn (mixed $v): string => 'x');
        self::assertSame('source', $request['auth'] ?? null);
        self::assertNull(MediaUrl::request('https://pim.example.com/media/1.jpg', static fn (mixed $v): string => 'x')['auth'] ?? null);
    }
}
