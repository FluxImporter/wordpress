<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderForm;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A provider's form (EmDash `ProviderForm`): what `sources/kinds` lists, and what makes one malformed.
 */
final class ProviderFormTest extends TestCase
{
    public function test_a_form_keeps_every_field_type_and_drops_keys_it_does_not_name(): void
    {
        $form = ProviderForm::of([
            'label'  => 'Files',
            'notice' => 'Sent in clear text.',
            'icon'   => 'later',
            'fields' => [
                ['name' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true, 'help' => 'No scheme.'],
                ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 21, 'placeholder' => '21'],
                ['name' => 'passive', 'label' => 'Passive mode', 'type' => 'boolean', 'default' => true],
                ['name' => 'ca', 'label' => 'Extra CA certificates', 'type' => 'textarea', 'default' => ''],
                ['name' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
                ['name' => 'privateKey', 'label' => 'Private key', 'type' => 'secret-textarea'],
                ['name' => 'hostKey', 'label' => 'Host key', 'type' => 'text', 'readOnly' => true],
            ],
        ]);

        self::assertSame([
            'label'  => 'Files',
            'notice' => 'Sent in clear text.',
            'fields' => [
                ['name' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true, 'help' => 'No scheme.'],
                ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 21],
                ['name' => 'passive', 'label' => 'Passive mode', 'type' => 'boolean', 'default' => true],
                ['name' => 'ca', 'label' => 'Extra CA certificates', 'type' => 'textarea', 'default' => ''],
                ['name' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
                ['name' => 'privateKey', 'label' => 'Private key', 'type' => 'secret-textarea'],
                ['name' => 'hostKey', 'label' => 'Host key', 'type' => 'text', 'readOnly' => true],
            ],
        ], $form);
    }

    public function test_a_choice_field_keeps_its_choices_and_the_form_its_format_and_suggest_hints(): void
    {
        $form = ProviderForm::of([
            'label'   => 'Airtable',
            'format'  => 'jsonl',
            'suggest' => ['key' => '_id', 'referenceMatch' => 'key', 'later' => true],
            'fields'  => [
                ['name' => 'token', 'label' => 'Personal access token', 'type' => 'secret', 'required' => true],
                [
                    'name'     => 'base',
                    'label'    => 'Base',
                    'type'     => 'choice',
                    'required' => true,
                    'choices'  => ['route' => 'flux-importer-pro/v1/airtable/bases', 'after' => ['token'], 'x' => 1],
                ],
                [
                    'name'    => 'headerRow',
                    'label'   => 'Header row',
                    'type'    => 'choice',
                    'default' => 1,
                    'choices' => ['route' => 'flux-importer-pro/v1/google-sheets/rows', 'valueType' => 'number'],
                ],
                ['name' => 'view', 'label' => 'View', 'type' => 'choice', 'default' => 'Grid view', 'choices' => [
                    'route' => 'flux-importer-pro/v1/airtable/views', 'after' => ['base'], 'valueType' => 'text',
                ]],
            ],
        ]);

        self::assertSame([
            'label'   => 'Airtable',
            'fields'  => [
                ['name' => 'token', 'label' => 'Personal access token', 'type' => 'secret', 'required' => true],
                [
                    'name'     => 'base',
                    'label'    => 'Base',
                    'type'     => 'choice',
                    'required' => true,
                    'choices'  => ['route' => 'flux-importer-pro/v1/airtable/bases', 'after' => ['token']],
                ],
                [
                    'name'    => 'headerRow',
                    'label'   => 'Header row',
                    'type'    => 'choice',
                    'default' => 1,
                    'choices' => ['route' => 'flux-importer-pro/v1/google-sheets/rows', 'valueType' => 'number'],
                ],
                ['name' => 'view', 'label' => 'View', 'type' => 'choice', 'default' => 'Grid view', 'choices' => [
                    'route' => 'flux-importer-pro/v1/airtable/views', 'after' => ['base'], 'valueType' => 'text',
                ]],
            ],
            'format'  => 'jsonl',
            'suggest' => ['key' => '_id', 'referenceMatch' => 'key'],
        ], $form);
    }

    public function test_an_after_entry_can_be_a_list_any_one_of_which_will_do(): void
    {
        // Google Sheets: the spreadsheet, and a service account key or an API key (connectors.md §2.8).
        $form = ProviderForm::of([
            'label'  => 'Google Sheets',
            'fields' => [
                ['name' => 'serviceAccountKey', 'label' => 'Service account key', 'type' => 'secret-textarea'],
                ['name' => 'apiKey', 'label' => 'API key', 'type' => 'secret'],
                ['name' => 'spreadsheet', 'label' => 'Spreadsheet', 'type' => 'text'],
                ['name' => 'sheet', 'label' => 'Sheet', 'type' => 'choice', 'choices' => [
                    'route' => 'flux-importer-pro/v1/google-sheets/sheets',
                    'after' => [
                        'spreadsheet',
                        ['serviceAccountKey', 'apiKey', 'apiKey'],
                        'spreadsheet',
                        ['serviceAccountKey', 'apiKey'],
                    ],
                ]],
            ],
        ]);

        self::assertSame(
            ['route' => 'flux-importer-pro/v1/google-sheets/sheets', 'after' => [
                'spreadsheet',
                ['serviceAccountKey', 'apiKey'],
            ]],
            $form['fields'][3]['choices'],
        );
    }

    public function test_a_static_choice_lists_its_options(): void
    {
        // GraphQL's paging and auth are fixed lists; S3's bucket is a picker that also takes a typed name.
        $form = ProviderForm::of([
            'label'   => 'GraphQL',
            'format'  => 'jsonl',
            'fields'  => [
                ['name' => 'paging', 'label' => 'Paging', 'type' => 'choice', 'default' => 'none', 'choices' => [
                    'options' => [
                        ['value' => 'none', 'label' => 'One request', 'x' => 1],
                        ['value' => 'cursor', 'label' => 'Relay cursor'],
                        ['value' => 'offset', 'label' => 'Offset'],
                    ],
                ]],
                ['name' => 'pageSize', 'label' => 'Page size', 'type' => 'choice', 'choices' => [
                    'options'   => [['value' => 50, 'label' => '50'], ['value' => 100, 'label' => '100']],
                    'valueType' => 'number',
                ]],
                ['name' => 'accessKeyId', 'label' => 'Access key ID', 'type' => 'text'],
                ['name' => 'bucket', 'label' => 'Bucket', 'type' => 'choice', 'choices' => [
                    'route'      => 'flux-importer-pro/v1/s3/buckets',
                    'after'      => ['accessKeyId'],
                    'allowOther' => true,
                ]],
                ['name' => 'auth', 'label' => 'Auth', 'type' => 'choice', 'choices' => [
                    'options'    => [['value' => '', 'label' => 'None'], ['value' => 'bearer', 'label' => 'Bearer']],
                    'allowOther' => false,
                ]],
            ],
        ]);

        self::assertSame([
            ['name' => 'paging', 'label' => 'Paging', 'type' => 'choice', 'default' => 'none', 'choices' => [
                'options' => [
                    ['value' => 'none', 'label' => 'One request'],
                    ['value' => 'cursor', 'label' => 'Relay cursor'],
                    ['value' => 'offset', 'label' => 'Offset'],
                ],
            ]],
            ['name' => 'pageSize', 'label' => 'Page size', 'type' => 'choice', 'choices' => [
                'options'   => [['value' => 50, 'label' => '50'], ['value' => 100, 'label' => '100']],
                'valueType' => 'number',
            ]],
            ['name' => 'accessKeyId', 'label' => 'Access key ID', 'type' => 'text'],
            ['name' => 'bucket', 'label' => 'Bucket', 'type' => 'choice', 'choices' => [
                'route'      => 'flux-importer-pro/v1/s3/buckets',
                'after'      => ['accessKeyId'],
                'allowOther' => true,
            ]],
            ['name' => 'auth', 'label' => 'Auth', 'type' => 'choice', 'choices' => [
                'options'    => [['value' => '', 'label' => 'None'], ['value' => 'bearer', 'label' => 'Bearer']],
                'allowOther' => false,
            ]],
        ], $form['fields']);
    }

    public function test_suggest_names_the_keys_whose_values_are_html(): void
    {
        $form = ProviderForm::of([
            'label'   => 'Notion',
            'format'  => 'jsonl',
            'suggest' => ['key' => '_id', 'referenceMatch' => 'key', 'html' => ['_content', '_content', 'Summary']],
            'fields'  => [],
        ]);

        self::assertSame(
            ['key' => '_id', 'referenceMatch' => 'key', 'html' => ['_content', 'Summary']],
            $form['suggest'],
        );
    }

    public function test_a_form_with_suggest_translation_of_registers_and_wordpress_ignores_it(): void
    {
        $form = ProviderForm::of([
            'label'   => 'Contentful',
            'format'  => 'jsonl',
            'suggest' => ['key' => '_id', 'translationOf' => '_id'],
            'fields'  => [],
        ]);

        self::assertSame(['key' => '_id'], $form['suggest']);
    }

    public function test_choice_is_a_field_type_an_add_on_can_check_for(): void
    {
        // WordPress Pro offers its API connectors only when the free plugin has choice fields.
        self::assertContains('choice', ProviderForm::TYPES);
    }

    public function test_choices_on_another_type_and_an_empty_suggest_are_left_out(): void
    {
        self::assertSame(
            ['label' => 'F', 'fields' => [['name' => 'host', 'label' => 'Host', 'type' => 'text']]],
            ProviderForm::of([
                'label'   => 'F',
                'suggest' => [],
                'fields'  => [['name' => 'host', 'label' => 'Host', 'type' => 'text', 'choices' => ['route' => 'x']]],
            ]),
        );
    }

    public function test_a_form_without_a_notice_or_fields_is_fine(): void
    {
        self::assertSame(['label' => 'Nothing to set', 'fields' => []], ProviderForm::of([
            'label'  => 'Nothing to set',
            'fields' => [],
        ]));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function malformed(): array
    {
        $field = ['name' => 'host', 'label' => 'Host', 'type' => 'text'];

        return [
            'not an array'          => ['FTP', 'must be an object'],
            'a list'                => [[$field], 'must be an object'],
            'no label'              => [['fields' => [$field]], 'label must be text'],
            'a blank label'         => [['label' => '  ', 'fields' => []], 'label must be text'],
            'a long label'          => [['label' => str_repeat('a', 101), 'fields' => []], 'label must be text'],
            'bad UTF-8'             => [['label' => "\xff", 'fields' => []], 'label must be text'],
            'a notice not text'     => [['label' => 'F', 'notice' => 5, 'fields' => []], 'notice must be text'],
            'no fields'             => [['label' => 'F'], 'fields must be a list'],
            'fields not a list'     => [['label' => 'F', 'fields' => ['host' => $field]], 'fields must be a list'],
            'too many fields'       => [['label' => 'F', 'fields' => array_map(
                static fn (int $i): array => ['name' => 'f' . $i, 'label' => 'F', 'type' => 'text'],
                range(1, 65),
            )], 'more than 64 fields'],
            'a field not an object' => [['label' => 'F', 'fields' => ['host']], 'field 1 must be an object'],
            'a bad name'            => [['label' => 'F', 'fields' => [['name' => '1host'] + $field]], 'name must be'],
            'the credentials name'  => [['label' => 'F', 'fields' => [['name' => 'credentials'] + $field]], 'name must'],
            'an unknown type'       => [['label' => 'F', 'fields' => [['type' => 'select'] + $field]], 'type must be'],
            'no field label'        => [['label' => 'F', 'fields' => [['name' => 'h', 'type' => 'text']]], 'label must'],
            'required not a bool'   => [['label' => 'F', 'fields' => [['required' => 'yes'] + $field]], 'required must'],
            'a read-only secret'    => [['label' => 'F', 'fields' => [
                ['name' => 'p', 'label' => 'P', 'type' => 'secret', 'readOnly' => true],
            ]], 'can\'t be readOnly'],
            'a secret default'      => [['label' => 'F', 'fields' => [
                ['name' => 'p', 'label' => 'P', 'type' => 'secret', 'default' => 'hunter2'],
            ]], 'takes no default'],
            'a fractional port'     => [['label' => 'F', 'fields' => [
                ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 21.5],
            ]], 'a whole number'],
            'a text boolean'        => [['label' => 'F', 'fields' => [
                ['name' => 'passive', 'label' => 'Passive', 'type' => 'boolean', 'default' => 'true'],
            ]], 'true or false'],
            'a number for text'     => [['label' => 'F', 'fields' => [['default' => 5] + $field]], 'must be text'],
            'help not text'         => [['label' => 'F', 'fields' => [['help' => ['x']] + $field]], 'help must be text'],
            'a name given twice'    => [['label' => 'F', 'fields' => [$field, $field]], 'given twice'],
            'a choice without choices' => [['label' => 'F', 'fields' => [['type' => 'choice'] + $field]], 'choices'],
            'choices not an object' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['flux-importer-pro/v1/a']] + $field,
            ]], 'choices must be an object'],
            'choices without a route' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['after' => []]] + $field,
            ]], 'field "host"\'s choices.route'],
            // EmDash names a plugin route; WordPress a REST route, `namespace/vN/path`.
            'an EmDash route'       => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'pro/airtable/bases']] + $field,
            ]], 'choices.route'],
            'a route with a slash first' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => '/flux-importer-pro/v1/airtable/bases']] + $field,
            ]], 'choices.route'],
            'a route in capitals'   => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'flux-importer-pro/v1/Airtable']] + $field,
            ]], 'choices.route'],
            'a route without a path' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'flux-importer-pro/v1']] + $field,
            ]], 'choices.route'],
            // The picker POSTs the form's secrets: never to WordPress's own routes or the importer's.
            'a WordPress core route' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'wp/v2/users']] + $field,
            ]], 'not in the "wp" or "flux-importer" namespace'],
            'an importer route'      => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'flux-importer/v1/sources']] + $field,
            ]], 'not in the "wp" or "flux-importer" namespace'],
            'a route with a query'  => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'flux-importer-pro/v1/bases?all=1']] + $field,
            ]], 'choices.route'],
            'a long route'          => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/' . str_repeat('b', 196)]] + $field,
            ]], 'choices.route'],
            'after not a list'      => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => 'token']] + $field,
            ]], 'choices.after must be a list'],
            'after naming no field' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => ['token']]] + $field,
            ]], 'names no other field'],
            'an empty after list'   => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => [[]]]] + $field,
            ]], 'choices.after must be a list'],
            'an after list of numbers' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => [[1]]]] + $field,
            ]], 'choices.after must be a list'],
            'an after list in a list' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => [[['host']]]]] + $field,
            ]], 'choices.after must be a list'],
            'an after object'       => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => [['a' => 'b']]]] + $field,
            ]], 'choices.after must be a list'],
            'an after list naming no field' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => [['token', 'apiKey']]]] + $field,
            ]], 'names no other field'],
            'after naming itself'   => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'after' => ['host']]] + $field,
            ]], 'names no other field'],
            'an unknown valueType'  => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'valueType' => 'boolean']] + $field,
            ]], 'valueType must be text or number'],
            'a number default for a text choice' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'default' => 3, 'choices' => ['route' => 'a/v1/b']] + $field,
            ]], 'default must be text'],
            'a text default for a number choice' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'default' => '3', 'choices' => ['route' => 'a/v1/b', 'valueType' => 'number']]
                    + $field,
            ]], 'default must be a whole number'],
            'both a route and options' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'options' => [['value' => 'a', 'label' => 'A']]]]
                    + $field,
            ]], 'exactly one of route and options'],
            'no options'            => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => []]] + $field,
            ]], 'choices.options must be a list of 1 to 50'],
            'options not a list'    => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => ['a' => ['value' => 'a', 'label' => 'A']]]] + $field,
            ]], 'choices.options must be a list of 1 to 50'],
            '51 options'            => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => array_map(
                    static fn (int $i): array => ['value' => 'v' . $i, 'label' => 'V' . $i],
                    range(1, 51),
                )]] + $field,
            ]], 'choices.options must be a list of 1 to 50'],
            'an option without a label' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => [['value' => 'a']]]] + $field,
            ]], 'option 1\'s label must be text'],
            'a number option for a text choice' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => [['value' => 3, 'label' => 'Three']]]] + $field,
            ]], 'option 1\'s value must be text'],
            'a text option for a number choice' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => [
                    'options'   => [['value' => 1, 'label' => 'One'], ['value' => '2', 'label' => 'Two']],
                    'valueType' => 'number',
                ]] + $field,
            ]], 'option 2\'s value must be a whole number'],
            'an option given twice' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => [
                    ['value' => 'a', 'label' => 'A'],
                    ['value' => 'a', 'label' => 'Again'],
                ]]] + $field,
            ]], 'the value "a" is given twice'],
            // The select's "Other…" is a value starting with NUL, which no option can have.
            'an option value with NUL' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['options' => [['value' => "\0other", 'label' => 'Other']]]] + $field,
            ]], 'option 1\'s value must be text'],
            'allowOther not a bool' => [['label' => 'F', 'fields' => [
                ['type' => 'choice', 'choices' => ['route' => 'a/v1/b', 'allowOther' => 'yes']] + $field,
            ]], 'choices.allowOther must be true or false'],
            'html not a list'       => [['label' => 'F', 'suggest' => ['html' => '_content'], 'fields' => []],
                'suggest.html must be a list of keys'],
            'an html key not text'  => [['label' => 'F', 'suggest' => ['html' => ['_content', 5]], 'fields' => []],
                'suggest.html must be a list of keys'],
            'an unknown format'     => [['label' => 'F', 'format' => 'pdf', 'fields' => []], 'format must be one of'],
            'suggest not an object' => [['label' => 'F', 'suggest' => '_id', 'fields' => []], 'suggest must be'],
            'a suggested key not text' => [['label' => 'F', 'suggest' => ['key' => 1], 'fields' => []], 'key must be'],
            'an unknown referenceMatch' => [['label' => 'F', 'suggest' => ['referenceMatch' => 'title'], 'fields' => []],
                'referenceMatch must be id, slug or key'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_form_is_refused_saying_why(mixed $form, string $why): void
    {
        try {
            ProviderForm::of($form);
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($why, $e->getMessage());
            return;
        }
        self::fail('The form should have been refused');
    }

    public function test_credential_field_refuses_wrong_kind_or_profile(): void
    {
        $form = ProviderForm::of([
            'label'  => 'Sheets',
            'fields' => [
                ['name' => 'account', 'label' => 'Google account', 'type' => 'credential', 'kinds' => ['oauth2-code'], 'profile' => 'google', 'required' => true],
                ['name' => 'proxy', 'label' => 'Proxy token', 'type' => 'credential', 'kinds' => ['header', 'secret', 'header']],
            ],
        ]);
        self::assertSame(
            ['name' => 'account', 'label' => 'Google account', 'type' => 'credential', 'required' => true, 'kinds' => ['oauth2-code'], 'profile' => 'google'],
            $form['fields'][0],
        );
        self::assertSame(['header', 'secret'], $form['fields'][1]['kinds'], 'kinds are kept once each');
        $infos = [
            'google-sign-in'  => ['kind' => 'oauth2-code', 'fields' => ['profile' => 'google']],
            'generic-sign-in' => ['kind' => 'oauth2-code', 'fields' => ['profile' => 'generic']],
            'shared-secret'   => ['kind' => 'secret'],
        ];
        $infoOf = static fn (string $name): ?array => $infos[$name] ?? null;

        ProviderForm::checkCredentials($form, ['account' => 'google-sign-in', 'proxy' => 'shared-secret'], $infoOf);
        foreach (
            [
            [['account' => 'generic-sign-in'], 'google profile'],
            [['account' => 'shared-secret'], 'must be oauth2-code'],
            [['account' => 'google-sign-in', 'proxy' => 'google-sign-in'], 'must be header or secret'],
            [[], 'Choose a credential'],
            ] as [$map, $says]
        ) {
            try {
                ProviderForm::checkCredentials($form, $map, $infoOf);
                self::fail('Accepted ' . json_encode($map));
            } catch (ProviderError $e) {
                self::assertSame('BAD_CONFIG', $e->errorCode);
                self::assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badCredentialFields(): array
    {
        return [
            'no kinds'         => [[], 'kinds'],
            'an unknown kind'  => [['kinds' => ['password']], 'kinds'],
            'an empty list'    => [['kinds' => []], 'kinds'],
            'an unknown profile' => [['kinds' => ['oauth2-code'], 'profile' => 'github'], 'profile'],
            'a default'        => [['kinds' => ['secret'], 'default' => 'x'], 'default'],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('badCredentialFields')]
    public function test_a_malformed_credential_field_is_refused(array $extra, string $named): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($named, '/') . '/');
        ProviderForm::of(['label' => 'X', 'fields' => [['name' => 'c', 'label' => 'C', 'type' => 'credential'] + $extra]]);
    }

    public function test_a_file_field_keeps_its_accept_list_and_counts_for_after(): void
    {
        // connectors.md §2.8, Wave 5 train 5B: the WordPress form's WXR upload, which a picker waits for.
        $form = ProviderForm::of([
            'label'  => 'WordPress',
            'fields' => [
                ['name' => 'file', 'label' => 'Export file', 'type' => 'file', 'accept' => ['.xml', '.wxr', '.xml'], 'help' => 'Tools, Export.'],
                [
                    'name'    => 'postType',
                    'label'   => 'Post type',
                    'type'    => 'choice',
                    'choices' => ['route' => 'flux-importer-pro/v1/wordpress/post-types', 'after' => ['file']],
                ],
            ],
        ]);

        self::assertSame(
            ['name' => 'file', 'label' => 'Export file', 'type' => 'file', 'help' => 'Tools, Export.', 'accept' => ['.xml', '.wxr']],
            $form['fields'][0],
        );
        self::assertContains('file', ProviderForm::TYPES);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function badFileFields(): array
    {
        return [
            'no accept'              => [[], 'accept'],
            'an empty accept'        => [['accept' => []], 'accept'],
            'eleven extensions'      => [['accept' => array_map(static fn (int $i): string => '.x' . $i, range(1, 11))], 'accept'],
            'no dot'                 => [['accept' => ['xml']], 'accept'],
            'capitals'               => [['accept' => ['.XML']], 'accept'],
            'an extension too long'  => [['accept' => ['.abcdefghijk']], 'accept'],
            'a dot alone'            => [['accept' => ['.']], 'accept'],
            'not a list'             => [['accept' => '.xml'], 'accept'],
            'a default'              => [['accept' => ['.xml'], 'default' => 'x'], 'default'],
            'read-only'              => [['accept' => ['.xml'], 'readOnly' => true], 'readOnly'],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('badFileFields')]
    public function test_a_malformed_file_field_is_refused(array $extra, string $named): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($named, '/') . '/');
        ProviderForm::of(['label' => 'X', 'fields' => [['name' => 'f', 'label' => 'F', 'type' => 'file'] + $extra]]);
    }
}
