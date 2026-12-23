<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\JournaledFieldInterface;
use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\SourcePaths;
use FluxImporter\Sources\Url\Paging;
use stdClass;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded,Generic.Metrics.NestingLevel.MaxExceeded

/**
 * Template v1 as EmDash checks it (`templateShapeProblems`, engine/shape.ts), with WordPress's additions
 * (template-format.md §2-§5): `target`, the WordPress field targets, the `blocks` mapping, the WordPress taxonomy
 * name rule, `publishAt` against `post_date` and `post_status`, `publishedAt` against `post_date` and non-post targets
 * (§11.2), and the date tokens WordPress implements. Problems
 * carry EmDash's paths and zod 4's messages.
 */
final class TemplateValidator
{
    public const SLUG_RE = '/^[a-z][a-z0-9_]{0,62}$/D';

    public const OWNER_PATTERN = '/^[A-Za-z0-9._:-]{1,100}$/D';

    public const OWNER_RULE = "An owner is 1-100 characters of A-Z, a-z, 0-9, '.', '_', ':' and '-'";

    public const TAXONOMY_NAME_RE = '/^[a-z0-9_-]{1,32}$/D';

    public const MAX_UPDATE_FIELDS = 200;

    public const MAX_MEDIA_MAPPINGS = 5;

    public const MAX_PORTABLE_TEXT_MAPPINGS = 3;

    private const MAX_TAXONOMIES = 20;

    /** At most this many child maps (template-format.md §13, EmDash's `MAX_CHILD_MAPS`). */
    public const MAX_CHILD_MAPS = 2;

    private const XLSX_MAX_ROWS = 1048576;

    private const FORMATS = ['csv', 'json', 'jsonl', 'xml', 'xlsx'];

    private const TYPES = [
        'text', 'number', 'date', 'boolean', 'select', 'multiSelect', 'json', 'slug', 'reference', 'image', 'file',
        'portableText', 'blocks',
    ];

    private const ONE_SOURCE = 'Set exactly one of "from" and "expr"';

    private const NAME_RULE = 'Use only a-z, 0-9, _ and -';

    /** @var list<Problem> */
    private array $problems = [];

    private readonly SiteInterface $site;

    /** @var array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null */
    private ?array $prefixes;

    /**
     * `$prefixes` are the registered field prefixes; the destination registry's by default.
     *
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null $prefixes
     */
    public function __construct(?SiteInterface $site = null, ?array $prefixes = null)
    {
        $this->site = $site ?? new WordPressSite();
        $this->prefixes = $prefixes;
    }

    /**
     * The problems of a `source` block, as a template holding it would have them (the sample route, a fetch with a
     * template's paging).
     *
     * @param  array<string, mixed> $source
     * @return list<string>
     */
    public function sourceProblems(array $source): array
    {
        $template = ['version' => 1, 'source' => $source, 'key' => ['from' => 'id'], 'fields' => new stdClass()];
        $problems = $this->validate(JsonValue::decodeTemplate(JsonValue::encode($template)));

        return array_values(array_map(
            'strval',
            array_filter($problems, static fn (Problem $p): bool => str_starts_with($p->path, 'source')),
        ));
    }

    /**
     * Every problem of the template on its own, in EmDash's order: the schema, `__proto__` keys, then what fits
     * (paths, caps, rules, WordPress's rules, date tokens), the expressions (compiled, never evaluated) and the
     * source block.
     *
     * @return list<Problem>
     */
    public function validate(mixed $template): array
    {
        $this->problems = [];
        $t = $this->object($template, '');
        if (null === $t) {
            return $this->problems;
        }
        $this->schema($t);
        $this->proto($template, '');
        if ([] !== $this->problems) {
            return $this->problems;
        }
        $this->fit($t);
        $this->expressions($t);
        $this->source($t);

        return $this->problems;
    }

    /**
     * The problems that stop a job on this site (spec S1): `target` present and registered, taxonomies registered for
     * the post type, ACF active for `acf:` keys, prefixes still registered, `tz: "site"` readable, where a `reference`
     * may go (parity slice 11, spec D2), and a `blocks` mapping's pattern, whose image placeholders count toward the
     * image and file mappings (parity slice 10, spec B1).
     *
     * @return list<Problem>
     */
    public function checkSite(Template $t): array
    {
        $problems = [];
        $target = $t->target();
        $entity = $t->entity();
        if (null === $target || null === $entity) {
            $message = 'A template needs a target on WordPress: posts, users or terms';
            return [new Problem('target', $message, 'target_required')];
        }
        $postType = (string) ($target['postType'] ?? '');
        $taxonomy = (string) ($target['taxonomy'] ?? '');
        if ('post' === $entity && ! $this->site->postTypeExists($postType)) {
            $problems[] = new Problem('target.postType', sprintf('Post type "%s" is not registered', $postType));
        }
        if ('term' === $entity && ! $this->site->taxonomyExists($taxonomy)) {
            $problems[] = new Problem('target.taxonomy', sprintf('Taxonomy "%s" is not registered', $taxonomy));
        }
        $attached = 'post' === $entity ? $this->site->taxonomiesOf($postType) : [];
        foreach (array_keys($t->taxonomies()) as $name) {
            $name = (string) $name; // PHP keeps a numeric name such as "2024" as an integer key.
            if (! $this->site->taxonomyExists($name)) {
                $problems[] = new Problem('taxonomies.' . $name, sprintf('Taxonomy "%s" does not exist', $name));
            } elseif (! in_array($name, $attached, true)) {
                $problems[] = new Problem(
                    'taxonomies.' . $name,
                    sprintf('Taxonomy "%s" is not registered for post type "%s"', $name, $postType),
                );
            }
        }
        foreach ($t->fields() as $key => $mapping) {
            $key = (string) $key;
            $path = 'fields.' . $key;
            $parsed = FieldTarget::parse($key, $entity, $this->prefixes());
            if (is_string($parsed)) {
                $problems[] = new Problem($path, $parsed);
                continue;
            }
            if ('acf' === $parsed->kind && ! $this->site->acfActive()) {
                $problems[] = new Problem($path, 'Advanced Custom Fields is not active');
            }
            // Rulings 59, 60, 62: a key is stored as written, and a feed never grants roles or capabilities through it.
            $keyProblem = FieldTarget::metaKeyProblem($entity, $parsed, [$this->site, 'isCapabilityMeta']);
            $destination = 'prefix' === $parsed->kind ? ($this->prefixes()[(string) $parsed->prefix] ?? null) : null;
            if (null === $keyProblem && 'user' === $entity && $destination instanceof JournaledFieldInterface) {
                // The meta keys a destination says it stores are judged too, as the writer judges them.
                foreach ($destination->metaKeys($entity, $parsed->name) as $metaKey) {
                    $keyProblem ??= FieldTarget::metaKeyProblem(
                        $entity,
                        FieldTarget::meta((string) $metaKey),
                        [$this->site, 'isCapabilityMeta'],
                    );
                }
            }
            if (null !== $keyProblem) {
                $problems[] = new Problem($path, $keyProblem['message'], $keyProblem['code']);
            }
            $type = (string) ($mapping['type'] ?? '');
            if ('post_thumbnail' === $key && 'post' === $entity && ! $this->site->supportsThumbnails($postType)) {
                $problems[] = new Problem($path, sprintf(
                    'Post type "%s" has no featured images, so post_thumbnail can\'t be written',
                    $postType,
                ), 'thumbnail_not_supported');
            }
            if ('reference' === $type) {
                // Parity slice 11 (spec D2): posts of the template's own post type, as one ID or a list of IDs.
                if ('post' !== $entity) {
                    $problems[] = new Problem(
                        $path,
                        'A reference links posts of the template\'s post type, so it needs a post target',
                    );
                } elseif ('core' === $parsed->kind && 'post_parent' !== $parsed->name) {
                    $problems[] = new Problem($path, sprintf(
                        '%s can\'t hold a reference; map it to post_parent, a meta: or acf: field',
                        $key,
                    ));
                }
            }
            if ('blocks' === $type) {
                $pattern = self::pattern($mapping);
                $layout = $this->site->layout($pattern);
                if (null === $layout) {
                    $problems[] = new Problem(
                        $path . '.layout.pattern',
                        sprintf('Pattern "%s" does not exist', $pattern),
                        'layout_not_found',
                    );
                } elseif ($layout['images'] > 0) {
                    $images = $layout['images'];
                    $media = count(array_filter(
                        $t->fields(),
                        static fn (array $m): bool => in_array($m['type'] ?? null, ['image', 'file'], true),
                    ));
                    if ($images + $media > self::MAX_MEDIA_MAPPINGS) {
                        $problems[] = new Problem($path . '.layout.pattern', sprintf(
                            'The layout has %d image placeholders and the template maps %d image and file fields; at '
                            . 'most %d are allowed together',
                            $images,
                            $media,
                            self::MAX_MEDIA_MAPPINGS,
                        ));
                    }
                }
            }
            if ('date' === $type && 'site' === ($mapping['tz'] ?? null) && ! $this->siteZoneValid()) {
                $problems[] = new Problem($path, sprintf(
                    'Field "%s" reads dates in the site timezone, but "%s" is not a valid IANA timezone',
                    $key,
                    $this->site->timezone(),
                ));
            }
        }
        $publishAt = $t->publishAt();
        if (null !== $publishAt && 'site' === ($publishAt['tz'] ?? null) && ! $this->siteZoneValid()) {
            $problems[] = new Problem('publishAt', sprintf(
                'publishAt reads times in the site timezone, but "%s" is not a valid IANA timezone',
                $this->site->timezone(),
            ));
        }
        $publishedAt = $t->publishedAt();
        if (null !== $publishedAt && 'site' === ($publishedAt['tz'] ?? null) && ! $this->siteZoneValid()) {
            $problems[] = new Problem('publishedAt', sprintf(
                'publishedAt reads dates in the site timezone, but "%s" is not a valid IANA timezone',
                $this->site->timezone(),
            ));
        }
        foreach (array_keys($t->children()) as $name) {
            $problems = array_merge($problems, $this->checkChild($t->child($name), 'children.' . $name));
        }

        return $problems;
    }

    /**
     * A child map's problems on this site (template-format.md §13.6): its target present and registered, and its
     * fields and parent link as `checkSite()` judges a template's fields, at the map's paths.
     *
     * @return list<Problem>
     */
    private function checkChild(Template $child, string $at): array
    {
        if (null === $child->target()) {
            return [
                new Problem($at . '.target', 'A child map needs a target on WordPress: a post type', 'target_required'),
            ];
        }
        $parent = $child->parentField();
        $out = [];
        foreach ($this->checkSite($child) as $problem) {
            $own = 'fields.' . $parent;
            $path = null !== $parent && ($problem->path === $own || str_starts_with($problem->path, $own . '.'))
                ? 'parent' . substr($problem->path, strlen($own))
                : $problem->path;
            $out[] = new Problem($at . '.' . $path, $problem->message, $problem->code);
        }

        return $out;
    }

    /**
     * Warnings at job creation for the keys WordPress keeps but ignores (template-format.md §5, D9), and for the
     * placeholders a block layout leaves as written (parity slice 10, spec B14).
     *
     * @return list<string>
     */
    public function jobWarnings(Template $t): array
    {
        $warnings = [];
        if ($t->has('bylines')) {
            $warnings[] = 'WordPress ignores bylines; the template keeps them for EmDash';
        }
        if ($t->has('translationOf')) {
            $warnings[] = 'WordPress ignores translationOf; each record is imported on its own';
        }
        foreach ($t->fields() as $mapping) {
            if ('blocks' !== ($mapping['type'] ?? null)) {
                continue;
            }
            $layout = $this->site->layout(self::pattern($mapping));
            if (null === $layout) {
                continue;
            }
            $partialImages = $layout['partialImages'] ?? [];
            // Parity slice 10 (spec B14): the placeholders the layout leaves as written; those inside a larger image
            // URL get their own warning below (fix round 1, M1).
            foreach ($layout['unsupported'] as $block => $paths) {
                $paths = self::without($paths, $partialImages[$block] ?? []);
                if ([] !== $paths) {
                    $warnings[] = sprintf(
                        '%s holds %s, where placeholders are left as written',
                        $block,
                        self::named($paths),
                    );
                }
            }
            foreach ($partialImages as $block => $paths) {
                $warnings[] = sprintf(
                    '%s has %s inside a larger image URL; an image placeholder must be the whole URL, so it is left as '
                        . 'written',
                    $block,
                    self::named($paths),
                );
            }
            foreach ($layout['partialLinks'] ?? [] as $block => $paths) {
                $warnings[] = sprintf(
                    '%s has %s inside a larger link URL; a link placeholder inserts only a whole absolute URL, so it '
                        . 'inserts nothing unless its value is one',
                    $block,
                    self::named($paths),
                );
            }
            // Fix round 1, M7: a referenced pattern stays a reference, so its placeholders are never filled.
            foreach ($layout['nested'] ?? [] as $pattern => $paths) {
                $warnings[] = sprintf(
                    '%s %s, used in the layout, holds %s; placeholders inside a nested pattern are not filled',
                    1 === preg_match('/^[0-9]+$/D', (string) $pattern) ? 'Synced pattern' : 'Pattern',
                    $pattern,
                    self::named($paths),
                );
            }
        }

        return $warnings;
    }

    /**
     * Placeholder paths as a warning shows them, once each: `{{a}}, {{b}}`.
     *
     * @param list<string> $paths
     */
    private static function named(array $paths): string
    {
        return implode(', ', array_map(
            static fn (string $path): string => '{{' . $path . '}}',
            array_values(array_unique($paths)),
        ));
    }

    /**
     * `$paths` without one occurrence of each of `$taken`.
     *
     * @param  list<string> $paths
     * @param  list<string> $taken
     * @return list<string>
     */
    private static function without(array $paths, array $taken): array
    {
        foreach ($taken as $path) {
            $at = array_search($path, $paths, true);
            if (false !== $at) {
                unset($paths[$at]);
            }
        }

        return array_values($paths);
    }

    /**
     * A `blocks` mapping's `layout.pattern`.
     *
     * @param array<string, mixed> $mapping
     */
    private static function pattern(array $mapping): string
    {
        $layout = $mapping['layout'] ?? null;
        $layout = $layout instanceof stdClass ? get_object_vars($layout) : $layout;

        return is_array($layout) && is_string($layout['pattern'] ?? null) ? $layout['pattern'] : '';
    }

    /**
     * Why `$key` is no field target of `$entity` on this site (`FieldTarget::parse`), or null when it is one.
     */
    public function fieldTargetProblem(string $key, string $entity): ?string
    {
        $parsed = FieldTarget::parse($key, $entity, $this->prefixes());

        return is_string($parsed) ? $parsed : null;
    }

    /**
     * Why `$key` is no field target an import may write for `$entity` on this site: `fieldTargetProblem`, then the
     * meta key rules of Rulings 59, 60 and 62 (`FieldTarget::metaKeyProblem`). Null when it is one.
     */
    public function writableTargetProblem(string $key, string $entity): ?string
    {
        $parsed = FieldTarget::parse($key, $entity, $this->prefixes());
        if (is_string($parsed)) {
            return $parsed;
        }
        $problem = FieldTarget::metaKeyProblem($entity, $parsed, [$this->site, 'isCapabilityMeta']);

        return null === $problem ? null : $problem['message'];
    }

    /**
     * Whether this site has what a target names: the post type of a `post` target, the taxonomy of a `term` one.
     *
     * @param array<int|string, mixed> $target
     */
    public function siteHasTarget(array $target): bool
    {
        return match ($target['entity'] ?? null) {
            'post' => is_string($target['postType'] ?? null) && $this->site->postTypeExists($target['postType']),
            'term' => is_string($target['taxonomy'] ?? null) && $this->site->taxonomyExists($target['taxonomy']),
            'user' => true,
            default => false,
        };
    }

    private function siteZoneValid(): bool
    {
        return null !== Zone::named($this->site->timezone());
    }

    /**
     * @return array<string, \FluxImporter\Destination\PrefixedFieldInterface>
     */
    private function prefixes(): array
    {
        $this->prefixes ??= DestinationRegistry::getInstance()->prefixes();

        return $this->prefixes;
    }

    /**
     * @param array<int|string, mixed> $t
     */
    private function schema(array $t): void
    {
        $shape = [
            'version' => fn (mixed $v, string $p) => $this->literal($v, $p, 1),
            'source' => fn (mixed $v, string $p) => $this->sourceBlock($v, $p),
            'target' => fn (mixed $v, string $p) => $this->target($v, $p),
            'collection' => fn (mixed $v, string $p) => $this->string($v, $p, 1, null, self::SLUG_RE),
            'locale' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
            'key' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, []),
            'slug' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, []),
            'translationOf' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, [
                'locale' => fn (mixed $x, string $q) => $this->string($x, $q, 1),
            ]),
            'fields' => fn (mixed $v, string $p) => $this->fields($v, $p, $t),
            'taxonomies' => fn (mixed $v, string $p) => $this->taxonomies($v, $p),
            'bylines' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, [
                'match' => fn (mixed $x, string $q) => $this->enum($x, $q, ['slug', 'name']),
                'separator' => fn (mixed $x, string $q) => $this->string($x, $q, 1, 10),
            ]),
            'publishAt' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, [
                'format' => fn (mixed $x, string $q) => $this->string($x, $q, 1),
                'tz' => fn (mixed $x, string $q) => $this->timezone($x, $q),
            ]),
            'publishedAt' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, [
                'format' => fn (mixed $x, string $q) => $this->string($x, $q, 1),
                'tz' => fn (mixed $x, string $q) => $this->timezone($x, $q),
            ]),
            'rules' => fn (mixed $v, string $p) => $this->rules($v, $p),
            'children' => fn (mixed $v, string $p) => $this->children($v, $p),
        ];
        $this->shape($t, '', $shape, ['version', 'key', 'fields']);
    }

    /**
     * Checks an object's keys in the schema's order, then refuses keys it doesn't define. Returns whether the
     * object and everything in it passed.
     *
     * @param array<int|string, mixed>                     $value
     * @param array<string, callable(mixed, string): bool> $shape
     * @param list<string>                                 $required
     */
    private function shape(array $value, string $path, array $shape, array $required): bool
    {
        $before = count($this->problems);
        foreach ($shape as $key => $check) {
            $at = self::join($path, $key);
            if (! array_key_exists($key, $value)) {
                if (in_array($key, $required, true)) {
                    $this->problem($at, 'Invalid input: expected ' . self::expected($key) . ', received undefined');
                }
                continue;
            }
            $check($value[$key], $at);
        }
        $unknown = array_values(array_filter(
            array_map('strval', array_keys($value)),
            static fn (string $key): bool => ! array_key_exists($key, $shape) && '__proto__' !== $key,
        ));
        if ([] !== $unknown) {
            $names = implode(', ', array_map(static fn (string $k): string => '"' . $k . '"', $unknown));
            $this->problem($path, (1 === count($unknown) ? 'Unrecognized key: ' : 'Unrecognized keys: ') . $names);
        }

        return count($this->problems) === $before;
    }

    private static function expected(string $key): string
    {
        return match ($key) {
            'version' => '1',
            'fields', 'taxonomies' => 'record',
            default => 'object',
        };
    }

    /**
     * An object as a PHP array, or null (with the problem) for anything else. Templates arrive in
     * `JsonValue::decodeTemplate` form, where an object PHP would read as a list (`{}`, `{"0": …}`) is a stdClass and
     * `[]` a list, so a list is refused as zod refuses an array. A numeric key such as "1" is the integer 1 in the
     * result, as PHP keeps it: cast keys to strings before reading them as text.
     *
     * @return array<int|string, mixed>|null
     */
    private function object(mixed $value, string $path, string $expected = 'object'): ?array
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (! is_array($value) || array_is_list($value)) {
            $this->problem($path, 'Invalid input: expected ' . $expected . ', received ' . self::kind($value));
            return null;
        }

        return $value;
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && array_is_list($value) => 'array',
            default => 'object',
        };
    }

    private function literal(mixed $value, string $path, int $expected): bool
    {
        if ((is_int($value) || is_float($value)) && (float) $expected === (float) $value) {
            return true;
        }
        $this->problem($path, 'Invalid input: expected ' . $expected);

        return false;
    }

    private function string(mixed $value, string $path, int $min = 0, ?int $max = null, ?string $regex = null): bool
    {
        if (! is_string($value)) {
            $this->problem($path, 'Invalid input: expected string, received ' . self::kind($value));
            return false;
        }
        $ok = true;
        $length = ValueConverters::utf16Length($value);
        if ($length < $min) {
            $this->problem($path, sprintf('Too small: expected string to have >=%d characters', $min));
            $ok = false;
        }
        if (null !== $max && $length > $max) {
            $this->problem($path, sprintf('Too big: expected string to have <=%d characters', $max));
            $ok = false;
        }
        if (null !== $regex && 1 !== preg_match($regex, $value)) {
            $shown = (string) preg_replace('/^\/(.*)\/D?$/', '/$1/', $regex);
            $this->problem($path, 'Invalid string: must match pattern ' . $shown);
            $ok = false;
        }

        return $ok;
    }

    private function boolean(mixed $value, string $path): bool
    {
        if (is_bool($value)) {
            return true;
        }
        $this->problem($path, 'Invalid input: expected boolean, received ' . self::kind($value));

        return false;
    }

    /**
     * @param array<int, string> $options
     */
    private function enum(mixed $value, string $path, array $options): bool
    {
        if (is_string($value) && in_array($value, $options, true)) {
            return true;
        }
        $this->problem($path, 'Invalid option: expected one of '
            . implode('|', array_map(static fn (string $o): string => '"' . $o . '"', $options)));

        return false;
    }

    private function integer(mixed $value, string $path, int $min, int $max): bool
    {
        if (! is_int($value) && ! is_float($value)) {
            $this->problem($path, 'Invalid input: expected number, received ' . self::kind($value));
            return false;
        }
        if (is_float($value) && (floor($value) !== $value || abs($value) > 9007199254740991.0)) {
            $this->problem($path, 'Invalid input: expected int, received number');
            return false;
        }
        if ($value < $min) {
            $this->problem($path, sprintf('Too small: expected number to be >=%d', $min));
            return false;
        }
        if ($value > $max) {
            $this->problem($path, sprintf('Too big: expected number to be <=%d', $max));
            return false;
        }

        return true;
    }

    private function timezone(mixed $value, string $path): bool
    {
        if (! $this->string($value, $path, 1)) {
            return false;
        }
        if ('site' !== $value && null === Zone::named((string) $value)) {
            $this->problem($path, 'Unknown timezone');
            return false;
        }

        return true;
    }

    /**
     * `from` or `expr`, the extra keys of `$more`, and exactly one source.
     *
     * @param array<string, callable(mixed, string): bool> $more
     */
    private function valueMapping(mixed $value, string $path, array $more): bool
    {
        $m = $this->object($value, $path);
        if (null === $m) {
            return false;
        }
        $shape = array_merge([
            'from' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
            'expr' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
        ], $more);
        if (! $this->shape($m, $path, $shape, [])) {
            return false;
        }

        return $this->oneSource($m, $path);
    }

    /**
     * @param array<int|string, mixed> $m
     */
    private function oneSource(array $m, string $path): bool
    {
        if (array_key_exists('from', $m) === array_key_exists('expr', $m)) {
            $this->problem($path, self::ONE_SOURCE);
            return false;
        }

        return true;
    }

    private function sourceBlock(mixed $value, string $path): bool
    {
        $source = $this->object($value, $path);
        if (null === $source) {
            return false;
        }

        return $this->shape($source, $path, [
            'format' => fn (mixed $v, string $p) => $this->enum($v, $p, self::FORMATS),
            'records' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
            'sheet' => function (mixed $v, string $p): bool {
                if (is_string($v)) {
                    return $this->string($v, $p, 1, 100);
                }
                if ((is_int($v) || is_float($v)) && floor((float) $v) === (float) $v && $v >= 1) {
                    return true;
                }
                $this->problem($p, 'Invalid input');
                return false;
            },
            'headerRow' => fn (mixed $v, string $p) => $this->integer($v, $p, 1, self::XLSX_MAX_ROWS),
            'filter' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
            'paging' => function (mixed $v, string $p) use ($source): bool {
                // A format that is itself wrong has its own problem: the paging is checked as for JSON then.
                $format = $source['format'] ?? 'csv';
                $problems = Paging::problems($v, in_array($format, self::FORMATS, true) ? (string) $format : 'json');
                foreach ($problems as [$at, $message]) {
                    $this->problem($at, $message);
                }
                return [] === $problems;
            },
        ], []);
    }

    private function target(mixed $value, string $path): bool
    {
        $target = $this->object($value, $path);
        if (null === $target) {
            return false;
        }
        $ok = $this->shape($target, $path, [
            'entity' => fn (mixed $v, string $p) => $this->enum($v, $p, ['post', 'user', 'term']),
            'postType' => fn (mixed $v, string $p) => $this->nameRule($v, $p, 20),
            'taxonomy' => fn (mixed $v, string $p) => $this->nameRule($v, $p, 32),
        ], ['entity']);
        if (! $ok) {
            return false;
        }
        $entity = (string) $target['entity'];
        $wants = ['postType' => 'post' === $entity, 'taxonomy' => 'term' === $entity];
        foreach ($wants as $key => $wanted) {
            if ($wanted && ! array_key_exists($key, $target)) {
                $this->problem($path, sprintf('A %s target needs %s', $entity, $key));
                $ok = false;
            } elseif (! $wanted && array_key_exists($key, $target)) {
                $this->problem($path, sprintf('A %s target takes no %s', $entity, $key));
                $ok = false;
            }
        }

        return $ok;
    }

    private function nameRule(mixed $value, string $path, int $max): bool
    {
        if (! is_string($value)) {
            $this->problem($path, 'Invalid input: expected string, received ' . self::kind($value));
            return false;
        }
        $ok = $this->string($value, $path, 1, $max);
        if (1 !== preg_match('/^[a-z0-9_-]+$/D', $value)) {
            $this->problem($path, self::NAME_RULE);
            $ok = false;
        }

        return $ok;
    }

    /**
     * @param array<int|string, mixed> $t The whole template, for the target the keys are checked against.
     */
    private function fields(mixed $value, string $path, array $t): bool
    {
        $fields = $this->object($value, $path, 'record');
        if (null === $fields) {
            return false;
        }
        $ok = true;
        foreach ($fields as $name => $mapping) {
            $ok = $this->fieldMapping($mapping, self::join($path, (string) $name)) && $ok;
        }
        $target = $t['target'] ?? null;
        $target = $target instanceof stdClass ? get_object_vars($target) : $target;
        $entity = is_array($target) && is_string($target['entity'] ?? null) ? $target['entity'] : null;
        if (! in_array($entity, ['post', 'user', 'term', null], true)) {
            $entity = null;
        }
        if ([] === $fields) {
            $this->problem($path, 'Map at least one field');
            $ok = false;
        }
        foreach ($fields as $name => $mapping) {
            $name = (string) $name;
            $at = self::join($path, $name);
            if (null !== $entity) {
                $parsed = FieldTarget::parse($name, $entity, $this->prefixes());
                if (is_string($parsed)) {
                    $this->problem($at, $parsed);
                    $ok = false;
                }
            } elseif (
                1 !== preg_match(self::SLUG_RE, $name)
                && ! FieldTarget::validForSomeEntity($name, $this->prefixes())
            ) {
                $this->problem($at, sprintf('Invalid field name "%s"', $name));
                $ok = false;
            }
            $type = is_array($mapping) ? ($mapping['type'] ?? null) : null;
            if ('blocks' === $type && ('post_content' !== $name || ! in_array($entity, ['post', null], true))) {
                $this->problem($at, '"blocks" is only for post_content of a post target');
                $ok = false;
            }
            $problem = null === $entity ? null : self::mediaTarget($name, $entity, $type);
            if (null !== $problem) {
                $this->problem(self::join($at, 'type'), $problem);
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Why the mapping of `$type` can't write the field `$name` of `$entity` (parity slice 9, spec I1), or null: the
     * featured image takes only an `image` mapping, and an `image` or `file` mapping writes an attachment id, which
     * only the featured image, meta, ACF and prefixed fields hold.
     */
    private static function mediaTarget(string $name, string $entity, mixed $type): ?string
    {
        if ('post' === $entity && 'post_thumbnail' === $name) {
            return is_string($type) && 'image' !== $type ? 'post_thumbnail takes only an image mapping' : null;
        }
        if (! in_array($type, ['image', 'file'], true) || ! in_array($name, FieldTarget::CORE[$entity] ?? [], true)) {
            return null;
        }

        return sprintf(
            'An image or file mapping writes an attachment id, which "%s" can\'t hold: map it to %sa meta:, acf: or '
            . 'prefixed field',
            $name,
            'post' === $entity ? 'post_thumbnail, or ' : '',
        );
    }

    private function fieldMapping(mixed $value, string $path): bool
    {
        $m = $this->object($value, $path);
        if (null === $m) {
            return false;
        }
        $type = $m['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            $this->problem(self::join($path, 'type'), 'Invalid discriminator value. Expected '
                . implode(' | ', array_map(static fn (string $t): string => "'" . $t . "'", self::TYPES)));
            return false;
        }
        $string = fn (int $min, ?int $max = null) => fn (mixed $v, string $p) => $this->string($v, $p, $min, $max);
        $bool = fn (mixed $v, string $p) => $this->boolean($v, $p);
        $enum = fn (array $options) => fn (mixed $v, string $p) => $this->enum($v, $p, $options);
        $source = ['from' => $string(1), 'expr' => $string(1)];
        $extra = match ($type) {
            'number' => ['decimal' => $enum(['.', ',']), 'thousands' => $enum([',', '.', ' ', "'", '_'])],
            'date' => [
                'format' => $string(1),
                'tz' => fn (mixed $v, string $p) => $this->timezone($v, $p),
                'output' => $string(1, 100),
            ],
            'boolean' => [
                'true' => fn (mixed $v, string $p) => $this->tokens($v, $p),
                'false' => fn (mixed $v, string $p) => $this->tokens($v, $p),
            ],
            'select' => ['map' => fn (mixed $v, string $p) => $this->optionMap($v, $p), 'ignoreCase' => $bool],
            'multiSelect' => [
                'map' => fn (mixed $v, string $p) => $this->optionMap($v, $p),
                'ignoreCase' => $bool,
                'separator' => $string(1, 10),
            ],
            'json' => ['parse' => $bool],
            'reference' => ['match' => $enum(['id', 'slug', 'key']), 'separator' => $string(1, 10)],
            'image' => [
                'alt' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, []),
                'refresh' => $bool,
            ],
            'file' => ['refresh' => $bool],
            'portableText' => [
                'format' => $enum(['html', 'markdown', 'text']),
                'baseUrl' => fn (mixed $v, string $p) => $this->baseUrl($v, $p),
                'images' => $enum(['import', 'skip']),
                'imageErrors' => $enum(['drop', 'fail']),
                'unknownMarkup' => $enum(['warn', 'fail']),
                'allowedTags' => fn (mixed $v, string $p) => $this->allowedTags($v, $p, $m['format'] ?? null),
            ],
            'blocks' => ['layout' => fn (mixed $v, string $p) => $this->layout($v, $p)],
            default => [],
        };
        $shape = array_merge(['type' => static fn (): bool => true], 'blocks' === $type ? [] : $source, $extra);
        $required = 'portableText' === $type ? ['format'] : ('blocks' === $type ? ['layout'] : []);
        if (! $this->shape($m, $path, $shape, $required)) {
            return false;
        }
        $ok = 'blocks' === $type || $this->oneSource($m, $path);
        if ('number' === $type && isset($m['thousands']) && $m['thousands'] === ($m['decimal'] ?? '.')) {
            $this->problem($path, 'thousands must differ from decimal');
            $ok = false;
        }
        if ('boolean' === $type) {
            $trues = is_array($m['true'] ?? null) ? $m['true'] : ValueConverters::TRUE_TOKENS;
            $falses = is_array($m['false'] ?? null) ? $m['false'] : ValueConverters::FALSE_TOKENS;
            $trues = array_map([self::class, 'token'], $trues);
            $falses = array_map([self::class, 'token'], $falses);
            foreach ($falses as $token) {
                if (in_array($token, $trues, true)) {
                    $this->problem($path, sprintf('"%s" is both a true and a false token', $token));
                    $ok = false;
                    break;
                }
            }
        }

        return $ok;
    }

    /**
     * A `portableText` mapping's `allowedTags` (template-format.md §5; EmDash's schema): a list of names from
     * `PortableTextHtml::ALLOWED_TAG_SET`, each problem at its index, and only with `format` `html` or `markdown`.
     */
    private function allowedTags(mixed $value, string $path, mixed $format): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->problem($path, 'Invalid input: expected array, received ' . self::kind($value));
            return false;
        }
        $ok = true;
        foreach ($value as $i => $tag) {
            $at = self::join($path, (string) $i);
            if (! $this->string($tag, $at)) {
                $ok = false;
            } elseif (! in_array($tag, PortableTextHtml::ALLOWED_TAG_SET, true)) {
                $this->problem($at, 'Not a tag allowedTags accepts (see template-format.md section 5)');
                $ok = false;
            }
        }
        if ('text' === $format) {
            $this->problem($path, 'allowedTags needs format "html" or "markdown"');
            $ok = false;
        }

        return $ok;
    }

    private static function token(mixed $t): string
    {
        return mb_strtolower(ValueConverters::jsTrim((string) $t));
    }

    private function tokens(mixed $value, string $path): bool
    {
        if (! is_array($value) || ([] !== $value && ! array_is_list($value))) {
            $this->problem($path, 'Invalid input: expected array, received ' . self::kind($value));
            return false;
        }
        $ok = true;
        foreach ($value as $i => $token) {
            $at = self::join($path, (string) $i);
            if (! $this->string($token, $at, 1, 100)) {
                $ok = false;
            } elseif ('' === ValueConverters::jsTrim($token)) {
                $this->problem($at, 'Tokens cannot be blank');
                $ok = false;
            }
        }
        if (count($value) < 1) {
            $this->problem($path, 'Too small: expected array to have >=1 items');
            $ok = false;
        }
        if (count($value) > 50) {
            $this->problem($path, 'Too big: expected array to have <=50 items');
            $ok = false;
        }

        return $ok;
    }

    private function optionMap(mixed $value, string $path): bool
    {
        $map = $this->object($value, $path, 'record');
        if (null === $map) {
            return false;
        }
        $ok = true;
        foreach ($map as $key => $item) {
            $at = self::join($path, $key);
            $ok = $this->string((string) $key, $at, 1, 200) && $ok;
            $ok = $this->string($item, $at, 1, 200) && $ok;
        }
        if ($ok && count($map) > 1000) {
            $this->problem($path, 'map takes at most 1,000 entries');
            $ok = false;
        }

        return $ok;
    }

    private function baseUrl(mixed $value, string $path): bool
    {
        if (! $this->string($value, $path, 1)) {
            return false;
        }
        $parts = parse_url((string) $value); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
        $ok = is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && '' !== (string) ($parts['host'] ?? '') && ! isset($parts['user']) && ! isset($parts['pass']);
        if (! $ok) {
            $this->problem($path, 'baseUrl must be an absolute http or https URL');
        }

        return $ok;
    }

    private function layout(mixed $value, string $path): bool
    {
        $layout = $this->object($value, $path);
        if (null === $layout) {
            return false;
        }

        return $this->shape($layout, $path, [
            'pattern' => fn (mixed $v, string $p) => $this->string($v, $p, 1, 200),
        ], ['pattern']);
    }

    private function taxonomies(mixed $value, string $path): bool
    {
        $taxonomies = $this->object($value, $path, 'record');
        if (null === $taxonomies) {
            return false;
        }
        $ok = true;
        foreach ($taxonomies as $name => $mapping) {
            $at = self::join($path, $name);
            $m = $this->object($mapping, $at);
            if (null === $m) {
                $ok = false;
                continue;
            }
            $shape = [
                'from' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
                'expr' => fn (mixed $v, string $p) => $this->string($v, $p, 1),
                'match' => fn (mixed $v, string $p) => $this->enum($v, $p, ['slug', 'label']),
                'separator' => fn (mixed $v, string $p) => $this->string($v, $p, 1, 10),
                'hierarchy' => fn (mixed $v, string $p) => $this->string($v, $p, 1, 10),
                'create' => fn (mixed $v, string $p) => $this->boolean($v, $p),
            ];
            if (! $this->shape($m, $at, $shape, [])) {
                $ok = false;
                continue;
            }
            $ok = $this->oneSource($m, $at) && $ok;
            if (($m['hierarchy'] ?? '/') === ($m['separator'] ?? ',')) {
                $this->problem($at, 'hierarchy must differ from separator');
                $ok = false;
            }
        }
        if (count($taxonomies) > self::MAX_TAXONOMIES) {
            $this->problem($path, sprintf('Map at most %d taxonomies', self::MAX_TAXONOMIES));
            $ok = false;
        }
        foreach (array_keys($taxonomies) as $name) {
            $name = (string) $name;
            if (1 !== preg_match(self::TAXONOMY_NAME_RE, $name)) {
                $this->problem(self::join($path, $name), sprintf('Invalid taxonomy name "%s"', $name));
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * `children` (template-format.md §13): at most `MAX_CHILD_MAPS` maps, each named by the rule of an EmDash field
     * slug and holding exactly one of `from` and `expr`, a key, fields and a parent link. `target` is optional here,
     * as a template's own is: `checkSite()` requires it on WordPress.
     */
    private function children(mixed $value, string $path): bool
    {
        $maps = $this->object($value, $path);
        if (null === $maps) {
            return false;
        }
        $ok = true;
        if (count($maps) > self::MAX_CHILD_MAPS) {
            $this->problem($path, sprintf('Map at most %d child maps', self::MAX_CHILD_MAPS));
            $ok = false;
        }
        foreach ($maps as $name => $map) {
            $name = (string) $name;
            $at = self::join($path, $name);
            if (1 !== preg_match(self::SLUG_RE, $name)) {
                $this->problem($at, sprintf('Invalid child map name "%s"', $name));
                $ok = false;
                continue;
            }
            $ok = $this->childMap($map, $at) && $ok;
        }

        return $ok;
    }

    private function childMap(mixed $value, string $path): bool
    {
        $m = $this->object($value, $path);
        if (null === $m) {
            return false;
        }
        $string = fn (int $min, ?int $max = null) => fn (mixed $v, string $p) => $this->string($v, $p, $min, $max);
        $ok = $this->shape($m, $path, [
            'from' => $string(1),
            'expr' => $string(1),
            'collection' => fn (mixed $v, string $p) => $this->string($v, $p, 1, null, self::SLUG_RE),
            'locale' => $string(1),
            'target' => fn (mixed $v, string $p) => $this->childTarget($v, $p),
            'key' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, []),
            'slug' => fn (mixed $v, string $p) => $this->valueMapping($v, $p, []),
            'fields' => fn (mixed $v, string $p) => $this->fields($v, $p, ['target' => $m['target'] ?? null]),
            'parent' => $string(1, 200),
            'missing' => fn (mixed $v, string $p) => $this->enum($v, $p, ['leave', 'unpublish', 'trash']),
            'maxPercent' => fn (mixed $v, string $p) => $this->integer($v, $p, 0, 100),
        ], ['key', 'fields', 'parent']);
        if (! $ok) {
            return false;
        }
        $ok = $this->oneSource($m, $path);
        $parent = (string) $m['parent'];
        $fields = $m['fields'] instanceof stdClass ? get_object_vars($m['fields']) : (array) $m['fields'];
        if (array_key_exists($parent, $fields)) {
            $this->problem(self::join($path, 'parent'), 'the parent field is also mapped in fields');
            $ok = false;
        } else {
            $problem = $this->parentProblem($parent, $m['target'] ?? null);
            if (null !== $problem) {
                $this->problem(self::join($path, 'parent'), $problem);
                $ok = false;
            }
        }
        if (array_key_exists('maxPercent', $m) && ! in_array($m['missing'] ?? 'leave', ['unpublish', 'trash'], true)) {
            $this->problem(self::join($path, 'maxPercent'), 'maxPercent needs missing unpublish or trash');
            $ok = false;
        }

        return $ok;
    }

    /**
     * A child map's `target`: only a post target, since the parent link holds a post ID (§13).
     */
    private function childTarget(mixed $value, string $path): bool
    {
        if (! $this->target($value, $path)) {
            return false;
        }
        $target = $value instanceof stdClass ? get_object_vars($value) : (array) $value;
        if ('post' !== ($target['entity'] ?? null)) {
            $this->problem(self::join($path, 'entity'), 'A child is a post: users and terms can\'t be children');
            return false;
        }

        return true;
    }

    /**
     * Why `$parent` can't hold a child's parent link on WordPress (§13.2), or null: `post_parent`, `meta:<key>`,
     * `acf:<field>` or a registered `<prefix>:<name>`. Without a target the key form alone is judged.
     */
    private function parentProblem(string $parent, mixed $target): ?string
    {
        $parsed = FieldTarget::parse($parent, 'post', $this->prefixes());
        if (is_string($parsed)) {
            $target = $target instanceof stdClass ? get_object_vars($target) : $target;
            $emdashForm = FieldTarget::validForSomeEntity($parent, $this->prefixes())
                || 1 === preg_match(self::SLUG_RE, $parent);
            return is_array($target) || ! $emdashForm ? $parsed : null;
        }
        if ('core' === $parsed->kind && 'post_parent' !== $parsed->name) {
            return sprintf('%s can\'t hold the parent link; use post_parent, a meta:, acf: or prefixed field', $parent);
        }

        return null;
    }

    private function rules(mixed $value, string $path): bool
    {
        $rules = $this->object($value, $path);
        if (null === $rules) {
            return false;
        }
        $ok = $this->shape($rules, $path, [
            'mode' => fn (mixed $v, string $p) => $this->enum($v, $p, ['upsert', 'create', 'update']),
            'updateFields' => function (mixed $v, string $p): bool {
                if (! is_array($v) || ([] !== $v && ! array_is_list($v))) {
                    $this->problem($p, 'Invalid input: expected array, received ' . self::kind($v));
                    return false;
                }
                $ok = true;
                foreach ($v as $i => $name) {
                    $ok = $this->string($name, self::join($p, (string) $i), 1, 200) && $ok;
                }
                if (count($v) < 1) {
                    $this->problem($p, 'Too small: expected array to have >=1 items');
                    $ok = false;
                } elseif (count($v) > self::MAX_UPDATE_FIELDS) {
                    $this->problem($p, sprintf('Too big: expected array to have <=%d items', self::MAX_UPDATE_FIELDS));
                    $ok = false;
                }
                return $ok;
            },
            'protectEdited' => fn (mixed $v, string $p) => $this->boolean($v, $p),
            'owner' => function (mixed $v, string $p): bool {
                if (! is_string($v)) {
                    $this->problem($p, 'Invalid input: expected string, received ' . self::kind($v));
                    return false;
                }
                if (1 !== preg_match(self::OWNER_PATTERN, $v)) {
                    $this->problem($p, self::OWNER_RULE);
                    return false;
                }
                return true;
            },
            'missing' => function (mixed $v, string $p): bool {
                $missing = $this->object($v, $p);
                if (null === $missing) {
                    return false;
                }
                return $this->shape($missing, $p, [
                    'action' => fn (mixed $x, string $q) => $this->enum($x, $q, ['trash', 'unpublish']),
                    'maxPercent' => fn (mixed $x, string $q) => $this->integer($x, $q, 0, 100),
                ], ['action']);
            },
        ], []);
        if ($ok && array_key_exists('missing', $rules) && ! array_key_exists('owner', $rules)) {
            $this->problem(self::join($path, 'missing'), 'rules.missing needs rules.owner');
            $ok = false;
        }

        return $ok;
    }

    /**
     * Every `__proto__` key in the raw input, as EmDash refuses it.
     */
    private function proto(mixed $value, string $path): void
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $key => $item) {
            if ('__proto__' === (string) $key) {
                $this->problem($path, '"__proto__" is not allowed as a key');
                continue;
            }
            $this->proto($item, self::join($path, (string) $key));
        }
    }

    /**
     * What fits (`templateShapeProblems` step 3-6) and WordPress's own rules.
     *
     * @param array<int|string, mixed> $raw
     */
    private function fit(array $raw): void
    {
        $t = Template::fromValidated($raw);
        $format = $t->format();
        if (in_array($format, ['json', 'jsonl', 'xml'], true)) {
            foreach (self::paths($t) as [$where, $path]) {
                $problem = SourcePaths::pathProblem($path, $format);
                if (null !== $problem) {
                    $this->problem($where, $problem);
                }
            }
        }
        $fields = $t->fields();
        $types = array_map(static fn (array $m): string => (string) ($m['type'] ?? ''), $fields);
        $media = count(array_filter($types, static fn (string $type): bool => 'image' === $type || 'file' === $type));
        if ($media > self::MAX_MEDIA_MAPPINGS) {
            $this->problem('fields', sprintf(
                'The template maps %d image and file fields; at most %d are allowed',
                $media,
                self::MAX_MEDIA_MAPPINGS,
            ));
        }
        $rich = count(array_filter($types, static fn (string $type): bool => 'portableText' === $type));
        if ($rich > self::MAX_PORTABLE_TEXT_MAPPINGS) {
            $this->problem('fields', sprintf(
                'The template maps %d portableText fields; at most %d are allowed',
                $rich,
                self::MAX_PORTABLE_TEXT_MAPPINGS,
            ));
        }
        $translation = $raw['translationOf'] ?? null;
        $translation = $translation instanceof stdClass ? get_object_vars($translation) : $translation;
        if (
            is_array($translation) && isset($translation['locale'], $raw['locale'])
            && mb_strtolower((string) $translation['locale']) === mb_strtolower((string) $raw['locale'])
        ) {
            $message = sprintf('translationOf.locale must differ from locale ("%s")', $raw['locale']);
            $this->problem('translationOf.locale', $message);
        }
        foreach ($this->rulesProblems($t) as $problem) {
            $this->problem('rules', $problem);
        }
        $publishAt = $t->publishAt();
        if (null !== $publishAt) {
            foreach (['post_date', 'post_status'] as $field) {
                if (array_key_exists($field, $fields)) {
                    $this->problem('publishAt', sprintf('A template with publishAt can\'t also map %s', $field));
                }
            }
            $this->dateFormat($publishAt['format'] ?? null, 'publishAt.format');
        }
        // template-format.md §11.2: publishedAt is the portable post date, so it can't share a template with
        // post_date, and it applies to posts only. Together with publishAt it is allowed (D15).
        $publishedAt = $t->publishedAt();
        if (null !== $publishedAt) {
            if (array_key_exists('post_date', $fields)) {
                $this->problem('publishedAt', 'A template with publishedAt can\'t also map post_date');
            }
            if (! in_array($t->entity(), ['post', null], true)) {
                $this->problem('publishedAt', 'publishedAt applies only to a post target');
            }
            $this->dateFormat($publishedAt['format'] ?? null, 'publishedAt.format');
        }
        if ([] !== $t->taxonomies() && ! in_array($t->entity(), ['post', null], true)) {
            $this->problem('taxonomies', 'taxonomies apply only to a post target');
        }
        foreach ($fields as $name => $mapping) {
            if ('date' !== ($mapping['type'] ?? null)) {
                continue;
            }
            $this->dateFormat($mapping['format'] ?? null, 'fields.' . $name . '.format');
            $this->dateFormat($mapping['output'] ?? null, 'fields.' . $name . '.output', true);
        }
        $this->fitChildren($t);
    }

    /**
     * What a template with `children` must fit (template-format.md §13.1, §13.6): a json, jsonl or xml source, a
     * post target on WordPress, each map's post type its own, and each map's paths, caps and date formats as at the
     * top level.
     */
    private function fitChildren(Template $t): void
    {
        $maps = $t->children();
        if ([] === $maps) {
            return;
        }
        $format = $t->format();
        if (! in_array($format, ['json', 'jsonl', 'xml'], true)) {
            // EmDash words it with its path, though the message names it too.
            $this->problems[] = new Problem(
                'children',
                'children needs a json, jsonl or xml source; CSV and XLSX records are flat',
                null,
                true,
            );
        }
        if (! in_array($t->entity(), ['post', null], true)) {
            $this->problem('children', 'children applies only to a post target');
        }
        $own = 'post' === $t->entity() ? (string) ($t->target()['postType'] ?? '') : null;
        $taken = [];
        foreach ($maps as $name => $map) {
            $at = 'children.' . $name;
            $target = $map['target'] ?? null;
            $target = $target instanceof stdClass ? get_object_vars($target) : $target;
            $postType = is_array($target) && is_string($target['postType'] ?? null) ? $target['postType'] : null;
            if (null !== $postType && $postType === $own) {
                $this->problem($at . '.target', 'a child map can\'t write to the template\'s post type');
            } elseif (null !== $postType && isset($taken[$postType])) {
                $this->problem($at . '.target', sprintf(
                    'a child map can\'t write to the same post type as child map "%s"',
                    $taken[$postType],
                ));
            }
            if (null !== $postType) {
                $taken[$postType] ??= $name;
            }
            if (in_array($format, ['json', 'jsonl', 'xml'], true)) {
                $paths = [];
                if (is_string($map['from'] ?? null)) {
                    $paths[] = [$at . '.from', $map['from']];
                }
                foreach (self::paths($t->child($name)) as [$where, $path]) {
                    $paths[] = [$at . '.' . $where, $path];
                }
                foreach ($paths as [$where, $path]) {
                    $problem = SourcePaths::pathProblem($path, $format);
                    if (null !== $problem) {
                        $this->problem($where, $problem);
                    }
                }
            }
            $fields = $t->child($name)->fields();
            $types = array_map(static fn (array $m): string => (string) ($m['type'] ?? ''), $fields);
            $media = count(array_filter(
                $types,
                static fn (string $type): bool => in_array($type, ['image', 'file'], true),
            ));
            if ($media > self::MAX_MEDIA_MAPPINGS) {
                $this->problem($at . '.fields', sprintf(
                    'The child map maps %d image and file fields; at most %d are allowed',
                    $media,
                    self::MAX_MEDIA_MAPPINGS,
                ));
            }
            foreach ($fields as $field => $mapping) {
                if ('blocks' === ($mapping['type'] ?? null)) {
                    // A block layout is the job's, read once for the template's own records (parity slice 10).
                    $this->problem($at . '.fields.' . $field, 'A child map can\'t fill a block layout');
                }
                if ('date' === ($mapping['type'] ?? null)) {
                    $this->dateFormat($mapping['format'] ?? null, $at . '.fields.' . $field . '.format');
                    $this->dateFormat($mapping['output'] ?? null, $at . '.fields.' . $field . '.output', true);
                }
            }
        }
    }

    /**
     * WordPress's token check of a date format (template-format.md §5). A named format is no tokens: `"unix"`,
     * `"unixMs"` and, where a format is read, `"rfc2822"` (§12.1, which `output` doesn't take).
     */
    private function dateFormat(mixed $format, string $path, bool $output = false): void
    {
        if (! is_string($format) || (LuxonFormat::isNamed($format) && ! ($output && Rfc2822::FORMAT === $format))) {
            return;
        }
        $token = LuxonFormat::unsupportedToken($format);
        if (null !== $token) {
            $this->problems[] = new Problem($path, sprintf(
                '"%s" is a date token Flux Importer for WordPress doesn\'t support: use the tokens listed in the '
                . 'template format, and quote literal letters (\'T\')',
                $token,
            ), 'unsupported_date_format');
        }
    }

    /**
     * `rulesProblems` (engine/template.ts).
     *
     * @return list<string>
     */
    private function rulesProblems(Template $t): array
    {
        $rules = $t->rules();
        if ([] === $rules) {
            return [];
        }
        $problems = [];
        $updates = isset($rules['updateFields']) || true === ($rules['protectEdited'] ?? null);
        if ('create' === ($rules['mode'] ?? null) && $updates) {
            $problems[] = 'rules.updateFields and rules.protectEdited apply to updates; mode create never updates';
        }
        $mapped = array_merge(
            array_map('strval', array_keys($t->fields())),
            null === $t->slug() ? [] : ['slug'],
            array_map(static fn (int|string $n): string => 'taxonomies.' . $n, array_keys($t->taxonomies())),
            $t->has('bylines') ? ['bylines'] : [],
            null === $t->publishedAt() ? [] : ['publishedAt'],
        );
        $seen = [];
        foreach (is_array($rules['updateFields'] ?? null) ? $rules['updateFields'] : [] as $name) {
            $name = (string) $name;
            if (isset($seen[$name])) {
                $problems[] = sprintf('rules.updateFields lists "%s" more than once', $name);
            } elseif (! in_array($name, $mapped, true)) {
                $problems[] = sprintf('rules.updateFields lists "%s", which the template does not map', $name);
            }
            $seen[$name] = true;
        }
        if (isset($rules['missing']) && 'post' !== ($t->entity() ?? 'post')) {
            // Parity slice 8 (spec M6): users and terms have no Trash and no status to unpublish.
            $problems[] = 'rules.missing applies only to a post target';
        }

        return $problems;
    }

    /**
     * Every `from` the template reads, with where it is (`templatePaths`).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function paths(Template $t): array
    {
        $raw = $t->toArray();
        $froms = [];
        $add = static function (string $where, mixed $mapping) use (&$froms): void {
            $mapping = $mapping instanceof stdClass ? get_object_vars($mapping) : $mapping;
            if (is_array($mapping) && is_string($mapping['from'] ?? null)) {
                $froms[$mapping['from']] ??= [$where . '.from', $mapping['from']];
            }
        };
        $add('key', $raw['key'] ?? null);
        $add('translationOf', $raw['translationOf'] ?? null);
        $add('slug', $raw['slug'] ?? null);
        $add('publishAt', $raw['publishAt'] ?? null);
        $add('publishedAt', $raw['publishedAt'] ?? null);
        foreach ($t->fields() as $name => $mapping) {
            $add('fields.' . $name, $mapping);
            if ('image' === ($mapping['type'] ?? null)) {
                $add('fields.' . $name . '.alt', $mapping['alt'] ?? null);
            }
        }
        foreach ($t->taxonomies() as $name => $mapping) {
            $add('taxonomies.' . $name, $mapping);
        }
        $add('bylines', $raw['bylines'] ?? null);

        return array_values($froms);
    }

    /**
     * Every expression, compiled and never evaluated; a problem names where it is (`source.filter`, `key.expr`).
     *
     * @param array<int|string, mixed> $raw
     */
    private function expressions(array $raw): void
    {
        $t = Template::fromValidated($raw);
        $compiler = new ExpressionCompiler();
        $compile = function (
            string $label,
            mixed $mapping,
            string $key = 'expr',
            bool $inChild = false
        ) use (
            $compiler,
        ): void {
            $mapping = $mapping instanceof stdClass ? get_object_vars($mapping) : $mapping;
            if (! is_array($mapping) || ! is_string($mapping[$key] ?? null)) {
                return;
            }
            $result = $compiler->compile($mapping[$key]);
            if (! $result instanceof CompiledExpression) {
                $this->problem($label, $result);
            } elseif (! $inChild && $result->readsParent()) {
                // template-format.md §13.1: only a child map binds $parent.
                $this->problem($label, '$parent is only available in a child map');
            }
        };
        $compile('source.filter', $t->source(), 'filter');
        $compile('key.expr', $raw['key'] ?? null);
        $compile('slug.expr', $raw['slug'] ?? null);
        $compile('translationOf.expr', $raw['translationOf'] ?? null);
        $compile('publishAt.expr', $raw['publishAt'] ?? null);
        $compile('publishedAt.expr', $raw['publishedAt'] ?? null);
        foreach ($t->fields() as $name => $mapping) {
            $compile('fields.' . $name . '.expr', $mapping);
            if ('image' === ($mapping['type'] ?? null)) {
                $compile('fields.' . $name . '.alt.expr', $mapping['alt'] ?? null);
            }
        }
        foreach ($t->taxonomies() as $name => $mapping) {
            $compile('taxonomies.' . $name . '.expr', $mapping);
        }
        $compile('bylines.expr', $raw['bylines'] ?? null);
        foreach ($t->children() as $name => $map) {
            $at = 'children.' . $name;
            $compile($at . '.expr', $map, 'expr', true);
            $compile($at . '.key.expr', $map['key'] ?? null, 'expr', true);
            $compile($at . '.slug.expr', $map['slug'] ?? null, 'expr', true);
            foreach ($t->child($name)->fields() as $field => $mapping) {
                $compile($at . '.fields.' . $field . '.expr', $mapping, 'expr', true);
                if ('image' === ($mapping['type'] ?? null)) {
                    $compile($at . '.fields.' . $field . '.alt.expr', $mapping['alt'] ?? null, 'expr', true);
                }
            }
        }
    }

    /**
     * `checkSource` (sources/readers.ts).
     *
     * @param array<int|string, mixed> $raw
     */
    private function source(array $raw): void
    {
        $t = Template::fromValidated($raw);
        $source = $t->source();
        $format = $t->format();
        if ('xlsx' !== $format) {
            foreach (['sheet', 'headerRow'] as $key) {
                if (array_key_exists($key, $source)) {
                    $this->problem('source.' . $key, sprintf('source.%s is only allowed for xlsx', $key));
                }
            }
        }
        $records = $t->records();
        if (in_array($format, ['csv', 'jsonl', 'xlsx'], true)) {
            if (null !== $records) {
                $this->problem('source.records', sprintf('source.records is not allowed for %s', $format));
            }
            return;
        }
        if (null === $records) {
            if ('xml' === $format) {
                $this->problem('source.records', 'source.records is required for xml, as in "feed/item"');
            }
            return;
        }
        $problem = SourcePaths::recordsPathProblem($records, $format);
        if (null !== $problem) {
            $this->problem('source.records', 'source.records: ' . $problem);
        }
    }

    private function problem(string $path, string $message): void
    {
        $this->problems[] = new Problem($path, $message);
    }

    /** `$key` may be an integer: PHP keeps a numeric object key such as "0" as one. */
    private static function join(string $path, string|int $key): string
    {
        return '' === $path ? (string) $key : $path . '.' . $key;
    }
}

// phpcs:enable
