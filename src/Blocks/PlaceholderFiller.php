<?php

declare(strict_types=1);

namespace FluxImporter\Blocks;

use Closure;
use FluxImporter\Media\HtmlTags;
use FluxImporter\Media\MediaError;
use FluxImporter\Media\MediaResult;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Sources\Readers\SourcePaths;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\ValueConverters;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded,Generic.Metrics.NestingLevel.MaxExceeded

/**
 * Fills a block layout with one record (parity slice 10, spec B4-B11; template-format.md §4). The parsed tree is
 * walked: each block's comment attributes and its own HTML (its `innerContent` text, read with WordPress's HTML API),
 * never the serialized text. Each placeholder in a supported context (`Contexts`) is replaced once by its value,
 * escaped for that context (D5); anything else is left as written. The blocks come out as their `save()` would write
 * them, so the block editor reads them as valid, and `parse_blocks(serialize_blocks(...))` gives the same tree.
 *
 * `scan()` walks a layout the same way without a record, to list its placeholders.
 */
final class PlaceholderFiller
{
    /** Elements without content or closer. */
    private const VOID = [
        'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR',
    ];

    /** Elements the HTML API reads whole, with their content and closer. */
    private const WHOLE = ['SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP'];

    /** An image context's value, in `scan()`: the attribute stays as written. */
    private const KEEP = 'keep';

    private mixed $record = null;

    private string $format = 'csv';

    private FillContext $ctx;

    private bool $scanning = false;

    /** @var list<array{code: string, message: string}> */
    private array $warnings = [];

    /** @var array{code: string, message: string}|null */
    private ?array $error = null;

    /** @var list<string> */
    private array $pending = [];

    /** @var list<int> */
    private array $attachments = [];

    /** @var list<string> The paths of the placeholders read in supported contexts, in order. */
    private array $found = [];

    private int $images = 0;

    /** @var array<string, list<string>> */
    private array $unsupported = [];

    public function __construct()
    {
        $this->ctx = new FillContext(0, null, true);
    }

    /**
     * The layout filled with `$record` (read as `from` reads it in `$format`). `$record` is in `JsonValue` form, where
     * a JSON object is a `stdClass`.
     *
     * @param array<array<string, mixed>> $blocks The layout's parsed blocks.
     */
    public function fill(array $blocks, mixed $record, string $format, FillContext $ctx): FillResult
    {
        $this->reset($record, $format, $ctx, false);
        $filled = $this->blocks($blocks);
        if (null !== $this->error) {
            return new FillResult(array_values(array_map(BlockLayout::shape(...), $blocks)), [], $this->error);
        }

        return new FillResult(
            array_map(BlockLayout::shape(...), $filled),
            $this->warnings,
            null,
            array_values(array_unique($this->pending)),
            array_values(array_unique($this->attachments)),
        );
    }

    /**
     * `Contexts::scan()`.
     *
     * @param  array<array<string, mixed>> $blocks
     * @return array{placeholders: list<string>, images: int, unsupported: array<string, list<string>>}
     */
    public function scan(array $blocks): array
    {
        $this->reset(null, 'csv', new FillContext(0, null, true), true);
        $this->blocks($blocks);

        return [
            'placeholders' => array_values(array_unique($this->found)),
            'images' => $this->images,
            'unsupported' => $this->unsupported,
        ];
    }

    private function reset(mixed $record, string $format, FillContext $ctx, bool $scanning): void
    {
        $this->record = $record;
        $this->format = $format;
        $this->ctx = $ctx;
        $this->scanning = $scanning;
        $this->warnings = [];
        $this->error = null;
        $this->pending = [];
        $this->attachments = [];
        $this->found = [];
        $this->images = 0;
        $this->unsupported = [];
    }

    /**
     * @param  array<mixed> $blocks
     * @return list<array<string, mixed>>
     */
    private function blocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $out[] = null === $this->error ? $this->block($block) : $block;
        }

        return $out;
    }

    /**
     * One block: its own contexts first, in document order, then its inner blocks.
     *
     * @param  array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function block(array $block): array
    {
        $name = is_string($block['blockName'] ?? null) ? $block['blockName'] : null;
        $before = count($this->found);
        if (null !== $name && Contexts::supports($name) && self::holds($block)) {
            $block = $this->own($block, $name);
        }
        if ($this->scanning) {
            $this->unsupported($name ?? 'core/freeform', $block, array_slice($this->found, $before));
        }
        if (is_array($block['innerBlocks'] ?? null) && [] !== $block['innerBlocks']) {
            $block['innerBlocks'] = $this->blocks($block['innerBlocks']);
        }

        return $block;
    }

    /**
     * Whether a block's own attributes or HTML hold a placeholder.
     *
     * @param array<string, mixed> $block
     */
    private static function holds(array $block): bool
    {
        foreach (self::pieces($block) as $piece) {
            if (str_contains($piece, '{{')) {
                return true;
            }
        }

        return str_contains((string) wp_json_encode($block['attrs'] ?? []), '{{');
    }

    /**
     * @param  array<string, mixed> $block
     * @return list<string> The text of the block's own HTML, between its inner blocks.
     */
    private static function pieces(array $block): array
    {
        $content = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : [];

        return array_values(array_filter($content, 'is_string'));
    }

    /**
     * The block's own contexts: `core/cover`'s comment attributes, then its HTML, each text between inner blocks in
     * turn (an element opened before an inner block may close after it).
     *
     * @param  array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function own(array $block, string $name): array
    {
        $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
        $cover = 'core/cover' === $name ? $this->cover($attrs) : null;
        $content = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : [];
        $stack = [];
        foreach ($content as $i => $piece) {
            if (is_string($piece) && null === $this->error) {
                $content[$i] = $this->html($piece, $name, $stack, $attrs, $cover);
            }
        }
        if (null !== $this->error || $this->scanning) {
            return $block;
        }
        $block['attrs'] = $attrs;
        $block['innerContent'] = $content;
        $block['innerHTML'] = implode('', array_filter($content, 'is_string'));

        return $block;
    }

    /**
     * `core/cover`'s comment attributes (spec B8, B9): `alt` as alt text, `url` as an image. Returns what its HTML must
     * show: the new alt (null when `alt` holds no placeholder) and the image (`false` when `url` holds none).
     *
     * @param  array<string, mixed> $attrs
     * @return array{alt: ?string, image: array{id: ?int, url: string}|string|false|null, was: string}
     */
    private function cover(array &$attrs): array
    {
        $alt = null;
        if (is_string($attrs['alt'] ?? null) && str_contains($attrs['alt'], '{{')) {
            $alt = $this->alt($attrs['alt']);
            if (! $this->scanning && null !== $alt) {
                $attrs['alt'] = $alt;
            }
        }
        $was = is_string($attrs['url'] ?? null) ? $attrs['url'] : '';
        $image = false;
        if (1 === preg_match(Contexts::ONE_PLACEHOLDER, $was, $m)) {
            $shown = $alt ?? (is_string($attrs['alt'] ?? null) ? $attrs['alt'] : null);
            $image = $this->image($m[1], $shown);
            if (is_array($image)) {
                $attrs['url'] = $image['url'];
                if (null !== $image['id']) {
                    $attrs['id'] = $image['id'];
                } else {
                    unset($attrs['id']);
                }
            } elseif (null === $image) {
                unset($attrs['url'], $attrs['id']);
            }
        }

        return ['alt' => $alt, 'image' => $image, 'was' => $was];
    }

    /**
     * One text of the block's own HTML, walked token by token with `$stack` the elements open around it.
     *
     * @param list<string>                                                                                 $stack
     * @param array<string, mixed>                                                                         $attrs
     * @param array{alt: ?string, image: array{id: ?int, url: string}|string|false|null, was: string}|null $cover
     */
    private function html(string $html, string $name, array &$stack, array &$attrs, ?array $cover): string
    {
        $tags = new HtmlTags($html);
        $text = Contexts::TEXT[$name] ?? [];
        while (null === $this->error && $tags->next_token()) {
            $type = $tags->get_token_type();
            if ('#text' === $type) {
                if ([] !== array_intersect($text, $stack)) {
                    $this->text($tags);
                }
                continue;
            }
            if ('#tag' !== $type) {
                continue;
            }
            $tag = (string) $tags->get_tag();
            if ($tags->is_tag_closer()) {
                $at = array_search($tag, array_reverse($stack, true), true);
                if (false !== $at) {
                    $stack = array_slice($stack, 0, (int) $at);
                }
                continue;
            }
            $removed = $this->tag($tags, $name, $tag, [] !== array_intersect($text, $stack), $attrs, $cover);
            if (! $removed && ! in_array($tag, self::VOID, true) && ! in_array($tag, self::WHOLE, true)) {
                $stack[] = $tag;
            }
        }

        return $this->scanning ? $html : $tags->get_updated_html();
    }

    /**
     * A rich-text node (spec B6): each placeholder becomes its value as escaped text.
     */
    private function text(HtmlTags $tags): void
    {
        $raw = $tags->token();
        if (null === $raw || ! str_contains($raw, '{{')) {
            return;
        }
        $filled = $this->replace(
            $raw,
            true,
            static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
        if (! $this->scanning && null === $this->error && $filled !== $raw && ! $tags->replaceToken($filled)) {
            $this->error = [
                'code' => 'layout_failed',
                'message' => 'WordPress\'s HTML API could not replace a placeholder in the layout',
            ];
        }
    }

    /**
     * A tag's attributes: a link's `href`, an image's `alt` and `src`, `core/cover`'s background. True when the tag was
     * removed with its content (a dropped image).
     *
     * @param array<string, mixed>                                                                         $attrs
     * @param array{alt: ?string, image: array{id: ?int, url: string}|string|false|null, was: string}|null $cover
     */
    private function tag(HtmlTags $tags, string $name, string $tag, bool $inText, array &$attrs, ?array $cover): bool
    {
        if ('A' === $tag && ($inText || in_array($name, Contexts::LINKS, true))) {
            $this->link($tags, $name);
            return false;
        }
        if (null !== $cover && in_array(Contexts::COVER_BACKGROUND, self::classes($tags), true)) {
            return $this->coverBackground($tags, $tag, $cover);
        }
        if (null !== $cover && 'SPAN' === $tag && null === $cover['image'] && ! $this->scanning) {
            // The overlay's gradient class only shows with an image.
            $tags->remove_class('wp-block-cover__gradient-background');
        }
        if ('IMG' !== $tag || ! in_array($name, Contexts::ALT, true)) {
            return false;
        }
        $alt = $tags->get_attribute('alt');
        $newAlt = null;
        if (is_string($alt) && str_contains($alt, '{{')) {
            $newAlt = $this->alt($alt);
            if (! $this->scanning && null !== $newAlt) {
                $tags->set_attribute('alt', $newAlt);
            }
        }
        $src = $tags->get_attribute('src');
        if (! is_string($src) || 1 !== preg_match(Contexts::ONE_PLACEHOLDER, $src, $m)) {
            return false;
        }
        $image = $this->image($m[1], $newAlt ?? (is_string($alt) ? $alt : null));
        if (self::KEEP === $image || $this->scanning) {
            return false;
        }
        $key = Contexts::IMAGE[$name];
        if (null === $image) {
            unset($attrs[$key]);
            if ('core/media-text' === $name) {
                // Without a URL, media-text's `save()` writes no image.
                return $tags->removeTag();
            }
            $tags->remove_attribute('src');
            self::idClass($tags, null);
            return false;
        }
        if (is_string($image)) {
            return false;
        }
        $tags->set_attribute('src', $image['url']);
        if (null !== $image['id']) {
            $attrs[$key] = $image['id'];
            self::idClass($tags, $image['id']);
            if ('core/media-text' === $name) {
                $slug = is_string($attrs['mediaSizeSlug'] ?? null) ? $attrs['mediaSizeSlug'] : 'full';
                $tags->add_class('size-' . $slug);
            }
        } else {
            unset($attrs[$key]);
            self::idClass($tags, null);
        }

        return false;
    }

    /**
     * A link (spec B7): each placeholder becomes its value when that is an absolute `http`, `https` or `mailto` URL;
     * an `href` left empty is removed.
     */
    private function link(HtmlTags $tags, string $name): void
    {
        $href = $tags->get_attribute('href');
        if (! is_string($href) || ! str_contains($href, '{{')) {
            return;
        }
        $filled = $this->replace($href, false, function (string $value) use ($name): string {
            $url = trim($value);
            $clean = self::absolute($url) ? esc_url_raw($url, ['http', 'https', 'mailto']) : '';
            if ('' === $clean) {
                $this->warnings[] = ['code' => 'link_dropped', 'message' => sprintf(
                    'The link "%s" in %s is not an absolute http, https or mailto URL; nothing was inserted',
                    PortableTextHtml::shownUrl($url),
                    $name,
                )];
            }
            return $clean;
        });
        if ($this->scanning || null !== $this->error) {
            return;
        }
        if ('' === trim($filled)) {
            $tags->remove_attribute('href');
        } else {
            $tags->set_attribute('href', $filled);
        }
    }

    /**
     * `core/cover`'s background, an `<img>` or a `<div>` (fixed or repeated), shows its `url`, `id` and `alt` as its
     * `save()` writes them. True when it was removed (no image).
     *
     * @param array{alt: ?string, image: array{id: ?int, url: string}|string|false|null, was: string} $cover
     */
    private function coverBackground(HtmlTags $tags, string $tag, array $cover): bool
    {
        if ($this->scanning) {
            // Its attributes mirror the comment attributes the scan read.
            foreach (['src', 'alt', 'aria-label', 'style'] as $attribute) {
                $value = $tags->get_attribute($attribute);
                if (is_string($value)) {
                    preg_match_all(Contexts::PLACEHOLDER, $value, $all);
                    array_push($this->found, ...$all[1]);
                }
            }
            return false;
        }
        $image = $cover['image'];
        if (null === $image) {
            return 'IMG' === $tag ? $tags->removeTag() : $tags->removeElement(false);
        }
        if (is_array($image)) {
            if ('IMG' === $tag) {
                $tags->set_attribute('src', $image['url']);
            } else {
                $style = $tags->get_attribute('style');
                if (is_string($style) && '' !== $cover['was']) {
                    $tags->set_attribute('style', str_replace($cover['was'], $image['url'], $style));
                }
            }
            self::idClass($tags, $image['id']);
        }
        $alt = $cover['alt'];
        if (null !== $alt) {
            if ('IMG' === $tag) {
                $tags->set_attribute('alt', $alt);
            } elseif ('' === $alt) {
                $tags->remove_attribute('role');
                $tags->remove_attribute('aria-label');
            } else {
                $tags->set_attribute('role', 'img');
                $tags->set_attribute('aria-label', $alt);
            }
        }

        return false;
    }

    /**
     * Alt text (spec B8): each placeholder becomes its value, trimmed; over 1,000 characters fails the record. Null
     * when the record failed.
     */
    private function alt(string $alt): ?string
    {
        $filled = $this->replace($alt, false, static fn (string $value): string => ValueConverters::jsTrim($value));
        if (null !== $this->error) {
            return null;
        }
        $length = ValueConverters::utf16Length($filled);
        if (! $this->scanning && $length > TemplateEngine::MAX_ALT_LENGTH) {
            $this->error = ['code' => 'alt_too_long', 'message' => sprintf(
                'The alt text has %d characters; at most %d are allowed',
                $length,
                TemplateEngine::MAX_ALT_LENGTH,
            )];
            return null;
        }

        return $filled;
    }

    /**
     * An image context (spec B9, B10): the attachment for the placeholder's value (`id` null while a lookup missed and
     * the URL waits), null for no image (empty, or dropped with a warning), or `KEEP` to leave it as written.
     *
     * @return array{id: ?int, url: string}|string|null
     */
    private function image(string $path, ?string $alt): array|string|null
    {
        if ($this->scanning) {
            $this->found[] = $path;
            ++$this->images;
            return self::KEEP;
        }
        $text = $this->value($path);
        if (null !== $this->error) {
            return self::KEEP;
        }
        if (null === $text || '' === ValueConverters::jsTrim($text)) {
            return null;
        }
        try {
            $url = MediaUrl::normalize(ValueConverters::jsTrim($text));
        } catch (MediaError $e) {
            $this->dropped(ValueConverters::jsTrim($text), MediaResult::failed($e->errorCode, $e->getMessage()));
            return null;
        }
        $media = $this->ctx->media;
        if (null === $media) {
            $this->dropped($url, MediaResult::failed('media_config', 'This site can\'t import media from URLs'));
            return null;
        }
        $alt = null === $alt || '' === ValueConverters::jsTrim($alt) ? null : ValueConverters::jsTrim($alt);
        $found = $this->ctx->dryRun
            ? $media->lookup($url, 'image')
            : $media->fromUrl($url, $alt, false, $this->ctx->postId, 'image');
        if (null !== $found->warning || (! $this->ctx->dryRun && null === $found->attachmentId)) {
            $this->dropped($url, $found);
            return null;
        }
        if (null !== $found->notice) {
            $this->warnings[] = $found->notice;
        }
        if (null === $found->attachmentId) {
            $this->pending[] = $url;
            return ['id' => null, 'url' => $url];
        }
        $this->attachments[] = $found->attachmentId;

        return ['id' => $found->attachmentId, 'url' => (string) $found->url];
    }

    /**
     * An image left out, with `image_dropped` as for images in HTML: "<code>: <url>: <message>".
     */
    private function dropped(string $url, MediaResult $result): void
    {
        $warning = $result->warning ?? ['code' => 'media_upload_failed', 'message' => 'No attachment was stored'];
        $message = str_starts_with($warning['message'], $url)
            ? $warning['message']
            : PortableTextHtml::shownUrl($url) . ': ' . $warning['message'];
        $this->warnings[] = ['code' => 'image_dropped', 'message' => $warning['code'] . ': ' . $message];
    }

    /**
     * Replaces each placeholder of `$text` once (spec B4): a missing, null or blank value with nothing, any other with
     * what `$insert` makes of its text. `$decode` reads a path written in HTML text with its character references
     * decoded. In `scan()` the text stays and the paths are noted.
     *
     * @param Closure(string): string $insert
     */
    private function replace(string $text, bool $decode, Closure $insert): string
    {
        return (string) preg_replace_callback(
            Contexts::PLACEHOLDER,
            function (array $m) use ($decode, $insert): string {
                $path = $decode ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : $m[1];
                if ($this->scanning) {
                    $this->found[] = $path;
                    return $m[0];
                }
                $value = null === $this->error ? $this->value($path) : null;
                if (null !== $this->error) {
                    return $m[0];
                }

                return null === $value ? '' : $insert($value);
            },
            $text,
        );
    }

    /**
     * A placeholder's value as the `text` mapping converts it (spec B6): null for a missing path, `null` or blank
     * text; an object or array fails the record with `not_scalar`.
     */
    private function value(string $path): ?string
    {
        $raw = SourcePaths::resolve($this->record, $path, $this->format);
        $converted = ValueConverters::text(false)($raw);
        if (! $converted['ok']) {
            $this->error = [
                'code' => (string) ($converted['code'] ?? 'not_scalar'),
                'message' => (string) ($converted['message'] ?? ValueConverters::NOT_SCALAR_MESSAGE),
            ];
            return null;
        }
        $value = $converted['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Whether a link value is an absolute `http` or `https` URL with a host, or a `mailto:` address.
     */
    private static function absolute(string $url): bool
    {
        return 1 === preg_match('#^https?://[^/?\#\s@]+#i', $url) || 1 === preg_match('/^mailto:\S/i', $url);
    }

    /**
     * Puts the class `wp-image-<id>` on the tag, in place of any other; none for a null id.
     */
    private static function idClass(HtmlTags $tags, ?int $id): void
    {
        foreach (self::classes($tags) as $class) {
            if (1 === preg_match('/^wp-image-\d+$/D', $class) && ('wp-image-' . $id) !== $class) {
                $tags->remove_class($class);
            }
        }
        if (null !== $id) {
            $tags->add_class('wp-image-' . $id);
        }
    }

    /**
     * @return list<string>
     */
    private static function classes(HtmlTags $tags): array
    {
        $class = $tags->get_attribute('class');

        return is_string($class) ? array_values(array_filter(preg_split('/\s+/', $class) ?: [])) : [];
    }

    /**
     * In `scan()`: the placeholders of a block's own attributes and HTML that no supported context read.
     *
     * @param array<string, mixed> $block
     * @param list<string>         $read
     */
    private function unsupported(string $name, array $block, array $read): void
    {
        $all = [];
        $attrs = (string) wp_json_encode($block['attrs'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (str_contains($attrs, '{{') && is_array($block['attrs'] ?? null)) {
            array_walk_recursive($block['attrs'], static function (mixed $value) use (&$all): void {
                if (is_string($value) && preg_match_all(Contexts::PLACEHOLDER, $value, $m) > 0) {
                    array_push($all, ...$m[1]);
                }
            });
        }
        foreach (self::pieces($block) as $piece) {
            if (preg_match_all(Contexts::PLACEHOLDER, $piece, $m) > 0) {
                foreach ($m[1] as $path) {
                    $all[] = html_entity_decode($path, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        foreach ($read as $path) {
            $at = array_search($path, $all, true);
            if (false !== $at) {
                unset($all[$at]);
            }
        }
        if ([] !== $all) {
            $this->unsupported[$name] = array_merge($this->unsupported[$name] ?? [], array_values($all));
        }
    }
}
