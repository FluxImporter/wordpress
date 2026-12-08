<?php

declare(strict_types=1);

namespace FluxImporter\Utils;

/**
 * A Unicode code point as UTF-8, as `mb_chr($codePoint, 'UTF-8')` gives it. WordPress only polyfills `mb_chr()` from
 * 7.1, and the plugin supports 6.5, so the readers use this instead (Plugin Check, Task 24).
 */
final class Utf8
{
    /**
     * @param int $codePoint 0 to 0x10FFFF, not a surrogate (the callers check).
     */
    public static function chr(int $codePoint): string
    {
        if ($codePoint < 0x80) {
            return chr($codePoint);
        }
        if ($codePoint < 0x800) {
            return chr(0xC0 | ($codePoint >> 6)) . chr(0x80 | ($codePoint & 0x3F));
        }
        if ($codePoint < 0x10000) {
            return chr(0xE0 | ($codePoint >> 12)) . chr(0x80 | (($codePoint >> 6) & 0x3F))
                . chr(0x80 | ($codePoint & 0x3F));
        }

        return chr(0xF0 | ($codePoint >> 18)) . chr(0x80 | (($codePoint >> 12) & 0x3F))
            . chr(0x80 | (($codePoint >> 6) & 0x3F)) . chr(0x80 | ($codePoint & 0x3F));
    }
}
