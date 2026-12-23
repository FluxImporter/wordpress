<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\Problem;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Strict validation (template-format.md §1-§5): every key template v1 defines, `target`, the WordPress field targets
 * and `blocks` pass; any other key is refused with EmDash's path and zod's message.
 */
final class TemplateValidatorTest extends TestCase
{
    private const PAGE = __DIR__ . '/../../Fixtures/templates/emdash-page/';

    /**
     * @return array<string, array{0: string}>
     */
    public static function pageTemplates(): array
    {
        $rows = [];
        foreach (glob(self::PAGE . '*.json') ?: [] as $file) {
            $rows[basename($file, '.json')] = [$file];
        }

        return $rows;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function wordpressExamples(): array
    {
        return [
            '§2 books' => [<<<'JSON'
                {
                  "version": 1,
                  "source": { "format": "csv" },
                  "target": { "entity": "post", "postType": "book" },
                  "key": { "from": "isbn" },
                  "slug": { "from": "title" },
                  "fields": {
                    "post_title": { "type": "text", "from": "title" },
                    "post_excerpt": { "type": "text", "from": "summary" }
                  },
                  "taxonomies": {
                    "genre": { "from": "genres", "separator": ";", "create": true }
                  },
                  "rules": { "mode": "upsert" }
                }
                JSON],
            '§3 products' => [<<<'JSON'
                {
                  "version": 1,
                  "source": { "format": "json", "records": "data.products" },
                  "target": { "entity": "post", "postType": "product" },
                  "key": { "from": "sku" },
                  "fields": {
                    "post_title": { "type": "text", "from": "name" },
                    "post_status": { "type": "text", "expr": "active ? 'publish' : 'draft'" },
                    "meta:price": { "type": "number", "from": "price.amount" },
                    "meta:_external_url": { "type": "text", "from": "url" },
                    "acf:release_date": { "type": "date", "from": "released", "format": "dd/MM/yyyy", "output": "yyyyMMdd" }
                  },
                  "rules": { "mode": "upsert", "updateFields": ["meta:price"] }
                }
                JSON],
            '§4 block layout' => [<<<'JSON'
                {
                  "version": 1,
                  "source": { "format": "csv", "filter": "status = 'active'" },
                  "target": { "entity": "post", "postType": "page" },
                  "key": { "from": "sku" },
                  "slug": { "from": "name" },
                  "fields": {
                    "post_title": { "type": "text", "from": "name" },
                    "post_content": { "type": "blocks", "layout": { "pattern": "42" } },
                    "meta:sku": { "type": "text", "from": "sku" }
                  },
                  "rules": { "mode": "upsert", "protectEdited": true }
                }
                JSON],
        ];
    }

    #[DataProvider('pageTemplates')]
    public function test_accepts_every_template_on_the_emdash_page(string $file): void
    {
        $json = file_get_contents($file);
        self::assertIsString($json);

        self::assertSame([], self::strings((new TemplateValidator())->validate(JsonValue::decode($json))));
    }

    #[DataProvider('wordpressExamples')]
    public function test_accepts_the_three_wordpress_examples(string $json): void
    {
        self::assertSame([], self::strings((new TemplateValidator())->validate(JsonValue::decode($json))));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function unknownKeys(): array
    {
        $field = ['type' => 'text', 'from' => 'name'];
        $base = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => $field],
        ];

        return [
            'top level' => [
                $base + ['extra' => 1],
                ['template: Unrecognized key: "extra"'],
            ],
            'two at the top level' => [
                $base + ['a' => 1, 'b' => 2],
                ['template: Unrecognized keys: "a", "b"'],
            ],
            'in a mapping' => [
                array_replace($base, ['fields' => ['post_title' => $field + ['trim' => true]]]),
                ['fields.post_title: Unrecognized key: "trim"'],
            ],
            'in source' => [
                $base + ['source' => ['format' => 'csv', 'delimiter' => ';']],
                ['source: Unrecognized key: "delimiter"'],
            ],
            'in target' => [
                array_replace($base, ['target' => ['entity' => 'post', 'postType' => 'post', 'status' => 'x']]),
                ['target: Unrecognized key: "status"'],
            ],
            'in rules.missing' => [
                $base + ['rules' => ['owner' => 'feed', 'missing' => ['action' => 'trash', 'delete' => true]]],
                ['rules.missing: Unrecognized key: "delete"'],
            ],
            'in a taxonomy' => [
                $base + ['taxonomies' => ['category' => ['from' => 'c', 'parent' => 'x']]],
                ['taxonomies.category: Unrecognized key: "parent"'],
            ],
            'in a block layout' => [
                array_replace($base, ['fields' => [
                    'post_title' => $field,
                    'post_content' => ['type' => 'blocks', 'layout' => ['pattern' => '42', 'page' => 7]],
                ]]),
                ['fields.post_content.layout: Unrecognized key: "page"'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $template
     * @param list<string>         $problems
     */
    #[DataProvider('unknownKeys')]
    public function test_refuses_unknown_keys_with_path(array $template, array $problems): void
    {
        self::assertSame($problems, self::strings((new TemplateValidator())->validate($template)));
    }

    public function test_child_maps_wordpress_only_problems(): void
    {
        $map = static fn (array $extra): array => $extra + [
            'from' => 'items',
            'target' => ['entity' => 'post', 'postType' => 'item'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'parent' => 'meta:_owner',
        ];
        $template = static fn (array $target, array $children): array => [
            'version' => 1,
            'source' => ['format' => 'json'],
            'target' => $target,
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'children' => $children,
        ];
        $validator = new TemplateValidator();

        self::assertSame([], self::strings($validator->validate($template(
            ['entity' => 'post', 'postType' => 'post'],
            ['items' => $map([])],
        ))));
        $term = ['fields' => ['name' => ['type' => 'text', 'from' => 'title']]] + $template(
            ['entity' => 'term', 'taxonomy' => 'category'],
            ['items' => $map([])],
        );
        self::assertSame(['children applies only to a post target'], self::strings($validator->validate($term)));
        self::assertSame(
            ["children.items.target: a child map can't write to the template's post type"],
            self::strings($validator->validate($template(['entity' => 'post', 'postType' => 'item'], [
                'items' => $map([]),
            ]))),
        );
        self::assertSame(
            ['children.more.target: a child map can\'t write to the same post type as child map "items"'],
            self::strings($validator->validate($template(['entity' => 'post', 'postType' => 'post'], [
                'items' => $map([]),
                'more' => $map([]),
            ]))),
        );
        self::assertSame(
            ["children.items.target.entity: A child is a post: users and terms can't be children"],
            self::strings($validator->validate($template(
                ['entity' => 'post', 'postType' => 'post'],
                ['items' => $map([
                    'target' => ['entity' => 'user'],
                    'fields' => ['meta:x' => ['type' => 'text', 'from' => 'x']],
                ])],
            ))),
        );
        self::assertSame(
            ["children.items.parent: post_title can't hold the parent link; use post_parent, a meta:, acf: or prefixed field"],
            self::strings($validator->validate($template(
                ['entity' => 'post', 'postType' => 'post'],
                ['items' => $map(['parent' => 'post_title', 'fields' => ['meta:x' => ['type' => 'text', 'from' => 'x']]])],
            ))),
        );
        self::assertSame(
            ["children.items.fields.post_content: A child map can't fill a block layout"],
            self::strings($validator->validate($template(
                ['entity' => 'post', 'postType' => 'post'],
                ['items' => $map(['fields' => ['post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'a/b']]]])],
            ))),
        );
    }

    public function test_keeps_collection_locale_bylines_translationOf(): void
    {
        $template = [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'collection' => 'posts',
            'locale' => 'en',
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'bylines' => ['from' => 'authors', 'match' => 'name'],
            'translationOf' => ['from' => 'source_id', 'locale' => 'fr'],
        ];
        $validator = new TemplateValidator();

        self::assertSame([], self::strings($validator->validate($template)));
        self::assertSame($template, Template::fromValidated($template)->toArray());

        $warnings = $validator->jobWarnings(Template::fromValidated($template));
        self::assertCount(2, $warnings);
        self::assertStringContainsString('bylines', $warnings[0]);
        self::assertStringContainsString('translationOf', $warnings[1]);
    }

    public function test_still_checks_collection_and_locale_it_ignores(): void
    {
        $template = [
            'version' => 1,
            'collection' => 'Posts',
            'locale' => '',
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ];

        self::assertSame(
            [
                'collection: Invalid string: must match pattern /^[a-z][a-z0-9_]{0,62}$/',
                'locale: Too small: expected string to have >=1 characters',
            ],
            self::strings((new TemplateValidator())->validate($template)),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function localisedTokens(): array
    {
        return [
            'D' => ['D', 'fields.when.format'],
            'DD' => ['DD', 'fields.when.format'],
            'tt' => ['tt', 'fields.when.format'],
            'f' => ['f', 'fields.when.format'],
            'FFFF in output' => ['FFFF', 'fields.when.output'],
            'T unquoted' => ['yyyy-MM-ddTHH:mm', 'fields.when.format'],
        ];
    }

    #[DataProvider('localisedTokens')]
    public function test_refuses_localised_date_tokens(string $format, string $path): void
    {
        $key = str_ends_with($path, 'output') ? 'output' : 'format';
        $template = [
            'version' => 1,
            'key' => ['from' => 'id'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'when' => ['type' => 'date', 'from' => 'when', $key => $format],
            ],
        ];

        $problems = (new TemplateValidator())->validate($template);

        self::assertCount(1, $problems);
        self::assertSame($path, $problems[0]->path);
        self::assertSame('unsupported_date_format', $problems[0]->code);
    }

    public function test_accepts_quoted_literals_and_supported_tokens(): void
    {
        $template = [
            'version' => 1,
            'key' => ['from' => 'id'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'meta:when' => [
                    'type' => 'date',
                    'from' => 'when',
                    'format' => "yyyy-MM-dd'T'HH:mm:ss.SSS ZZ",
                    'output' => "EEEE d MMMM yyyy 'at' h:mm a",
                ],
            ],
            'publishAt' => ['from' => 'go', 'format' => 'dd/MM/yy HH:mm', 'tz' => 'site'],
        ];

        self::assertSame([], self::strings((new TemplateValidator())->validate($template)));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function fieldTargets(): array
    {
        $text = ['type' => 'text', 'from' => 'x'];
        $post = ['entity' => 'post', 'postType' => 'post'];

        return [
            'a meta key without its prefix' => [$post, ['price' => $text], ['fields.price: "price" is not a core field of a post; meta keys take the "meta:" prefix']],
            'post_name' => [$post, ['post_name' => $text], ['fields.post_name: "post_name" is written by the top-level "slug"']],
            'empty meta key' => [$post, ['meta:' => $text], ['fields.meta:: A meta key is 1 to 195 characters']],
            'unregistered prefix' => [$post, ['woo:price' => $text], ['fields.woo:price: No destination is registered for the prefix "woo"']],
            'a user field on a post' => [$post, ['user_email' => $text], ['fields.user_email: "user_email" is not a core field of a post; meta keys take the "meta:" prefix']],
            'a term field on a term' => [['entity' => 'term', 'taxonomy' => 'category'], ['name' => $text, 'description' => $text], []],
            'a user field on a user' => [['entity' => 'user'], ['user_login' => $text, 'role' => $text, 'meta:x' => $text], []],
            'blocks outside post_content' => [$post, ['post_excerpt' => ['type' => 'blocks', 'layout' => ['pattern' => 'a/b']]], ['fields.post_excerpt: "blocks" is only for post_content of a post target']],
            'blocks with from' => [$post, ['post_content' => ['type' => 'blocks', 'from' => 'x', 'layout' => ['pattern' => 'a/b']]], ['fields.post_content: Unrecognized key: "from"']],
        ];
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $fields
     * @param list<string>         $problems
     */
    #[DataProvider('fieldTargets')]
    public function test_checks_field_targets_against_the_entity(array $target, array $fields, array $problems): void
    {
        $template = ['version' => 1, 'target' => $target, 'key' => ['from' => 'id'], 'fields' => $fields];

        self::assertSame($problems, self::strings((new TemplateValidator())->validate($template)));
    }

    public function test_refuses_publish_at_with_post_status(): void
    {
        $template = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_status' => ['type' => 'text', 'from' => 's']],
            'publishAt' => ['from' => 'when'],
        ];

        self::assertSame(
            ['publishAt: A template with publishAt can\'t also map post_status'],
            self::strings((new TemplateValidator())->validate($template)),
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function acceptedPublishedAt(): array
    {
        return [
            'from' => [['publishedAt' => ['from' => 'date_gmt']]],
            'expr' => [['publishedAt' => ['expr' => "status in ['publish', 'private'] ? date_gmt : null"]]],
            'format and tz' => [['publishedAt' => ['from' => 'd', 'format' => 'yyyy-MM-dd HH:mm:ss', 'tz' => 'UTC']]],
            'tz site' => [['publishedAt' => ['from' => 'd', 'tz' => 'site']]],
            'unix' => [['publishedAt' => ['from' => 'd', 'format' => 'unix']]],
            'with publishAt (D15)' => [['publishAt' => ['from' => 'd'], 'publishedAt' => ['from' => 'd']]],
            'listed in updateFields' => [[
                'publishedAt' => ['from' => 'd'],
                'rules' => ['updateFields' => ['post_title', 'publishedAt']],
            ]],
        ];
    }

    /**
     * publishedAt (template-format.md §11.2) is valid on a post target, with or without publishAt, and needs no job
     * option, so `publish: false` is the job's business.
     *
     * @param array<string, mixed> $extra
     */
    #[DataProvider('acceptedPublishedAt')]
    public function test_accepts_published_at(array $extra): void
    {
        $template = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 't']],
        ] + $extra;

        self::assertSame([], self::strings((new TemplateValidator())->validate($template)));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function refusedPublishedAt(): array
    {
        $post = ['entity' => 'post', 'postType' => 'post'];
        $title = ['post_title' => ['type' => 'text', 'from' => 't']];

        return [
            'both sources' => [
                ['target' => $post, 'fields' => $title, 'publishedAt' => ['from' => 'd', 'expr' => 'd']],
                ['publishedAt: Set exactly one of "from" and "expr"'],
            ],
            'neither source' => [
                ['target' => $post, 'fields' => $title, 'publishedAt' => ['tz' => 'UTC']],
                ['publishedAt: Set exactly one of "from" and "expr"'],
            ],
            // zod reports an unknown key at its object, with the key in the message, as for publishAt.
            'an unknown key' => [
                ['target' => $post, 'fields' => $title, 'publishedAt' => ['from' => 'd', 'output' => 'yyyy']],
                ['publishedAt: Unrecognized key: "output"'],
            ],
            'an unknown timezone' => [
                ['target' => $post, 'fields' => $title, 'publishedAt' => ['from' => 'd', 'tz' => 'Mars/Base']],
                ['publishedAt.tz: Unknown timezone'],
            ],
            'with post_date' => [
                [
                    'target' => $post,
                    'fields' => $title + ['post_date' => ['type' => 'date', 'from' => 'd']],
                    'publishedAt' => ['from' => 'd'],
                ],
                ['publishedAt: A template with publishedAt can\'t also map post_date'],
            ],
            'a user target' => [
                [
                    'target' => ['entity' => 'user'],
                    'fields' => ['user_login' => ['type' => 'text', 'from' => 'l']],
                    'publishedAt' => ['from' => 'd'],
                ],
                ['publishedAt applies only to a post target'],
            ],
            'a term target' => [
                [
                    'target' => ['entity' => 'term', 'taxonomy' => 'category'],
                    'fields' => ['name' => ['type' => 'text', 'from' => 'n']],
                    'publishedAt' => ['from' => 'd'],
                ],
                ['publishedAt applies only to a post target'],
            ],
            'updateFields without the key' => [
                ['target' => $post, 'fields' => $title, 'rules' => ['updateFields' => ['publishedAt']]],
                ['rules: rules.updateFields lists "publishedAt", which the template does not map'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<string>         $problems
     */
    #[DataProvider('refusedPublishedAt')]
    public function test_refuses_published_at(array $extra, array $problems): void
    {
        $template = ['version' => 1, 'key' => ['from' => 'id']] + $extra;

        self::assertSame($problems, self::strings((new TemplateValidator())->validate($template)));
    }

    public function test_refuses_an_unsupported_published_at_token(): void
    {
        $template = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 't']],
            'publishedAt' => ['from' => 'd', 'format' => 'DD'],
        ];

        $problems = (new TemplateValidator())->validate($template);

        self::assertCount(1, $problems);
        self::assertSame(['publishedAt.format', 'unsupported_date_format'], [$problems[0]->path, $problems[0]->code]);
    }

    public function test_compiles_the_published_at_expression(): void
    {
        $template = [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 't']],
            'publishedAt' => ['expr' => 'date_gmt +'],
        ];

        $problems = (new TemplateValidator())->validate($template);

        self::assertCount(1, $problems);
        self::assertSame('publishedAt.expr', $problems[0]->path);
    }

    public function test_refuses_an_empty_json_array_where_an_object_is_expected(): void
    {
        // Decoded JSON keeps `{}` (stdClass) apart from `[]`, as zod does.
        $validator = new TemplateValidator();
        $base = '"version": 1, "key": {"from": "id"}, "fields": {"t": {"type": "text", "from": "t"}}';

        self::assertSame(
            ['source: Invalid input: expected object, received array'],
            self::strings($validator->validate(JsonValue::decode('{' . $base . ', "source": []}'))),
        );
        self::assertSame(
            ['rules: Invalid input: expected object, received array'],
            self::strings($validator->validate(JsonValue::decode('{' . $base . ', "rules": []}'))),
        );
        self::assertSame(
            ['fields: Invalid input: expected record, received array'],
            self::strings($validator->validate(JsonValue::decode('{"version": 1, "key": {"from": "id"}, "fields": []}'))),
        );
        self::assertSame([], self::strings($validator->validate(JsonValue::decode('{' . $base . ', "rules": {}}'))));
    }

    /**
     * EmDash's `templateShapeProblems` on each template (a probe of the emdash engine at 0a33001): numeric keys are
     * object keys, as JSON has them.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function numericKeys(): array
    {
        $base = '"version": 1, "collection": "posts", "locale": "en", "key": {"from": "k"}';
        $title = '"title": {"type": "text", "from": "t"}';

        return [
            'map keys 0 and 1' => [
                '{' . $base . ', "fields": {"status": {"type": "select", "from": "s", "map": {"0": "draft", "1": "publish"}}}}',
                [],
            ],
            'map key 1' => ['{' . $base . ', "fields": {"status": {"type": "select", "from": "s", "map": {"1": "publish"}}}}', []],
            'map keys out of order' => ['{' . $base . ', "fields": {"s": {"type": "select", "from": "s", "map": {"2": "b", "0": "a"}}}}', []],
            'map as an array' => [
                '{' . $base . ', "fields": {"status": {"type": "select", "from": "s", "map": ["draft"]}}}',
                ['fields.status.map: Invalid input: expected record, received array'],
            ],
            'field 0' => ['{' . $base . ', "fields": {"0": {"type": "text", "from": "t"}}}', ['fields.0: Invalid field name "0"']],
            'field 2' => ['{' . $base . ', "fields": {"2": {"type": "text", "from": "t"}}}', ['fields.2: Invalid field name "2"']],
            'fields 0 and 1' => [
                '{' . $base . ', "fields": {"0": {"type": "text", "from": "t"}, "1": {"type": "text", "from": "u"}}}',
                ['fields.0: Invalid field name "0"', 'fields.1: Invalid field name "1"'],
            ],
            // EmDash refuses the name (its slug rule); WordPress takes WordPress's taxonomy names, digits included
            // (template-format.md §2), and leaves an unregistered one to checkSite.
            'taxonomy 0' => ['{' . $base . ', "fields": {' . $title . '}, "taxonomies": {"0": {"from": "c"}}}', []],
            'top-level key 0' => ['{' . $base . ', "fields": {' . $title . '}, "0": 1}', ['template: Unrecognized key: "0"']],
        ];
    }

    /**
     * @param list<string> $problems
     */
    #[DataProvider('numericKeys')]
    public function test_numeric_keys_are_object_keys_as_in_emdash(string $json, array $problems): void
    {
        self::assertSame($problems, self::strings((new TemplateValidator())->validate(JsonValue::decodeTemplate($json))));
    }

    public function test_reports_emdash_shape_problems(): void
    {
        $template = [
            'version' => 2,
            'source' => ['format' => 'jsonl', 'records' => 'a'],
            'key' => ['from' => 'id', 'expr' => 'id'],
            'fields' => [
                'price' => ['type' => 'number', 'from' => 'p', 'decimal' => ',', 'thousands' => ','],
            ],
        ];

        self::assertSame(
            ['version: Invalid input: expected 1', 'key: Set exactly one of "from" and "expr"', 'fields.price: thousands must differ from decimal'],
            self::strings((new TemplateValidator())->validate($template)),
        );
        $valid = [
            'version' => 1,
            'source' => ['format' => 'jsonl', 'records' => 'a'],
            'key' => ['from' => 'id'],
            'fields' => ['price' => ['type' => 'number', 'from' => 'p']],
        ];
        self::assertSame(
            ['source.records is not allowed for jsonl'],
            self::strings((new TemplateValidator())->validate($valid)),
        );
    }

    /**
     * @param  list<Problem> $problems
     * @return list<string>
     */
    private static function strings(array $problems): array
    {
        return array_map(static fn (Problem $p): string => (string) $p, $problems);
    }

    public function test_media_mappings_write_only_attachment_ids(): void
    {
        $template = static fn (string $name, array $mapping, string $entity = 'post'): array => [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => 'post' === $entity ? ['entity' => 'post', 'postType' => 'post'] : ['entity' => $entity],
            'key' => ['from' => 'id'],
            'fields' => [$name => $mapping],
        ];
        $problems = static fn (array $t): array => array_map('strval', (new TemplateValidator())->validate($t));

        self::assertSame([], $problems($template('post_thumbnail', ['type' => 'image', 'from' => 'p'])));
        self::assertSame([], $problems($template('meta:manual', ['type' => 'file', 'from' => 'p'])));
        self::assertSame(
            ['fields.post_thumbnail.type: post_thumbnail takes only an image mapping'],
            $problems($template('post_thumbnail', ['type' => 'file', 'from' => 'p'])),
        );
        self::assertSame(
            ['fields.post_title.type: An image or file mapping writes an attachment id, which "post_title" can\'t hold: '
                . 'map it to post_thumbnail, or a meta:, acf: or prefixed field'],
            $problems($template('post_title', ['type' => 'image', 'from' => 'p'])),
        );
        self::assertSame(
            ['fields.description.type: An image or file mapping writes an attachment id, which "description" can\'t '
                . 'hold: map it to a meta:, acf: or prefixed field'],
            $problems($template('description', ['type' => 'file', 'from' => 'p'], 'user')),
        );
    }
}
