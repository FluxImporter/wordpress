<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Template\Problem;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\Media\MediaImporterTest;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `allowedTags` on a `portableText` mapping (Task 25, template-format.md §5): an image outside the list never reaches
 * the media pipeline, and the option is validated as EmDash validates it.
 */
final class AllowedTagsTest extends TestCase
{
    use JobFixtures;

    private ?MediaServer $server = null;

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
            $this->removeTempFiles();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @param  array<string, mixed> $body The `post_content` mapping's options.
     * @return array<string, mixed>
     */
    private static function template(array $body): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'post_content' => $body + ['type' => 'portableText', 'from' => 'body'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed> $body
     * @return list<string> Each problem as `path: message`.
     */
    private static function problems(array $body): array
    {
        return array_map(
            static fn (Problem $p): string => $p->path . ': ' . $p->message,
            (new TemplateValidator())->validate(self::template($body)),
        );
    }

    public function test_img_outside_list_dropped_without_download(): void
    {
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/pics/sun.png' => ['body' => MediaServer::png(250, 200, 0), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $src = $this->server->url('/pics/sun.png');
        $html = '<p>Morning <img src="' . $src . '" alt="Sun"> <em>sun</em></p>';
        $csv = "id,title,body\nA1,Story," . '"' . str_replace('"', '""', $html) . "\"\n";

        $without = $this->saveTemplate('Allowed tags without img', self::template([
            'format' => 'html',
            'allowedTags' => ['p'],
        ]));
        $job = $this->import($without, $this->upload($csv));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        self::assertSame('<p>Morning  sun</p>', self::postFor('A1')->post_content);
        self::assertSame(0, $this->server->hits(), 'nothing is downloaded');
        self::assertSame([], MediaImporterTest::importedIds());
        self::assertSame(
            [['field' => 'post_content', 'code' => 'removed_markup', 'message' => 'Kept the text of 2 elements outside allowedTags']],
            array_map(
                static fn (array $w): array => array_intersect_key($w, ['field' => 1, 'code' => 1, 'message' => 1]),
                self::rows((int) $job['id'])[0]->warnings,
            ),
        );

        $with = $this->saveTemplate('Allowed tags with img', self::template([
            'format' => 'html',
            'allowedTags' => ['p', 'img'],
        ]));
        $csv = str_replace('A1', 'A2', $csv);
        $kept = $this->import($with, $this->upload($csv));

        self::assertSame(1, $kept['counters']['created'], (string) wp_json_encode($kept));
        self::assertSame(1, $this->server->hits('/pics/sun.png'), 'a listed img is imported as before');
        self::assertStringContainsString('wp-image-', self::postFor('A2')->post_content);
    }

    public function test_allowed_tags_refused_with_text_format(): void
    {
        self::assertSame(
            ['fields.post_content.allowedTags: allowedTags needs format "html" or "markdown"'],
            self::problems(['format' => 'text', 'allowedTags' => ['p']]),
        );
        self::assertSame([], self::problems(['format' => 'html', 'allowedTags' => ['p', 'p', 'img']]));
        self::assertSame([], self::problems(['format' => 'markdown', 'allowedTags' => []]));
    }

    public function test_tag_outside_fixed_set_refused(): void
    {
        $outside = 'Not a tag allowedTags accepts (see template-format.md section 5)';

        self::assertSame(
            [
                'fields.post_content.allowedTags.1: ' . $outside,
                'fields.post_content.allowedTags.2: Invalid input: expected string, received number',
                'fields.post_content.allowedTags.3: ' . $outside,
            ],
            self::problems(['format' => 'html', 'allowedTags' => ['p', 'h1', 3, 'P']]),
        );
        self::assertSame(
            ['fields.post_content.allowedTags: Invalid input: expected array, received string'],
            self::problems(['format' => 'html', 'allowedTags' => 'p']),
        );
        self::assertSame(
            [
                'fields.post_content.allowedTags.0: ' . $outside,
                'fields.post_content.allowedTags: allowedTags needs format "html" or "markdown"',
            ],
            self::problems(['format' => 'text', 'allowedTags' => ['table']]),
        );
    }
}
