<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Ai;

use FluxImporter\Ai\SuggestReply;
use PHPUnit\Framework\TestCase;

final class SuggestReplyTest extends TestCase
{
    public function test_a_rationale_is_one_clean_line(): void
    {
        self::assertSame('a b c', SuggestReply::cleanRationale("  a\u{0000}\n\tb\u{200B}c "));
        self::assertSame('Suggested by the model', SuggestReply::cleanRationale(" \u{2028} "));
        self::assertSame(str_repeat('x', 199) . '…', SuggestReply::cleanRationale(str_repeat('x', 300)));
    }

    public function test_a_field_or_key_not_sent_never_survives(): void
    {
        $reply = json_decode((string) json_encode(['key' => null, 'slug' => null, 'fields' => [
            ['field' => 'post_author', 'from' => 'a', 'confidence' => 'high', 'rationale' => '', 'dateFormat' => null,
                'decimalComma' => null, 'portableTextFormat' => null],
            ['field' => 'post_title', 'from' => 'b', 'confidence' => 'low', 'rationale' => '', 'dateFormat' => null,
                'decimalComma' => null, 'portableTextFormat' => null],
        ]]), false);

        $out = SuggestReply::validate(
            $reply,
            [['slug' => 'post_title', 'label' => 'Title', 'type' => 'string', 'required' => true]],
            ['a'],
            ['format' => 'csv', 'keys' => ['a', 'b'], 'rows' => []],
            null,
            false,
            false,
        );

        self::assertSame(
            ['items' => [], 'key' => null, 'slug' => null, 'warnings' => [
                ['code' => 'ai_unknown_field', 'count' => 1],
                ['code' => 'ai_unknown_key', 'count' => 1],
            ]],
            $out,
        );
    }

    public function test_a_list_or_decoded_array_is_not_a_reply(): void
    {
        self::assertNull(SuggestReply::validate([], [], [], ['format' => 'csv', 'keys' => [], 'rows' => []], null, false, false));
        self::assertNull(SuggestReply::validate(
            ['key' => null, 'slug' => null, 'fields' => []],
            [],
            [],
            ['format' => 'csv', 'keys' => [], 'rows' => []],
            null,
            false,
            false,
        ));
    }
}
