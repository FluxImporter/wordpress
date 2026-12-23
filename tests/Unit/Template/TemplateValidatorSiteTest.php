<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\TestCase;

/**
 * `checkSite` and `jobWarnings`: what stops or warns a job on one site (spec S1, template-format.md §5).
 */
final class TemplateValidatorSiteTest extends TestCase
{
    public function test_a_template_without_target_needs_one_on_wordpress(): void
    {
        $problems = self::validator()->checkSite(self::template([]));

        self::assertCount(1, $problems);
        self::assertSame('target_required', $problems[0]->code);
    }

    public function test_reports_unregistered_types_taxonomies_and_acf(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'product'],
            'fields' => ['acf:hero' => ['type' => 'text', 'from' => 'h']],
            'taxonomies' => ['genre' => ['from' => 'g'], 'post_tag' => ['from' => 't']],
        ]);

        self::assertSame([
            'target.postType: Post type "product" is not registered',
            'taxonomies.genre: Taxonomy "genre" does not exist',
            'taxonomies.post_tag: Taxonomy "post_tag" is not registered for post type "product"',
            'fields.acf:hero: Advanced Custom Fields is not active',
        ], array_map('strval', self::validator()->checkSite($t)));
    }

    public function test_a_child_map_is_checked_on_the_site_at_its_own_paths(): void
    {
        $t = self::template([
            'source' => ['format' => 'json'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'children' => [
                'sessions' => [
                    'from' => 'sessions',
                    'target' => ['entity' => 'post', 'postType' => 'session'],
                    'key' => ['from' => 'id'],
                    'fields' => ['acf:room' => ['type' => 'text', 'from' => 'room']],
                    'parent' => 'acf:course',
                ],
                'notes' => [
                    'from' => 'notes',
                    'key' => ['from' => 'id'],
                    'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
                    'parent' => 'post_parent',
                ],
            ],
        ]);

        self::assertSame([
            'children.sessions.target.postType: Post type "session" is not registered',
            'children.sessions.fields.acf:room: Advanced Custom Fields is not active',
            'children.sessions.parent: Advanced Custom Fields is not active',
            'children.notes.target: A child map needs a target on WordPress: a post type',
        ], array_map('strval', self::validator()->checkSite($t)));
    }

    public function test_numeric_taxonomy_names_are_checked_as_text(): void
    {
        // PHP keeps the keys "0" and "2024" as integers; the site is asked about them, and answers, as text.
        $json = '{"version": 1, "target": {"entity": "post", "postType": "post"}, "key": {"from": "id"}, '
            . '"fields": {"post_title": {"type": "text", "from": "title"}}, '
            . '"taxonomies": {"0": {"from": "a"}, "2024": {"from": "b"}}, "rules": {"updateFields": ["taxonomies.2024"]}}';
        $template = JsonValue::decodeTemplate($json);
        $validator = self::validator();

        self::assertSame([], array_map('strval', $validator->validate($template)));
        self::assertSame(
            ['taxonomies.0: Taxonomy "0" does not exist'],
            array_map('strval', $validator->checkSite(Template::fromValidated($template))),
        );
    }

    public function test_every_mapping_type_runs(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => [
                'meta:photo' => ['type' => 'image', 'from' => 'p'],
                'meta:ref' => ['type' => 'reference', 'from' => 'r'],
                'post_parent' => ['type' => 'reference', 'from' => 'r', 'match' => 'key'],
                'meta:related' => ['type' => 'reference', 'from' => 'r', 'match' => 'slug'],
                'post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'shop/plain']],
            ],
        ]);

        self::assertSame([], self::validator()->checkSite($t), 'image and file (slice 9), blocks (slice 10) and reference (slice 11)');
    }

    public function test_a_user_template_never_writes_capability_meta(): void
    {
        $t = self::template([
            'target' => ['entity' => 'user'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'login'],
                'meta:wp_capabilities' => ['type' => 'json', 'from' => 'caps'],
                'meta:wp_3_user_level' => ['type' => 'number', 'from' => 'level'],
                'meta:nickname' => ['type' => 'text', 'from' => 'nick'],
            ],
        ]);
        $posts = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title'], 'meta:wp_capabilities' => ['type' => 'text', 'from' => 'c']],
        ]);

        $problems = self::validator()->checkSite($t);

        self::assertSame(['fields.meta:wp_capabilities', 'fields.meta:wp_3_user_level'], array_map(static fn ($p) => $p->path, $problems));
        self::assertSame(['capability_meta', 'capability_meta'], array_map(static fn ($p) => $p->code, $problems));
        self::assertSame([], self::validator()->checkSite($posts), 'post meta grants nothing');
    }

    public function test_a_reference_needs_a_post_target_and_a_field_that_holds_ids(): void
    {
        $user = self::template([
            'target' => ['entity' => 'user'],
            'fields' => ['meta:friends' => ['type' => 'reference', 'from' => 'f']],
        ]);
        $term = self::template([
            'target' => ['entity' => 'term', 'taxonomy' => 'category'],
            'fields' => ['parent' => ['type' => 'reference', 'from' => 'f']],
        ]);
        $core = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'post_author' => ['type' => 'reference', 'from' => 'a'],
            ],
        ]);

        self::assertSame(
            ['fields.meta:friends: A reference links posts of the template\'s post type, so it needs a post target'],
            array_map('strval', self::validator()->checkSite($user)),
        );
        self::assertSame(
            ['fields.parent: A reference links posts of the template\'s post type, so it needs a post target'],
            array_map('strval', self::validator()->checkSite($term)),
        );
        self::assertSame(
            ['fields.post_author: post_author can\'t hold a reference; map it to post_parent, a meta: or acf: field'],
            array_map('strval', self::validator()->checkSite($core)),
        );
    }

    public function test_a_block_layout_must_exist_and_its_images_count_as_media(): void
    {
        $blocks = static fn (string $pattern, int $media): Template => self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => ['post_content' => ['type' => 'blocks', 'layout' => ['pattern' => $pattern]]] + array_combine(
                array_map(static fn (int $i): string => 'meta:photo' . $i, range(1, $media)),
                array_fill(0, $media, ['type' => 'image', 'from' => 'p']),
            ),
        ]);

        $missing = self::validator()->checkSite($blocks('shop/none', 1));
        self::assertSame(
            ['fields.post_content.layout.pattern: Pattern "shop/none" does not exist'],
            array_map('strval', $missing),
        );
        self::assertSame('layout_not_found', $missing[0]->code);
        self::assertSame([], self::validator()->checkSite($blocks('shop/product', 3)), '2 placeholders and 3 fields');
        self::assertSame(
            ['fields.post_content.layout.pattern: The layout has 2 image placeholders and the template maps 4 image and '
                . 'file fields; at most 5 are allowed together'],
            array_map('strval', self::validator()->checkSite($blocks('shop/product', 4))),
        );
    }

    public function test_placeholders_a_layout_leaves_as_written_are_warned(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => ['post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'shop/product']]],
        ]);

        self::assertSame([
            'core/html holds {{name}}, where placeholders are left as written',
            'core/group holds {{sku}}, where placeholders are left as written',
        ], self::validator()->jobWarnings($t));
    }

    public function test_partial_urls_and_nested_patterns_are_warned(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => ['post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'shop/partial']]],
        ]);

        self::assertSame([
            'core/html holds {{name}}, where placeholders are left as written',
            'core/image has {{sku}} inside a larger image URL; an image placeholder must be the whole URL, so it is left '
                . 'as written',
            'core/button has {{sku}} inside a larger link URL; a link placeholder inserts only a whole absolute URL, so '
                . 'it inserts nothing unless its value is one',
            'Synced pattern 12, used in the layout, holds {{name}}, {{price}}; placeholders inside a nested pattern are '
                . 'not filled',
        ], self::validator()->jobWarnings($t));
    }

    public function test_post_thumbnail_needs_a_post_type_with_featured_images(): void
    {
        $fields = ['post_thumbnail' => ['type' => 'image', 'from' => 'photo']];
        $post = self::template(['target' => ['entity' => 'post', 'postType' => 'post'], 'fields' => $fields]);
        $page = self::template(['target' => ['entity' => 'post', 'postType' => 'page'], 'fields' => $fields]);

        self::assertSame([], self::validator()->checkSite($post));
        $problems = self::validator()->checkSite($page);
        self::assertSame(
            [['fields.post_thumbnail', 'thumbnail_not_supported']],
            array_map(static fn ($p): array => [$p->path, $p->code], $problems),
        );
        self::assertSame(
            'fields.post_thumbnail: Post type "page" has no featured images, so post_thumbnail can\'t be written',
            (string) $problems[0],
        );
    }

    public function test_site_timezone_must_be_readable(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => ['post_date' => ['type' => 'date', 'from' => 'd', 'tz' => 'site']],
        ]);

        self::assertSame([], self::validator('Europe/Bucharest')->checkSite($t));
        self::assertStringContainsString('not a valid IANA timezone', (string) self::validator('Nowhere/Land')->checkSite($t)[0]);
    }

    public function test_warns_on_kept_keys_at_job_creation(): void
    {
        $validator = self::validator();

        self::assertSame([], $validator->jobWarnings(self::template([])));
        self::assertCount(1, $validator->jobWarnings(self::template(['bylines' => ['from' => 'a']])));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function template(array $extra): Template
    {
        return Template::fromValidated(array_merge([
            'version' => 1,
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ], $extra));
    }

    private static function validator(string $timezone = 'UTC'): TemplateValidator
    {
        $site = new class ($timezone) implements SiteInterface {
            public function __construct(private readonly string $tz)
            {
            }

            public function postTypeExists(string $postType): bool
            {
                return in_array($postType, ['post', 'page'], true);
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return in_array($taxonomy, ['category', 'post_tag', '2024'], true);
            }

            public function taxonomiesOf(string $postType): array
            {
                return 'post' === $postType ? ['category', 'post_tag', '2024'] : [];
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return 'category' === $taxonomy;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return 'post' === $postType;
            }

            public function layout(string $pattern): ?array
            {
                return match ($pattern) {
                    'shop/product' => ['images' => 2, 'unsupported' => ['core/html' => ['name', 'name'], 'core/group' => ['sku']]],
                    'shop/partial' => [
                        'images' => 0,
                        'unsupported' => ['core/image' => ['sku'], 'core/html' => ['name']],
                        'partialLinks' => ['core/button' => ['sku', 'sku']],
                        'partialImages' => ['core/image' => ['sku']],
                        'nested' => ['12' => ['name', 'price']],
                    ],
                    'shop/plain' => ['images' => 0, 'unsupported' => []],
                    default => null,
                };
            }

            public function timezone(): string
            {
                return $this->tz;
            }

            public function isCapabilityMeta(string $key): bool
            {
                return \FluxImporter\Template\FieldTarget::isCapabilityKey($key, 'wp_');
            }
        };

        return new TemplateValidator($site, []);
    }
}
