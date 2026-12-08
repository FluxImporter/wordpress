<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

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
}
