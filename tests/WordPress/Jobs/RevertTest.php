<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Destination\JournaledFieldInterface;
use FluxImporter\Destination\PrefixedFieldInterface;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Revert;
use FluxImporter\Plugin;
use FluxImporter\Template\Template;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * One journal row of a rollback (spec R6-R9, WordPress Rulings 30 and 32): a create the journal can't prove is moved to
 * the Trash only when the import's own write was cut off and nothing else has the post since; a created post goes to
 * the Trash; a delete a killed step began is finished; a prefixed field comes back when its destination names its meta
 * keys, and is warned of otherwise.
 */
final class RevertTest extends TestCase
{
    /** An import's id: the journal and record rows are its, with no job row needed. */
    private const IMPORT = 990001;

    /** The rollback's id. */
    private const ROLLBACK = 990101;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    public function test_an_unconfirmed_create_is_trashed_only_when_its_own_write_was_cut_off(): void
    {
        $t = self::template();
        self::assertNull(self::journal()->begin(self::IMPORT, 0, $t, 'K1', null, Journal::CREATE));
        $row = self::journal()->next(self::IMPORT, false, 0, 10)[0];
        $post = self::post('K1');

        self::records()->put(self::IMPORT, 0, new RecordRow(RecordRow::FAILED, 'K1', null, 'create'));
        $failed = self::revert()->row($row, self::job(true), $t, null, self::mark());
        self::assertSame(RecordRow::UNCHANGED, $failed->status, 'a write that failed made nothing');

        self::records()->put(self::IMPORT, 0, new RecordRow(RecordRow::WRITING, 'K1', null, 'create'));
        $cut = self::revert()->row($row, self::job(true), $t, null, self::mark());
        self::assertSame([RecordRow::PLANNED, $post, 'rollback_trashed'], [
            $cut->status,
            $cut->entityId,
            $cut->warnings[0]['code'] ?? null,
        ]);

        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_modified_gmt' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)], ['ID' => $post]);
        clean_post_cache($post);
        $later = self::revert()->row($row, self::job(true), $t, null, self::mark());
        self::assertSame(RecordRow::CONFLICT, $later->status, 'a post saved after the write\'s step is not the write\'s');

        $wpdb->update($wpdb->posts, ['post_modified_gmt' => gmdate('Y-m-d H:i:s')], ['ID' => $post]);
        clean_post_cache($post);
        self::assertNull(self::journal()->begin(self::IMPORT + 1, 0, $t, 'K1', $post));
        $other = self::revert()->row($row, self::job(true), $t, null, self::mark());
        self::assertSame(RecordRow::CONFLICT, $other->status, 'another import has written it since');
        self::assertSame('publish', get_post_status($post));
    }

    public function test_a_created_post_goes_to_the_trash_and_a_cut_off_trash_is_finished(): void
    {
        $t = self::template();
        $first = self::created($t, 'K2', 0);
        $second = self::created($t, 'K3', 1);
        $removed = [];
        $listen = static function (int $id, array $context) use (&$removed): void {
            $removed[] = [$id, $context['action']];
        };
        add_action(Hooks::RECORD_REMOVED, $listen, 10, 2);
        try {
            $rows = self::journal()->next(self::IMPORT, false, 0, 10);
            $done = self::revert()->row($rows[1], self::job(false), $t, null, self::mark());
            // A killed step moved the second post to the Trash, then died before its row was done.
            wp_trash_post($second);
            $resumed = self::revert()->row(
                $rows[0],
                self::job(false),
                $t,
                new RecordRow(RecordRow::WRITING, 'K3', $second, 'delete'),
                self::mark(),
            );
        } finally {
            remove_action(Hooks::RECORD_REMOVED, $listen, 10);
        }

        self::assertSame([RecordRow::REVERTED, RecordRow::REVERTED], [$done->status, $resumed->status]);
        self::assertSame(['trash', 'trash'], [get_post_status($first), get_post_status($second)]);
        self::assertSame([[$first, 'trash'], [$second, 'trash']], $removed);
    }

    public function test_a_cut_off_draft_create_is_kept(): void
    {
        $t = self::template();
        self::assertNull(self::journal()->begin(self::IMPORT, 0, $t, 'K5', null, Journal::CREATE));
        $row = self::journal()->next(self::IMPORT, false, 0, 10)[0];
        // A draft's date floats: WordPress leaves its GMT save time at zero, so the write's window can't match it.
        $post = self::post('K5', 'draft');
        self::records()->put(self::IMPORT, 0, new RecordRow(RecordRow::WRITING, 'K5', null, 'create'));

        $result = self::revert()->row($row, self::job(false), $t, null, self::mark());

        self::assertSame([RecordRow::CONFLICT, $post, 'rollback_unconfirmed'], [
            $result->status,
            $result->entityId,
            $result->errors[0]['code'] ?? null,
        ]);
        self::assertSame('draft', get_post_status($post), 'the draft is kept');
    }

    public function test_a_created_post_deleted_with_the_trash_turned_off_reports_delete(): void
    {
        $t = self::template();
        $created = self::created($t, 'K6', 0);
        self::assertNull(self::journal()->begin(self::IMPORT, 1, $t, 'K7', null, Journal::CREATE));
        $cutOff = self::post('K7');
        self::records()->put(self::IMPORT, 1, new RecordRow(RecordRow::WRITING, 'K7', null, 'create'));
        $removed = [];
        $listen = static function (int $id, array $context) use (&$removed): void {
            $removed[] = [$id, $context['action']];
        };
        // `EMPTY_TRASH_DAYS` 0: `wp_trash_post()` deletes the post for good.
        $noTrash = static fn (mixed $check, \WP_Post $post): mixed => wp_delete_post($post->ID, true);
        add_action(Hooks::RECORD_REMOVED, $listen, 10, 2);
        add_filter('pre_trash_post', $noTrash, 10, 2);
        try {
            $rows = self::journal()->next(self::IMPORT, false, 0, 10);
            $results = array_map(
                static fn (array $row): RecordRow => self::revert()->row($row, self::job(false), $t, null, self::mark()),
                $rows,
            );
        } finally {
            remove_filter('pre_trash_post', $noTrash, 10);
            remove_action(Hooks::RECORD_REMOVED, $listen, 10);
        }

        self::assertSame([RecordRow::REVERTED, RecordRow::REVERTED], array_map(
            static fn (RecordRow $r): string => $r->status,
            $results,
        ));
        self::assertNull(get_post($created));
        self::assertNull(get_post($cutOff));
        self::assertSame([[$cutOff, 'delete'], [$created, 'delete']], $removed, 'the hook says what happened');
        self::assertSame('rollback_deleted', $results[0]->warnings[0]['code'] ?? null);
    }

    public function test_a_prefixed_field_comes_back_when_its_destination_names_its_keys(): void
    {
        $shop = new class implements JournaledFieldInterface {
            public function entityTypes(): array
            {
                return ['post'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
                update_post_meta($id, '_shop_' . $name, $value);
            }

            public function metaKeys(string $entity, string $name): array
            {
                return ['_shop_' . $name];
            }
        };
        $misc = new class implements PrefixedFieldInterface {
            public function entityTypes(): array
            {
                return ['post'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
                update_post_meta($id, 'misc_' . $name, $value);
            }
        };
        $prefixes = static fn (): array => ['shop' => $shop, 'misc' => $misc];
        add_filter('flux_importer/field_prefixes', $prefixes);
        try {
            $template = self::object([
                'version' => 1,
                'source'  => ['format' => 'csv'],
                'target'  => ['entity' => 'post', 'postType' => 'post'],
                'key'     => ['from' => 'sku'],
                'fields'  => [
                    'post_title' => ['type' => 'text', 'from' => 'name'],
                    'shop:price' => ['type' => 'text', 'from' => 'price'],
                    'misc:note'  => ['type' => 'text', 'from' => 'note'],
                ],
            ]);
            $t = Template::fromValidated($template);
            $post = self::post('K4');
            update_post_meta($post, '_shop_price', '1');
            update_post_meta($post, 'misc_note', 'before');
            self::assertNull(self::journal()->begin(self::IMPORT, 0, $t, 'K4', $post));
            update_post_meta($post, '_shop_price', '2');
            update_post_meta($post, 'misc_note', 'after');
            self::journal()->wrote(self::IMPORT, $t, 'K4', $post);
            $row = self::journal()->next(self::IMPORT, false, 0, 10)[0];

            $result = self::revert()->row($row, self::job(false), $t, null, self::mark());
        } finally {
            remove_filter('flux_importer/field_prefixes', $prefixes);
        }

        self::assertSame(RecordRow::REVERTED, $result->status);
        self::assertSame('1', get_post_meta($post, '_shop_price', true), 'the named key is put back');
        self::assertSame('after', get_post_meta($post, 'misc_note', true), 'an unnamed one can\'t be');
        self::assertSame('rollback_partial', $result->warnings[0]['code'] ?? null);
        self::assertStringContainsString('misc:note', $result->warnings[0]['message']);
    }

    /**
     * A post the import created, journalled as its write left it.
     */
    private static function created(Template $t, string $key, int $seq): int
    {
        self::assertNull(self::journal()->begin(self::IMPORT, $seq, $t, $key, null, Journal::CREATE));
        $post = self::post($key);
        self::journal()->wrote(self::IMPORT, $t, $key, $post);

        return $post;
    }

    private static function post(string $key, string $status = 'publish'): int
    {
        return (int) wp_insert_post([
            'post_title'  => 'Post ' . $key,
            'post_status' => $status,
            'meta_input'  => ['_flux_importer_key' => $key],
        ]);
    }

    private static function template(): Template
    {
        return Template::fromValidated(self::object([
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function job(bool $dryRun): array
    {
        return ['id' => self::ROLLBACK, 'dryRun' => $dryRun, 'templateId' => 't', 'scheduleId' => null];
    }

    /**
     * @return \Closure(RecordRow): bool
     */
    private static function mark(): \Closure
    {
        return static fn (RecordRow $row): bool => true;
    }

    private static function revert(): Revert
    {
        $terms = new TermResolver();

        return new Revert(new RecordWriter($terms), self::journal(), self::records());
    }

    private static function journal(): Journal
    {
        return Plugin::getInstance()->container()->get(Journal::class);
    }

    private static function records(): RecordRepository
    {
        return Plugin::getInstance()->container()->get(RecordRepository::class);
    }

    /**
     * @param  array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function object(array $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }
}
