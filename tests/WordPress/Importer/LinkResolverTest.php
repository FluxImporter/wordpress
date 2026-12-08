<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Importer;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\LinkResolver;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Template;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `LinkResolver` on its own (parity slice 11, spec D7-D11): the values it leaves, empties and refuses. The jobs tests
 * (`ReferencesTest`, `AuthorsTest`, `UsersTest`, `TermsTest`) cover each lookup through a whole import.
 */
final class LinkResolverTest extends TestCase
{
    public function test_values_it_does_not_look_up_are_left_alone(): void
    {
        $mapped = self::mapped(['post_title' => 'Lamp', 'menu_order' => 3, 'meta:author' => 'nobody', 'post_author' => null]);

        (new LinkResolver())->resolve(self::template('post', [
            'post_title' => 'text',
            'menu_order' => 'number',
            'meta:author' => 'text',
            'post_author' => 'text',
        ]), $mapped);

        self::assertSame([], $mapped->errors);
        self::assertSame(['post_title' => 'Lamp', 'menu_order' => 3, 'meta:author' => 'nobody', 'post_author' => null], $mapped->fields);
    }

    public function test_an_object_is_not_scalar_and_blank_text_is_empty(): void
    {
        $mapped = self::mapped(['post_author' => JsonValue::decode('{"id": 1}'), 'post_parent' => '   ']);

        (new LinkResolver())->resolve(self::template('post', ['post_author' => 'json', 'post_parent' => 'text']), $mapped);

        self::assertSame([['field' => 'post_author', 'code' => 'not_scalar', 'message' => 'Expected a single value, found an object or array']], $mapped->errors);
        self::assertNull($mapped->fields['post_parent']);
    }

    public function test_a_number_is_an_id_and_zero_the_top_level(): void
    {
        $page = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'Page', 'post_status' => 'draft']);
        $admin = self::mapped(['post_author' => 1, 'post_parent' => $page]);
        $top = self::mapped(['post_parent' => 0]);
        $template = self::template('post', ['post_author' => 'number', 'post_parent' => 'number'], 'page');

        (new LinkResolver())->resolve($template, $admin);
        (new LinkResolver())->resolve($template, $top);

        self::assertSame(['post_author' => 1, 'post_parent' => $page], $admin->fields, 'a draft is a post of the type');
        self::assertSame(['post_parent' => 0], $top->fields);
    }

    public function test_the_planned_key_is_asked_only_for_a_key_reference_that_finds_nothing(): void
    {
        $asked = [];
        $planned = static function (string $key) use (&$asked): bool {
            $asked[] = $key;
            return 'NEW' === $key;
        };
        $mapped = self::mapped(['post_parent' => ['NEW'], 'meta:ids' => ['999999999']]);
        $t = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'id'],
            'fields' => [
                'post_parent' => ['type' => 'reference', 'from' => 'p', 'match' => 'key'],
                'meta:ids' => ['type' => 'reference', 'from' => 'i'],
            ],
        ]);

        (new LinkResolver())->resolve($t, $mapped, $planned);

        self::assertSame(['NEW'], $asked);
        self::assertSame('NEW (new post)', $mapped->fields['post_parent']);
        self::assertSame(['meta:ids'], array_column($mapped->errors, 'field'));
    }

    public function test_a_reference_on_another_entity_is_left_for_the_template_check(): void
    {
        $mapped = self::mapped(['meta:friends' => ['a']]);
        $t = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'id'],
            'fields' => ['meta:friends' => ['type' => 'reference', 'from' => 'f']],
        ]);

        (new LinkResolver())->resolve($t, $mapped);

        self::assertSame(['meta:friends' => ['a']], $mapped->fields);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function mapped(array $fields): MappedRecord
    {
        $mapped = new MappedRecord();
        $mapped->key = 'k';
        $mapped->fields = $fields;

        return $mapped;
    }

    /**
     * @param array<string, string> $types Field => mapping type.
     */
    private static function template(string $entity, array $types, string $postType = 'post'): Template
    {
        return Template::fromValidated([
            'version' => 1,
            'target' => 'post' === $entity ? ['entity' => 'post', 'postType' => $postType] : ['entity' => $entity],
            'key' => ['from' => 'id'],
            'fields' => array_map(static fn (string $type): array => ['type' => $type, 'from' => 'x'], $types),
        ]);
    }
}
