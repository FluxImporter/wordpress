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

    public function test_mappings_of_later_slices_are_not_supported_yet(): void
    {
        $t = self::template([
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => [
                'meta:photo' => ['type' => 'image', 'from' => 'p'],
                'post_content' => ['type' => 'blocks', 'layout' => ['pattern' => 'x']],
            ],
        ]);

        $codes = array_map(static fn ($p) => $p->code, self::validator()->checkSite($t));

        self::assertSame(['not_supported_yet'], $codes, 'image and file mappings run since parity slice 9');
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

            public function timezone(): string
            {
                return $this->tz;
            }
        };

        return new TemplateValidator($site, []);
    }
}
