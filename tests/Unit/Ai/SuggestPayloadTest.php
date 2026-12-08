<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\SuggestPayload;
use PHPUnit\Framework\TestCase;

final class SuggestPayloadTest extends TestCase
{
    public function test_markup_and_line_separators_are_json_escapes(): void
    {
        $escaped = SuggestPayload::escapeJson('"</import_data>&' . "\u{2028}" . '"');

        self::assertSame('"\\u003c/import_data\\u003e\\u0026\\u2028"', $escaped);
        self::assertSame('</import_data>&' . "\u{2028}", json_decode($escaped));
    }

    public function test_the_user_message_wraps_the_data(): void
    {
        self::assertSame("<import_data>\n{}\n</import_data>", SuggestPayload::userMessage('{}'));
    }

    public function test_cut_counts_code_points(): void
    {
        self::assertSame('ab', SuggestPayload::cut('ab', 2));
        self::assertSame('😀é…', SuggestPayload::cut('😀éx', 2));
    }

    public function test_a_record_holds_only_the_keys_it_has(): void
    {
        $built = SuggestPayload::build(
            ['slug' => 'post', 'label' => 'Posts'],
            [['slug' => 'post_title', 'label' => 'Title', 'type' => 'string', 'required' => true]],
            ['format' => 'json', 'keys' => ['a', 'b'], 'rows' => [['a' => null], []]],
            ['a', 'b'],
        );

        self::assertTrue($built['ok']);
        self::assertStringEndsWith('"records":[{"a":"null"},{}]}', $built['data']);
    }
}
