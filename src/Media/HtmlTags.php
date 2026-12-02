<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use Closure;

/**
 * Rewrites the opening tags of one element name in sanitised HTML (parity slice 9): each tag's attributes are read
 * (names lower-cased, values decoded), and the callback keeps the tag as it is (`true`), drops it (`null`), or gives
 * the attributes to write instead.
 */
final class HtmlTags
{
    /**
     * @param Closure(array<string, string>): (array<string, string>|bool|null) $fn
     */
    public static function map(string $html, string $tag, Closure $fn): string
    {
        $pattern = '/<(' . preg_quote($tag, '/') . ')(?=[\s\/>])((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i';

        return (string) preg_replace_callback($pattern, static function (array $m) use ($fn): string {
            $inner = $m[2];
            $selfClosing = 1 === preg_match('/\/\s*$/', $inner);
            $result = $fn(self::attributes($selfClosing ? (string) preg_replace('/\/\s*$/', '', $inner) : $inner));
            if (null === $result || false === $result) {
                return '';
            }
            if (true === $result) {
                return $m[0];
            }
            $out = '<' . $m[1];
            foreach ($result as $name => $value) {
                $out .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }

            return $out . ($selfClosing ? ' />' : '>');
        }, $html);
    }

    /**
     * The tag's attributes in order, names lower-cased, values decoded; an attribute without a value is empty.
     *
     * @return array<string, string>
     */
    public static function attributes(string $inner): array
    {
        preg_match_all(
            '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/',
            $inner,
            $found,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        $attributes = [];
        foreach ($found as $a) {
            $name = strtolower((string) $a[1]);
            if (isset($attributes[$name])) {
                continue;
            }
            $value = $a[2] ?? $a[3] ?? $a[4] ?? '';
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $attributes;
    }
}
