<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\SourceFieldPaths;
use stdClass;

/**
 * AI mapping suggestions for the Map step (parity slice 13; EmDash `plugin/suggest.ts` steps 1 and 6). The fields of
 * the target that the draft leaves empty are sent with the free keys and up to five records, in EmDash's payload,
 * prompt and schema; the reply is validated as EmDash validates it, and each pairing comes back as a template field
 * mapping (`type`, `from` and the options its values read with), keyed by the WordPress field target.
 *
 * The model can only answer for the targets it was sent: core fields of the entity (never the lookups `post_author`,
 * `post_parent` and `role`, which EmDash's `reference_not_suggested` leaves out too) and the custom fields the Map step
 * lists. An item for any other target, a taxonomy included, is dropped and counted (`ai_unknown_field`). When the
 * source's provider says how its references match (`referenceMatch`, connectors.md §2.8), name matching suggests a
 * post's `post_parent` as a reference, as EmDash suggests a reference field, so the warning names only the other
 * lookups; the AI is never asked about it, as EmDash never asks about a reference field.
 *
 * Every provider-side failure is a warning code on the answer, never an error (EmDash Ruling 35): the Map step keeps
 * the suggestions by name. Name matching itself runs in the browser, which merges this answer over it.
 *
 * In JSON and JSON Lines, a key holding a dot comes as the sample names it, in backticks (`` `No. of units` ``,
 * `SourceFieldPaths::pathOf()`): its values are read for the checks, and a mapping, key or slug from it reads it with
 * `expr`, since no `from` path can name it. A CSV or XLSX header is a column name as typed, backticks and all, read
 * with `from` as in 1.0.0.
 *
 * @phpstan-import-type Field from SuggestPayload
 * @phpstan-import-type Sample from SuggestPayload
 * @phpstan-import-type Warning from SuggestPayload
 * @phpstan-import-type Sent from SuggestPayload
 * @phpstan-type Suggestion array{field: string, from: string|null, confidence: float, rationale: string,
 *     origin: string, mapping?: string}
 * @phpstan-type Template array{key?: array<string, string>, slug?: array<string, string>,
 *     fields: array<string, array<string, mixed>>}
 * @phpstan-type Answer array{method: string, ai: array{available: bool, provider?: string, model?: string},
 *     key: string|null, slug: string|null, fields: list<Suggestion>, template: Template, warnings: list<Warning>,
 *     sent: Sent|null}
 * @phpstan-type Reply array{items: list<array<string, mixed>>, key: string|null, slug: string|null,
 *     warnings: list<Warning>}
 */
final class FieldMappingSuggester
{
    /** EmDash `SAMPLE_MAX`: the records the value checks read. */
    public const SAMPLE_MAX = 20;

    /** EmDash `PATHS_MAX_COUNT`: only the first keys are matched or sent. */
    public const KEYS_MAX = 1000;

    /**
     * The fields a suggestion may fill, by entity: `[target, label, EmDash field type, required]`. The lookups
     * (`post_author`, `post_parent`, `role`) are not here (Ruling 58).
     */
    private const TARGETS = [
        'post' => [
            ['post_title', 'Title', 'string', true],
            ['post_content', 'Content', 'portableText', false],
            ['post_excerpt', 'Excerpt', 'text', false],
            ['post_status', 'Status', 'string', false],
            ['post_date', 'Date', 'datetime', false],
            ['menu_order', 'Order', 'integer', false],
            ['post_thumbnail', 'Featured image', 'image', false],
        ],
        'user' => [
            ['user_login', 'Username', 'string', true],
            ['user_email', 'Email', 'string', true],
            ['user_pass', 'Password', 'string', false],
            ['display_name', 'Display name', 'string', false],
            ['first_name', 'First name', 'string', false],
            ['last_name', 'Last name', 'string', false],
            ['description', 'Biographical info', 'text', false],
            ['user_url', 'Website', 'url', false],
        ],
        'term' => [
            ['name', 'Name', 'string', true],
            ['description', 'Description', 'text', false],
            ['parent', 'Parent', 'string', false],
        ],
    ];

    /** Who answers: WordPress's AI Client, with the provider the site connected (`CoreAi`). */
    public const PROVIDER = 'wordpress';

    /** A model id shown with the answer (EmDash `MODEL_RE`); another is not shown. */
    public const MODEL_RE = '/^[A-Za-z0-9][A-Za-z0-9._:\/@-]{0,199}$/D';

    /** The lookups name matching and the AI leave to the user, by entity (Ruling 58). */
    public const LOOKUPS = ['post' => ['post_author', 'post_parent'], 'user' => ['role']];

    /**
     * The lookups that link posts of the template's own post type with a `reference` mapping (template-format.md §3),
     * which name matching suggests when the provider names a `referenceMatch`.
     */
    public const REFERENCES = ['post' => ['post_parent']];

    /** How a provider's references match (connectors.md §2.8, `suggest.referenceMatch`). */
    public const REFERENCE_MATCHES = ['id', 'slug', 'key'];

    public function __construct(
        private readonly CoreAi $ai,
        private readonly MappingProviderInterface $provider,
        private readonly CallLimitInterface $limit,
        private readonly DestinationFields $destinations
    ) {
    }

    /**
     * The suggestion for the fields the draft leaves empty.
     *
     * @param array{entity: string, postType?: string, taxonomy?: string}     $target  What the records become.
     * @param array<string, mixed>                                            $draft   The draft's kept mappings: `key`,
     *                                                                                 `slug`, `fields`, `taxonomies`.
     * @param list<string>                                                    $custom  Custom field targets the Map step
     *                                                                                 lists (`meta:price`), checked.
     * @param string|null                                                     $keyColumn The key column name matching
     *                                                                                   chose, when the draft has none.
     * @param array{format: string, keys: list<string>, records: list<mixed>} $sample The records read.
     * @param list<string>                                                    $html   The keys whose values are HTML
     *                                                                                (the provider's `suggest.html`).
     * @param string|null                                                     $referenceMatch How the provider's
     *                                                                                        references match (its
     *                                                                                        `suggest.referenceMatch`).
     * @return Answer
     */
    public function suggest(
        array $target,
        array $draft,
        array $custom,
        ?string $keyColumn,
        array $sample,
        array $html = [],
        ?string $referenceMatch = null
    ): array {
        $entity = $target['entity'];
        $unavailable = $this->ai->unavailable();
        $ai = null === $unavailable ? ['available' => true, 'provider' => self::PROVIDER] : ['available' => false];
        $warnings = [];
        $lookups = self::LOOKUPS[$entity] ?? [];
        if (in_array($referenceMatch, self::REFERENCE_MATCHES, true)) {
            $lookups = array_values(array_diff($lookups, self::REFERENCES[$entity] ?? []));
        }
        if ([] !== $lookups) {
            $warnings[] = ['code' => 'reference_not_suggested', 'fields' => $lookups];
        }

        $kept = self::froms($draft, $sample);
        $keyFrom = self::from($draft['key'] ?? null, $sample);
        $keyColumn = $keyFrom ?? $keyColumn;
        $fields = array_values(array_filter(
            $this->fields($entity, $custom),
            static fn (array $f): bool => ! array_key_exists($f['slug'], (array) ($draft['fields'] ?? [])),
        ));
        $rows = self::rows($sample);
        // The key column is always sent; keys the draft maps, other than the key alone, never are.
        $keys = array_values(array_filter(
            array_slice($sample['keys'], 0, self::KEYS_MAX),
            static fn (string $k): bool => $k === $keyColumn || ! isset($kept[$k]),
        ));
        /** @var Answer $answer */
        $answer = [
            'method' => 'fallback',
            'ai' => $ai,
            'key' => null,
            'slug' => null,
            'fields' => [],
            'template' => ['fields' => []],
            'warnings' => $warnings,
            'sent' => null,
        ];
        if (null !== $unavailable) {
            return self::stop($answer, self::warningFor($unavailable));
        }
        if ([] === $fields || [] === $keys) {
            return $answer;
        }
        $ready = ['provider' => self::PROVIDER, 'model' => ''];

        $built = SuggestPayload::build($this->collection($target), $fields, $rows, $keys);
        foreach ($built['warnings'] as $w) {
            if ('sample_trimmed' !== $w['code']) {
                $answer['warnings'][] = $w;
            }
        }
        if (! $built['ok']) {
            return self::stop($answer, 'ai_payload_too_large');
        }
        if (! $this->limit->take()) {
            return self::stop($answer, 'ai_rate_limited');
        }
        $outcome = $this->provider->call($ready, [
            'system' => SuggestReply::SYSTEM_PROMPT,
            'user' => SuggestPayload::userMessage($built['data']),
            'schema' => SuggestReply::schema(),
            'timeoutMs' => MappingProvider::timeoutMs($built['sent']['fields']),
        ]);
        $sent = $outcome['ok'] || 'ai_not_configured' !== $outcome['code'] ? $built['sent'] : null;
        if (null !== $sent && [] !== $built['steps']) {
            $answer['warnings'][] = ['code' => 'sample_trimmed'];
        }
        if (! $outcome['ok']) {
            return self::stop($answer, $outcome['code'], $sent);
        }
        if (1 === preg_match(self::MODEL_RE, $outcome['model'])) {
            $answer['ai']['model'] = $outcome['model'];
        }
        $reply = SuggestReply::validate(
            $outcome['value'],
            $built['fieldsSent'],
            $built['keysSent'],
            $rows,
            $keyColumn,
            null !== $keyFrom,
            null !== self::from($draft['slug'] ?? null, $sample),
        );
        if (null === $reply) {
            return self::stop($answer, 'ai_invalid_output', $sent);
        }
        array_push($answer['warnings'], ...$reply['warnings']);

        return $this->answer($answer, $reply, $sent, $sample['format'], $html);
    }

    /**
     * The warning for why the AI can't be used: none when the site has no AI Client or turned AI off (the Map step
     * doesn't offer it then), `ai_not_configured` when no provider is connected.
     */
    public static function warningFor(string $reason): ?string
    {
        return CoreAi::NO_PROVIDER === $reason ? 'ai_not_configured' : null;
    }

    /**
     * The answer without a mapping: the failure's code, if any, and what was sent.
     *
     * @param  Answer      $answer The answer so far.
     * @param  string|null $code   The warning.
     * @param  Sent|null   $sent   What reached the provider.
     * @return Answer
     */
    private static function stop(array $answer, ?string $code, ?array $sent = null): array
    {
        if (null !== $code) {
            $answer['warnings'][] = ['code' => $code];
        }
        $answer['sent'] = $sent;

        return $answer;
    }

    /**
     * The validated reply as suggestions and template mappings.
     *
     * @param  Answer       $answer The answer so far.
     * @param  Reply        $reply  The validated reply.
     * @param  Sent|null    $sent   What was sent.
     * @param  string       $format The source format.
     * @param  list<string> $html   The keys whose values are HTML.
     * @return Answer
     */
    private function answer(array $answer, array $reply, ?array $sent, string $format, array $html): array
    {
        $used = false;
        foreach ($reply['items'] as $item) {
            $field = (string) $item['field'];
            $from = is_string($item['from']) ? $item['from'] : null;
            $suggestion = [
                'field' => $field,
                'from' => $from,
                'confidence' => round((int) $item['hundredths'] / 100, 2),
                'rationale' => (string) $item['rationale'],
                'origin' => 'ai',
            ];
            if (null !== $from && is_array($item['mapping'] ?? null)) {
                $mapping = $item['mapping'];
                $content = 'post_content' === $field || 'portableText' === ($mapping['type'] ?? null);
                if ($content && in_array($from, $html, true)) {
                    // As name matching does: the content of an HTML key is Portable Text from HTML.
                    $mapping = array_merge(
                        array_diff_key($mapping, ['format' => 1, 'images' => 1, 'imageErrors' => 1]),
                        ['type' => 'portableText', 'format' => 'html', 'images' => 'import', 'imageErrors' => 'drop'],
                    );
                }
                $suggestion['mapping'] = (string) $mapping['type'];
                $answer['template']['fields'][$field] = self::reading($mapping, $format);
                $used = true;
            }
            $answer['fields'][] = $suggestion;
        }
        if (null !== $reply['key']) {
            $answer['key'] = $reply['key'];
            $answer['template']['key'] = self::reading(['from' => $reply['key']], $format);
            $used = true;
        }
        if (null !== $reply['slug']) {
            $answer['slug'] = $reply['slug'];
            $answer['template']['slug'] = self::reading(['from' => $reply['slug']], $format);
            $used = true;
        }
        $answer['method'] = $used ? 'ai' : 'fallback';
        $answer['sent'] = $sent;

        return $answer;
    }

    /**
     * A mapping that reads its key as the sample names it: with `expr` in place of `from` when the key is a quoted
     * JSON key.
     *
     * @param  array<string, mixed> $mapping
     * @param  string               $format  The source format.
     * @return array<string, mixed>
     */
    private static function reading(array $mapping, string $format): array
    {
        $from = $mapping['from'] ?? null;
        if (! is_string($from) || ! self::quotes($format) || ! SourceFieldPaths::isExpression($from)) {
            return $mapping;
        }
        $out = [];
        foreach ($mapping as $key => $value) {
            if ('from' === $key) {
                $out['expr'] = $value;
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * The fields sent for an entity: its core fields, then the custom fields, as EmDash's `SuggestField`.
     *
     * @param  string       $entity The target's entity.
     * @param  list<string> $custom The custom field targets.
     * @return list<Field>
     */
    public function fields(string $entity, array $custom): array
    {
        $fields = [];
        foreach (self::TARGETS[$entity] ?? [] as [$slug, $label, $type, $required]) {
            $fields[] = ['slug' => $slug, 'label' => $label, 'type' => $type, 'required' => $required];
        }
        foreach ($custom as $target) {
            $colon = strpos($target, ':');
            $label = false === $colon ? $target : substr($target, $colon + 1);
            $fields[] = ['slug' => $target, 'label' => $label, 'type' => 'string', 'required' => false];
        }

        return $fields;
    }

    /**
     * The collection EmDash names, as WordPress has it: the post type, users, or the taxonomy, with its label.
     *
     * @param  array{entity: string, postType?: string, taxonomy?: string} $target
     * @return array{slug: string, label: string}
     */
    private function collection(array $target): array
    {
        if ('user' === $target['entity']) {
            return ['slug' => 'user', 'label' => 'Users'];
        }
        $term = 'term' === $target['entity'];
        $slug = (string) ($term ? ($target['taxonomy'] ?? '') : ($target['postType'] ?? 'post'));
        $rows = $term ? $this->destinations->taxonomies() : $this->destinations->postTypes();
        foreach ($rows as $row) {
            if ($row['slug'] === $slug) {
                return ['slug' => $slug, 'label' => $row['label']];
            }
        }

        return ['slug' => $slug, 'label' => $slug];
    }

    /**
     * The sample as the suggester reads it: the first records, each holding the keys that resolve in it.
     *
     * @param  array{format: string, keys: list<string>, records: list<mixed>} $sample
     * @return Sample
     */
    private static function rows(array $sample): array
    {
        $missing = new stdClass();
        $keys = array_slice($sample['keys'], 0, self::KEYS_MAX);
        $rows = [];
        foreach (array_slice($sample['records'], 0, self::SAMPLE_MAX) as $record) {
            $row = [];
            foreach ($keys as $key) {
                $value = SourceFieldPaths::resolve($record, $key, $sample['format'], $missing);
                if ($value !== $missing) {
                    $row[$key] = $value;
                }
            }
            $rows[] = $row;
        }

        return ['format' => $sample['format'], 'keys' => $sample['keys'], 'rows' => $rows];
    }

    /**
     * The keys the draft's kept field, slug and taxonomy mappings read (EmDash `baseKeysOf`): the key column only
     * when one of them maps it too.
     *
     * @param  array<string, mixed>                                            $draft
     * @param  array{format: string, keys: list<string>, records: list<mixed>} $sample
     * @return array<string, true>
     */
    private static function froms(array $draft, array $sample): array
    {
        $out = [];
        $add = static function (mixed $mapping) use (&$out, $sample): void {
            $from = self::from($mapping, $sample);
            if (null !== $from) {
                $out[$from] = true;
            }
            if (is_array($mapping) && is_array($mapping['alt'] ?? null)) {
                $alt = self::from($mapping['alt'], $sample);
                if (null !== $alt) {
                    $out[$alt] = true;
                }
            }
        };
        $add($draft['slug'] ?? null);
        foreach ((array) ($draft['fields'] ?? []) as $mapping) {
            $add($mapping);
        }
        foreach ((array) ($draft['taxonomies'] ?? []) as $mapping) {
            $add($mapping);
        }

        return $out;
    }

    /** Whether a format's sample quotes a key holding a dot in backticks: JSON and JSON Lines. */
    private static function quotes(string $format): bool
    {
        return 'json' === $format || 'jsonl' === $format;
    }

    /**
     * The key a mapping reads: its `from`, or an `expr` that is one of a JSON sample's quoted keys. A hand-written
     * expression reads no key.
     *
     * @param mixed                                                           $mapping The mapping.
     * @param array{format: string, keys: list<string>, records: list<mixed>} $sample  The records read.
     */
    private static function from(mixed $mapping, array $sample): ?string
    {
        if (! is_array($mapping)) {
            return null;
        }
        if (is_string($mapping['from'] ?? null) && '' !== $mapping['from']) {
            return $mapping['from'];
        }
        $expr = $mapping['expr'] ?? null;

        return is_string($expr) && self::quotes($sample['format']) && in_array($expr, $sample['keys'], true)
            ? $expr
            : null;
    }
}
