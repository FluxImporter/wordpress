<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\Remap;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\TemplateError;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\TestCase;

/**
 * EmDash's `engine/remap.ts` turned round (spec T3, T4): what an imported template needs on WordPress, and its
 * answers applied, `rules.updateFields` included.
 */
final class RemapTest extends TestCase
{
    public function test_an_emdash_template_asks_for_a_target_and_every_field(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];

        $needs = Remap::needs($body, true, self::validator());

        self::assertIsArray($needs);
        self::assertTrue($needs['target']);
        self::assertSame(
            ['title', 'excerpt', 'reading_minutes', 'featured', 'content'],
            array_column($needs['fields'], 'key'),
        );
        self::assertSame(['remap'], array_values(array_unique(array_column($needs['fields'], 'reason'))));
        self::assertSame([], $needs['taxonomies']);
        self::assertSame(['title', 'excerpt', 'reading_minutes', 'taxonomies.category'], $needs['updateFields']);
        self::assertSame(
            ['target', 'fields.title', 'fields.excerpt', 'fields.reading_minutes', 'fields.featured', 'fields.content'],
            array_map(static fn ($p): string => $p->path, Remap::problems($needs)),
        );
    }

    public function test_a_reference_is_told_it_links_the_template_post_type(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $body['fields']['author'] = ['type' => 'reference', 'from' => 'author_id', 'match' => 'key'];

        $needs = Remap::needs($body, true, self::validator());

        self::assertIsArray($needs);
        $messages = [];
        foreach (Remap::problems($needs) as $problem) {
            $messages[$problem->path] = $problem->message;
        }
        self::assertSame(
            'Choose where this field is written on WordPress. A reference there links posts of the template\'s own '
            . 'post type, not the collection it linked before',
            $messages['fields.author'],
        );
        self::assertSame('Choose where this field is written on WordPress', $messages['fields.title']);
    }

    public function test_apply_keeps_bylines_and_translation_of(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $body['bylines'] = ['from' => 'authors', 'match' => 'name'];
        $body['translationOf'] = ['from' => 'source_id', 'locale' => 'fr'];
        $needs = Remap::needs($body, true, self::validator());

        $applied = Remap::apply($body, TemplateFilesTest::answers(), $needs);

        self::assertSame(['from' => 'authors', 'match' => 'name'], $applied['bylines']);
        self::assertSame(['from' => 'source_id', 'locale' => 'fr'], $applied['translationOf']);
    }

    public function test_published_at_carries_over_to_a_post_target(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $body['publishedAt'] = ['from' => 'date_gmt', 'tz' => 'UTC'];
        $body['rules']['updateFields'][] = 'publishedAt';
        $needs = Remap::needs($body, true, self::validator());

        $applied = Remap::apply($body, TemplateFilesTest::answers(), $needs);

        self::assertSame(['from' => 'date_gmt', 'tz' => 'UTC'], $applied['publishedAt']);
        self::assertContains('publishedAt', $applied['rules']['updateFields']);
    }

    public function test_published_at_is_offered_to_drop_for_a_user_or_term_target(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $body['publishedAt'] = ['from' => 'date_gmt'];
        $body['rules']['updateFields'][] = 'publishedAt';
        $needs = Remap::needs($body, true, self::validator());
        $answers = [
            'target' => ['entity' => 'user'],
            'fields' => [
                'title'           => 'user_login',
                'excerpt'         => 'description',
                'reading_minutes' => 'meta:reading_minutes',
                'featured'        => 'meta:featured',
                'content'         => null,
            ],
            'taxonomies' => ['category' => null, 'tag' => null],
        ];

        $error = self::refusal(static fn () => Remap::apply($body, $answers, $needs));
        self::assertSame(['validation_error', 400], [$error->errorCode(), $error->status()]);
        self::assertSame(
            ['remap.publishedAt: publishedAt applies only to a post target; answer null to drop it'],
            $error->data()['problems'],
        );

        $answers['publishedAt'] = null;
        $applied = Remap::apply($body, $answers, $needs);
        self::assertArrayNotHasKey('publishedAt', $applied);
        self::assertSame(['user_login', 'description', 'meta:reading_minutes'], $applied['rules']['updateFields']);

        $error = self::refusal(static fn () => Remap::apply($body, ['publishedAt' => 'drop'] + $answers, $needs));
        self::assertSame(
            ['remap.publishedAt: Invalid input: expected null, to drop publishedAt'],
            $error->data()['problems'],
        );
    }

    public function test_dropping_published_at_asks_which_fields_to_update_when_none_are_left(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $body['publishedAt'] = ['from' => 'date_gmt'];
        $body['rules']['updateFields'] = ['publishedAt'];
        $answers = ['target' => ['entity' => 'term', 'taxonomy' => 'category'], 'publishedAt' => null]
            + TemplateFilesTest::answers();

        $error = self::refusal(static fn () => Remap::apply($body, $answers, null));

        self::assertSame(['remap_update_fields', 400], [$error->errorCode(), $error->status()]);
        $answers['updateFields'] = ['name'];
        $applied = Remap::apply($body, $answers, null);
        self::assertArrayNotHasKey('publishedAt', $applied);
        self::assertSame(['name'], $applied['rules']['updateFields']);
    }

    public function test_a_wordpress_template_with_its_target_asks_nothing(): void
    {
        $body = self::wordpressBody();

        self::assertNull(Remap::needs($body, false, self::validator()));
        self::assertNull(Remap::needs($body, true, self::validator()), 'its fields are WordPress targets');
        self::assertNull(Remap::needs([1, 2], true, self::validator()), 'not an object: left to the checks');
    }

    public function test_a_template_back_from_emdash_asks_for_the_fields_it_lacks(): void
    {
        $body = self::wordpressBody();
        $body['fields'] = ['title' => ['type' => 'text', 'from' => 'title'], 'meta:price' => ['type' => 'number', 'from' => 'p']];

        $needs = Remap::needs($body, true, self::validator());

        self::assertIsArray($needs);
        self::assertFalse($needs['target']);
        self::assertSame([['key' => 'title', 'type' => 'text', 'reason' => 'remap']], $needs['fields']);
        self::assertNull(Remap::needs($body, false, self::validator()), 'a file of this plugin is checked as created');
    }

    public function test_a_target_this_site_lacks_is_asked_for_a_foreign_file(): void
    {
        $body = self::wordpressBody();
        $body['target'] = ['entity' => 'post', 'postType' => 'book'];

        $needs = Remap::needs($body, true, self::validator());

        self::assertIsArray($needs);
        self::assertTrue($needs['target']);
        self::assertSame(['post_title'], array_column($needs['fields'], 'key'));
        self::assertNull(Remap::needs($body, false, self::validator()), 'the site check reports it for its own file');
    }

    public function test_taxonomy_names_wordpress_refuses_are_asked(): void
    {
        $body = self::wordpressBody();
        $long = 'a_' . str_repeat('x', 31);
        $body['taxonomies'] = ['genre' => ['from' => 'g'], $long => ['from' => 'h']];

        $needs = Remap::needs($body, false, self::validator());

        self::assertIsArray($needs);
        self::assertSame([$long], $needs['taxonomies']);
        self::assertSame('taxonomies.' . $long, Remap::problems($needs)[0]->path);
    }

    public function test_apply_renames_replaces_and_drops_in_order(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $needs = Remap::needs($body, true, self::validator());

        $out = Remap::apply($body, [
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'fields' => [
                'title'           => 'post_title',
                'excerpt'         => null,
                'reading_minutes' => 'meta:minutes',
                'featured'        => ['to' => 'meta:featured', 'mapping' => ['type' => 'text', 'from' => 'featured']],
                'content'         => 'post_content',
            ],
            'taxonomies' => ['tag' => 'post_tag'],
        ], $needs);

        self::assertSame(['post_title', 'meta:minutes', 'meta:featured', 'post_content'], array_keys($out['fields']));
        self::assertSame(['type' => 'text', 'from' => 'featured'], $out['fields']['meta:featured']);
        self::assertSame(['category', 'post_tag'], array_keys($out['taxonomies']));
        self::assertSame(['post_title', 'meta:minutes', 'taxonomies.category'], $out['rules']['updateFields']);
        self::assertSame(['entity' => 'post', 'postType' => 'post'], $out['target']);
        self::assertSame('posts', $out['collection'], 'collection and locale stay, unused');
        self::assertSame('en', $out['locale']);
        self::assertTrue($out['rules']['protectEdited']);
        self::assertSame(JsonValue::encode($body['publishAt']), JsonValue::encode($out['publishAt']));
    }

    public function test_apply_refuses_answers_that_do_not_fit(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $needs = Remap::needs($body, true, self::validator());
        $answers = TemplateFilesTest::answers();

        $unanswered = $answers;
        unset($unanswered['fields']['content']);
        $unanswered['fields']['nope'] = 'post_name';
        $error = self::refusal(static fn () => Remap::apply($body, $unanswered, $needs));
        self::assertSame(['validation_error', 400], [$error->errorCode(), $error->status()]);
        self::assertSame([
            'remap.fields.nope: the template maps no field "nope"',
            'remap.fields.content: answer with the WordPress target it writes to, or null to drop it',
        ], $error->data()['problems']);

        $twice = $answers;
        $twice['fields']['excerpt'] = 'post_title';
        $error = self::refusal(static fn () => Remap::apply($body, $twice, $needs));
        self::assertSame(['invalid_template', 400], [$error->errorCode(), $error->status()]);
        self::assertSame(['fields.post_title: the re-map maps "title" and "excerpt" here'], $error->data()['problems']);

        $error = self::refusal(static fn () => Remap::apply($body, ['fields' => ['title' => 'post_title']], $needs));
        self::assertSame('validation_error', $error->errorCode());
        self::assertSame(['remap.target: Invalid input: expected object, received undefined'], $error->data()['problems']);
        $error = self::refusal(static fn () => Remap::apply($body, ['target' => [], 'fields' => ['title' => 5]], $needs));
        self::assertSame('validation_error', $error->errorCode());
    }

    public function test_apply_asks_which_fields_to_update_when_none_are_left(): void
    {
        $body = TemplateFilesTest::emdashFile()['template'];
        $answers = TemplateFilesTest::answers();
        $answers['fields'] = ['title' => null, 'excerpt' => null, 'reading_minutes' => null] + $answers['fields'];
        $answers['taxonomies'] = ['category' => null];

        $error = self::refusal(static fn () => Remap::apply($body, $answers, null));

        self::assertSame(['remap_update_fields', 400], [$error->errorCode(), $error->status()]);
        self::assertSame(
            'Choose which fields to update: every entry of rules.updateFields was dropped',
            $error->getMessage(),
        );
        $answers['updateFields'] = ['meta:featured'];
        self::assertSame(['meta:featured'], Remap::apply($body, $answers, null)['rules']['updateFields']);
    }

    private static function refusal(callable $call): TemplateError
    {
        try {
            $call();
        } catch (TemplateError $e) {
            return $e;
        }
        self::fail('Expected a TemplateError');
    }

    /**
     * @return array<string, mixed>
     */
    private static function wordpressBody(): array
    {
        return [
            'version' => 1,
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'id'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'title']],
        ];
    }

    private static function validator(): TemplateValidator
    {
        $site = new class implements SiteInterface {
            public function postTypeExists(string $postType): bool
            {
                return 'post' === $postType;
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return in_array($taxonomy, ['category', 'post_tag'], true);
            }

            public function taxonomiesOf(string $postType): array
            {
                return ['category', 'post_tag'];
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return false;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return true;
            }

            public function layout(string $pattern): ?array
            {
                return null;
            }

            public function timezone(): string
            {
                return 'UTC';
            }

            public function isCapabilityMeta(string $key): bool
            {
                return \FluxImporter\Template\FieldTarget::isCapabilityKey($key, 'wp_');
            }
        };

        return new TemplateValidator($site, []);
    }
}
