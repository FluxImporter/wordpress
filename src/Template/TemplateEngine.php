<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\Evaluation;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Media\MediaError;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Sources\Readers\SourcePaths;
use stdClass;
use WeakMap;

/**
 * EmDash's `filterRecord` and `applyTemplate` (engine/template.ts) for one record (spec S3): the filter, then the
 * key, the slug, `publishAt`, `publishedAt`, each field and each taxonomy, every error collected in that order.
 * `bylines` and `translationOf` are not read: WordPress ignores them (template-format.md §5). Records arrive in
 * `JsonValue::decode` form.
 */
final class TemplateEngine
{
    public const MAX_KEY_LENGTH = 256;

    private const MISSING_KEY = 'The key column is empty';

    /**
     * Mapping types the engine reads nothing for: a `blocks` layout is filled by the job, which keeps the layout
     * (parity slice 10, `PlaceholderFiller`).
     */
    private const LATER = ['blocks'];

    /** Alt text is at most this many characters (EmDash's `MAX_ALT_LENGTH`). */
    public const MAX_ALT_LENGTH = 1000;

    /** @var WeakMap<Template, array<string, CompiledExpression|string>> */
    private WeakMap $compiled;

    private readonly ExpressionCompiler $compiler;

    private readonly PortableTextHtml $portableText;

    public function __construct(?PortableTextHtml $portableText = null, ?ExpressionCompiler $compiler = null)
    {
        $this->compiled = new WeakMap();
        $this->compiler = $compiler ?? new ExpressionCompiler();
        $this->portableText = $portableText ?? new PortableTextHtml();
    }

    /** What an error or warning about a mapped `user_pass` says in place of its own message, which may quote it. */
    public const PASSWORD_MESSAGE = 'The mapped password could not be read (%s); its value is not shown';

    public function map(Template $t, mixed $record, MapContext $ctx): MappedRecord
    {
        $out = $this->mapRecord($t, $record, $ctx);
        if ('user' === $t->entity()) {
            // A password is write-only (Ruling 29): a message that may quote it doesn't reach rows, plans or the CLI.
            foreach (['errors', 'warnings'] as $list) {
                foreach ($out->{$list} as $i => $item) {
                    if ('user_pass' === ($item['field'] ?? null)) {
                        $out->{$list}[$i]['message'] = sprintf(self::PASSWORD_MESSAGE, $item['code']);
                    }
                }
            }
        }

        return $out;
    }

    /**
     * `publishedAt` (template-format.md §11.1), in its order: WordPress's zero dates are empty; the value is read as
     * `publishAt` is; the instant is truncated to its second; then the year floor and the future rule. A record that
     * `publishAt` schedules skips the future rule and writes no date (D15).
     *
     * @param array<string, mixed> $mapping
     */
    private static function publishedAt(array $mapping, mixed $raw, MappedRecord $out, MapContext $ctx): void
    {
        if (PublishedAt::isZeroDate($raw)) {
            return;
        }
        $format = is_string($mapping['format'] ?? null) ? $mapping['format'] : null;
        $tz = is_string($mapping['tz'] ?? null) ? $mapping['tz'] : null;
        $nowMs = 0 === $ctx->nowMs ? time() * 1000 : $ctx->nowMs;
        $convert = ValueConverters::date(
            $format,
            ValueConverters::zoneName($tz ?? 'UTC', $ctx->timezone),
            null,
            'datetime',
            0 === $ctx->nowMs ? null : $ctx->nowMs,
        );
        $result = $convert($raw);
        if (! $result['ok']) {
            $out->addError('publishedAt', (string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''));
            return;
        }
        if (null === ($result['value'] ?? null)) {
            return;
        }
        $ms = is_string($result['value']) ? PublishedAt::ms($result['value']) : null;
        if (null === $ms) {
            // The converter gives a UTC ISO instant: anything else is no date to write, and never silently (M4).
            $out->addError('publishedAt', 'invalid_date', 'The published date could not be read as an instant');
            return;
        }
        // §11.1: the warning counts every date read, whether or not the record writes it.
        $out->publishedAtNoTimezone = null === $tz && PublishedAt::namesNoTimezone(
            (string) ValueConverters::scalarText($raw),
            $format,
            $nowMs,
        );
        $ms = PublishedAt::truncate($ms);
        if ($ms < PublishedAt::FLOOR_MS) {
            $out->addError('publishedAt', 'invalid_date', PublishedAt::FLOOR_MESSAGE);
            return;
        }
        if ($out->hasPublishAt && PublishedAt::scheduledBy($out->publishAt, $nowMs)) {
            // The schedule is the post's date: this one is neither checked against the future rule nor written.
            return;
        }
        if (PublishedAt::inFuture($ms, $nowMs)) {
            $out->addError('publishedAt', 'published_in_future', PublishedAt::FUTURE_MESSAGE);
            return;
        }
        $out->publishedAt = LuxonFormat::iso($ms);
    }

    /**
     * Whether the template's filter keeps the record (EmDash's `filterRecord`, as the `minRecords` count reads it):
     * true without a filter; false when the filter drops it, fails or gives something other than true or false. The
     * same rule as the filter step of `mapRecord()`, which also says why: change the two together.
     */
    public function keeps(Template $t, mixed $record): bool
    {
        $filter = $t->filter();
        if (null === $filter) {
            return true;
        }
        $result = $this->evaluate($t, 'source.filter', $filter, $record);

        return $result->ok && ! $result->undefined && true === $result->value;
    }

    /**
     * The record's key as `map()` reads it, trimmed, or null when it can't be read: its expression fails, or the value
     * is not a scalar or is empty (EmDash's `recordKeyOf`, which a job's `onlyKey` compares). The filter is not asked.
     */
    public function keyOf(Template $t, mixed $record): ?string
    {
        $key = $t->key();
        if (is_string($key['expr'] ?? null)) {
            $result = $this->evaluate($t, 'key.expr', $key['expr'], $record);
            if (! $result->ok) {
                return null;
            }
            $raw = $result->undefined ? null : $result->value;
        } else {
            $raw = SourcePaths::resolve($record, (string) ($key['from'] ?? ''), $t->format());
        }
        $text = ValueConverters::scalarText($raw);
        $trimmed = null === $text ? '' : ValueConverters::jsTrim($text);

        return '' === $trimmed ? null : $trimmed;
    }

    private function mapRecord(Template $t, mixed $record, MapContext $ctx): MappedRecord
    {
        $out = new MappedRecord();
        $filter = $t->filter();
        if (null !== $filter) {
            // The rule `keeps()` applies too, for the minRecords count: change the two together.
            $result = $this->evaluate($t, 'source.filter', $filter, $record);
            if (! $result->ok) {
                $out->addError('filter', $result->limit ? 'expr_limit' : 'filter_error', $result->message);
                return $out;
            }
            if (false === $result->value || $result->undefined) {
                $out->filtered = true;
                return $out;
            }
            if (true !== $result->value) {
                $out->addError(
                    'filter',
                    'filter_not_boolean',
                    'The filter must give true or false; it gave ' . self::kindOf($result->value),
                );
                return $out;
            }
        }

        $failed = new stdClass();
        $read = function (string $field, array $mapping, string $label) use ($t, $record, $out, $failed): mixed {
            $format = $t->format();
            if (! is_string($mapping['expr'] ?? null)) {
                return SourcePaths::resolve($record, (string) ($mapping['from'] ?? ''), $format);
            }
            $result = $this->evaluate($t, $label, $mapping['expr'], $record);
            if ($result->ok) {
                return $result->undefined ? null : $result->value;
            }
            $out->addError($field, $result->limit ? 'expr_limit' : 'expr_error', $result->message);

            return $failed;
        };

        $key = $t->key();
        $keyField = is_string($key['from'] ?? null) ? $key['from'] : 'key';
        $raw = $read($keyField, $key, 'key.expr');
        if ($raw !== $failed) {
            $text = ValueConverters::scalarText($raw);
            $trimmed = null === $text ? '' : ValueConverters::jsTrim($text);
            if (null === $text) {
                $out->addError($keyField, 'not_scalar', ValueConverters::NOT_SCALAR_MESSAGE);
            } elseif ('' === $trimmed) {
                $out->addError($keyField, 'missing_key', self::MISSING_KEY);
            } elseif (ValueConverters::utf16Length($trimmed) > self::MAX_KEY_LENGTH) {
                $message = sprintf('Keys are limited to %d characters', self::MAX_KEY_LENGTH);
                $out->addError($keyField, 'key_too_long', $message);
            } else {
                $out->key = $trimmed;
            }
        }

        $slug = $t->slug();
        if (null !== $slug) {
            $raw = $read('slug', $slug, 'slug.expr');
            if ($raw !== $failed) {
                $text = ValueConverters::scalarText($raw);
                if (null === $text) {
                    $out->addError('slug', 'not_scalar', ValueConverters::NOT_SCALAR_MESSAGE);
                } else {
                    $out->slug = ValueConverters::slugify($text);
                    if ('' === $out->slug) {
                        $out->addError('slug', 'empty_slug', 'The slug would be empty');
                    }
                }
            }
        }

        $publishAt = $t->publishAt();
        if (null !== $publishAt) {
            $out->hasPublishAt = true;
            $raw = $read('publishAt', $publishAt, 'publishAt.expr');
            if ($raw !== $failed) {
                $convert = ValueConverters::date(
                    is_string($publishAt['format'] ?? null) ? $publishAt['format'] : null,
                    ValueConverters::zoneName((string) ($publishAt['tz'] ?? 'UTC'), $ctx->timezone),
                    null,
                    'datetime',
                    0 === $ctx->nowMs ? null : $ctx->nowMs,
                );
                $result = $convert($raw);
                if ($result['ok']) {
                    $out->publishAt = is_string($result['value'] ?? null) ? $result['value'] : null;
                } else {
                    $out->addError('publishAt', (string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''));
                }
            }
        }

        $publishedAt = $t->publishedAt();
        if (null !== $publishedAt) {
            $out->hasPublishedAt = true;
            $raw = $read('publishedAt', $publishedAt, 'publishedAt.expr');
            if ($raw !== $failed) {
                self::publishedAt($publishedAt, $raw, $out, $ctx);
            }
        }

        /** @var list<array{field: string, text: ?string, options: array<string, mixed>, at: int}> $sources */
        $sources = [];
        foreach ($t->fields() as $field => $mapping) {
            $field = (string) $field; // A numeric name such as "2024" is an integer key in PHP.
            $type = (string) ($mapping['type'] ?? '');
            if (in_array($type, self::LATER, true)) {
                continue;
            }
            $raw = $read($field, $mapping, 'fields.' . $field . '.expr');
            if ($raw === $failed) {
                continue;
            }
            if ('image' === $type || 'file' === $type) {
                $alt = 'image' === $type && is_array($mapping['alt'] ?? null)
                    ? $read($field, $mapping['alt'], 'fields.' . $field . '.alt.expr')
                    : null;
                if ($alt !== $failed) {
                    $this->media($out, $field, $raw, $alt);
                }
                continue;
            }
            $target = 'date' === $type && isset($mapping['output']) ? ['type' => 'text'] : null;
            // A reference's items (parity slice 11, spec D1): `LinkResolver` looks them up before the plan.
            $result = 'reference' === $type
                ? ValueConverters::reference($mapping, 'post' === $t->entity() && 'post_parent' === $field)($raw)
                : ValueConverters::forMapping($mapping, $target, $ctx->timezone)($raw);
            if (! $result['ok']) {
                $out->addError($field, (string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''));
                continue;
            }
            if ('portableText' === $type) {
                $text = $result['value'] ?? null;
                $sources[] = [
                    'field' => $field,
                    'text' => is_string($text) ? $text : null,
                    'options' => $mapping,
                    'at' => count($out->errors),
                ];
                continue;
            }
            $out->fields[$field] = $result['value'] ?? null;
        }
        if ([] !== $sources) {
            $this->convertSources($sources, $out);
        }

        foreach ($t->taxonomies() as $name => $mapping) {
            $name = (string) $name;
            $field = 'taxonomies.' . $name;
            $raw = $read($field, $mapping, $field . '.expr');
            if ($raw === $failed) {
                continue;
            }
            $result = ValueConverters::taxonomy($mapping, $ctx->hierarchical[$name] ?? false)($raw);
            if (! $result['ok']) {
                $out->addError($field, (string) ($result['code'] ?? ''), (string) ($result['message'] ?? ''));
                continue;
            }
            /** @var list<list<string>>|null $terms */
            $terms = $result['value'] ?? null;
            $out->taxonomies[$name] = $terms;
        }

        return $out;
    }

    /**
     * `convertSources`: no field is converted when one is over its own limit or the record's sources are over 512
     * KiB together; then each field in template order, the HTML of the record capped at 1 MiB. A field's errors go
     * where it was read, so they stay in template order.
     *
     * @param list<array{field: string, text: ?string, options: array<string, mixed>, at: int}> $sources
     */
    private function convertSources(array $sources, MappedRecord $out): void
    {
        $inserted = 0;
        $report = static function (array $source, array $found) use ($out, &$inserted): void {
            $rows = array_map(
                static fn (array $e): array => [
                    'field' => $source['field'],
                    'code' => $e['code'],
                    'message' => $e['message'],
                ],
                $found,
            );
            array_splice($out->errors, $source['at'] + $inserted, 0, $rows);
            $inserted += count($rows);
        };
        foreach ($sources as $source) {
            $out->fields[$source['field']] = null;
        }
        $total = 0;
        $tooLarge = false;
        foreach ($sources as $source) {
            if (null === $source['text']) {
                continue;
            }
            $own = PortableTextHtml::sourceProblem($source['text'], (string) ($source['options']['format'] ?? 'html'));
            if (null !== $own) {
                $report($source, [$own]);
                $tooLarge = true;
                continue;
            }
            $total += strlen($source['text']);
            if ($total > PortableTextHtml::MAX_RECORD_SOURCE_BYTES) {
                $report($source, [self::tooLarge(PortableTextHtml::RECORD_SOURCE_TOO_LARGE_MESSAGE)]);
                return;
            }
        }
        if ($tooLarge) {
            return;
        }
        $used = 0;
        foreach ($sources as $source) {
            if (null === $source['text']) {
                continue;
            }
            $converted = $this->portableText->convert($source['text'], $source['options']);
            foreach ($converted['warnings'] as $warning) {
                $out->addWarning($source['field'], $warning['code'], $warning['message']);
            }
            $found = $converted['errors'];
            $html = $converted['html'];
            $used += null === $html ? 0 : strlen($html);
            if ([] === $found && $used > PortableTextHtml::MAX_RECORD_BYTES) {
                $report($source, [self::tooLarge(PortableTextHtml::RECORD_TOO_LARGE_MESSAGE)]);
                return;
            }
            $report($source, $found);
            $out->fields[$source['field']] = [] === $found ? $html : null;
        }
    }

    /**
     * An `image` or `file` mapping's value (EmDash's `mediaUrlConverter` and `altConverter`; parity slice 9, spec I4):
     * `{url, alt, key, filename}` (and `expiresAt`, `refresh` when set), the URL normalized for the URL map and the
     * media map key (an attachment's by its id, template-format.md §12.2), or null for an empty value. A missing
     * path, `null`, blank text or an empty list is empty; anything but text, an attachment or a list starting with one
     * fails `not_scalar` (`MediaUrl::request`). Alt is a scalar as text, trimmed, at most 1,000 characters.
     */
    private function media(MappedRecord $out, string $field, mixed $raw, mixed $alt): void
    {
        try {
            $request = MediaUrl::request($raw, self::kindOf(...));
        } catch (MediaError $e) {
            $out->addError($field, $e->errorCode, $e->getMessage());
            return;
        }
        if (is_array($alt) || is_object($alt)) {
            $out->addError($field, 'not_scalar', 'Expected alt text, found ' . self::kindOf($alt));
            return;
        }
        $altText = ValueConverters::jsTrim((string) ValueConverters::scalarText($alt));
        $length = ValueConverters::utf16Length($altText);
        if ($length > self::MAX_ALT_LENGTH) {
            $out->addError($field, 'alt_too_long', sprintf(
                'The alt text has %d characters; at most %d are allowed',
                $length,
                self::MAX_ALT_LENGTH,
            ));
            return;
        }
        if (null === $request) {
            $out->fields[$field] = null;
            return;
        }
        // An expiring link's `expiresAt` and `refresh` (Wave 3) ride along only when set; the planner fingerprints an
        // attachment by its key and alt, so a new signed URL or expiry changes nothing.
        $out->fields[$field] = [
            'url' => $request['url'],
            'alt' => '' === $altText ? null : $altText,
            'key' => $request['key'],
            'filename' => $request['filename'],
        ] + array_filter(
            ['expiresAt' => $request['expiresAt'], 'refresh' => $request['refresh']],
            static fn (?string $v): bool => null !== $v,
        );
    }

    /**
     * Evaluates one of the template's expressions, compiled once per template. One that doesn't compile (a template
     * that skipped the validator) fails every evaluation with its message.
     */
    private function evaluate(Template $t, string $label, string $source, mixed $record): Evaluation
    {
        $cache = $this->compiled[$t] ?? [];
        if (! isset($cache[$label])) {
            $cache[$label] = $this->compiler->compile($source);
            $this->compiled[$t] = $cache;
        }
        $compiled = $cache[$label];

        return $compiled instanceof CompiledExpression
            ? $compiled->evaluate($record)
            : new Evaluation(false, null, false, false, $compiled);
    }

    /**
     * @return array{code: string, message: string}
     */
    private static function tooLarge(string $message): array
    {
        return ['code' => 'portable_text_too_large', 'message' => $message];
    }

    private static function kindOf(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_array($value) && array_is_list($value) => 'an array',
            is_array($value), is_object($value) => 'an object',
            is_string($value) => 'a string',
            is_bool($value) => 'a boolean',
            default => 'a number',
        };
    }
}
