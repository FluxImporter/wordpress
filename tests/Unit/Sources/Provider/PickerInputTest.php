<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Sources\Provider\PickerInput;
use FluxImporter\Sources\Provider\ProviderError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

/**
 * A choice field's picker request (connectors.md §2.8; EmDash `readPickerInput`): the non-secret fields so far, the
 * stored credentials by name and the secrets typed, read for an add-on's picker route.
 */
final class PickerInputTest extends TestCase
{
    private const SECRETS = ['token', 'apiKey'];

    private CredentialStore $store;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $this->store = new CredentialStore(
            static fn (): SecretBox => SecretBox::fromMaterial('test key material, at least 32 characters long'),
        );
    }

    private static function request(string $body): WP_REST_Request
    {
        $request = new WP_REST_Request('POST', '/flux-importer-pro/v1/airtable/bases');
        $request->set_body($body);

        return $request;
    }

    /**
     * @return array{code: string, status: int, message: string}
     */
    private function refusal(WP_REST_Request $request): array
    {
        try {
            PickerInput::read($request, self::SECRETS, $this->store);
        } catch (ProviderError $e) {
            return ['code' => $e->errorCode, 'status' => $e->httpStatus, 'message' => $e->getMessage()];
        }
        self::fail('The request should have been refused');
    }

    public function test_a_typed_secret_wins_over_the_stored_credential_and_no_other_secret_is_returned(): void
    {
        $this->store->set('shop-token', 'pat-stored', CredentialStore::SECRET);
        $this->store->set('shop-api-key', 'key-stored', CredentialStore::SECRET);
        $this->store->set('other-secret', 'never', CredentialStore::SECRET);

        $input = PickerInput::read(self::request(
            '{"config":{"base":"appAAAAAAAAAAAAAA"},'
            . '"credentials":{"token":"shop-token","apiKey":"shop-api-key","password":"other-secret"},'
            . '"secrets":{"token":"pat-typed","passphrase":"typed-but-unknown"}}',
        ), self::SECRETS, $this->store);

        self::assertSame([
            'config'  => ['base' => 'appAAAAAAAAAAAAAA'],
            'secrets' => ['token' => 'pat-typed', 'apiKey' => 'key-stored'],
        ], $input);
    }

    public function test_a_stored_credential_is_read_when_nothing_is_typed_and_an_empty_body_is_no_input(): void
    {
        $this->store->set('shop-token', 'pat-stored', CredentialStore::SECRET);

        self::assertSame(['config' => [], 'secrets' => ['token' => 'pat-stored']], PickerInput::read(
            self::request('{"config":{},"credentials":{"token":"shop-token"},"secrets":{"token":""}}'),
            self::SECRETS,
            $this->store,
        ));
        self::assertSame(['config' => [], 'secrets' => []], PickerInput::read(
            self::request('{}'),
            self::SECRETS,
            $this->store,
        ));
    }

    public function test_a_deleted_credential_is_credential_missing_unless_a_value_is_typed(): void
    {
        $this->store->set('shop-token', 'pat-stored', CredentialStore::SECRET);
        $this->store->delete('shop-token');

        $refused = $this->refusal(self::request('{"config":{},"credentials":{"token":"shop-token"}}'));
        self::assertSame('CREDENTIAL_MISSING', $refused['code']);
        // A picker route answers only 400 or 503 (connectors.md §2.8).
        self::assertSame(400, $refused['status']);
        self::assertStringContainsString('shop-token', $refused['message']);
        // A typed value wins, so the deleted credential isn't looked up.
        self::assertSame(['config' => [], 'secrets' => ['token' => 'pat-typed']], PickerInput::read(
            self::request('{"config":{},"credentials":{"token":"shop-token"},"secrets":{"token":"pat-typed"}}'),
            self::SECRETS,
            $this->store,
        ));
    }

    public function test_a_credential_the_site_can_no_longer_decrypt_is_credential_missing(): void
    {
        $this->store->set('shop-token', 'pat-stored', CredentialStore::SECRET);
        $rotated = new CredentialStore(
            static fn (): SecretBox => SecretBox::fromMaterial('other key material, after the salts rotated'),
        );

        try {
            PickerInput::read(self::request('{"credentials":{"token":"shop-token"}}'), self::SECRETS, $rotated);
            self::fail('The request should have been refused');
        } catch (ProviderError $e) {
            self::assertSame('CREDENTIAL_MISSING', $e->errorCode);
            self::assertSame(400, $e->httpStatus);
            self::assertStringNotContainsString('pat-stored', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformed(): array
    {
        return [
            'no body'                              => [''],
            'not JSON'                             => ['{"config":'],
            'a list'                               => ['[]'],
            'text'                                 => ['"token"'],
            'null'                                 => ['null'],
            'a config list'                        => ['{"config":[]}'],
            'a config that is text'                => ['{"config":"x"}'],
            'credentials as a list'                => ['{"credentials":["shop-token"]}'],
            'a credential name that isn\'t one'    => ['{"credentials":{"token":"Shop Token"}}'],
            'a credential name that isn\'t text'   => ['{"credentials":{"token":1}}'],
            'secrets as text'                      => ['{"secrets":"pat"}'],
            'a secret that isn\'t text'            => ['{"secrets":{"token":42}}'],
            // A typed secret is what the credential store would save (EmDash `SECRET_VALUE`).
            'a secret the store would refuse'      => ['{"secrets":{"token":"pat\\u0000x"}}'],
            'a secret over the store\'s limit'     => ['{"secrets":{"token":"' . str_repeat('a', 65537) . '"}}'],
            'an unknown key'                       => ['{"config":{},"extra":true}'],
            'a body over the size limit'           => ['{"config":{"x":"' . str_repeat('a', 262144) . '"}}'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_body_is_refused_with_400_bad_request(string $body): void
    {
        $refused = $this->refusal(self::request($body));

        self::assertSame('BAD_REQUEST', $refused['code']);
        self::assertSame(400, $refused['status']);
    }

    public function test_a_refusal_quotes_at_most_64_characters_of_a_name_it_was_sent(): void
    {
        $long = str_repeat('k', 300);

        foreach (
            [
                '{"' . $long . '":1}',
                '{"credentials":{"' . $long . '":"Shop Token"}}',
                '{"secrets":{"' . $long . '":1}}',
            ] as $body
        ) {
            $message = $this->refusal(self::request($body))['message'];
            self::assertStringContainsString(str_repeat('k', 64) . '…', $message);
            self::assertStringNotContainsString(str_repeat('k', 65), $message);
        }
    }

    public function test_without_a_usable_key_the_request_is_503(): void
    {
        $this->store->set('shop-token', 'pat-stored', CredentialStore::SECRET);
        $broken = new CredentialStore(static function (): SecretBox {
            throw CredentialError::unavailable('no key');
        });

        try {
            PickerInput::read(self::request('{"credentials":{"token":"shop-token"}}'), self::SECRETS, $broken);
            self::fail('The request should have been refused');
        } catch (ProviderError $e) {
            self::assertSame('CREDENTIALS_UNAVAILABLE', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
        }
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function statuses(): array
    {
        return [
            // A provider error's status comes from its code alone.
            'bad config'                 => ['BAD_CONFIG', 422, 400],
            'an upstream 401'            => ['AUTH_FAILED', 401, 400],
            'not found'                  => ['NOT_FOUND', 404, 400],
            'a malformed request'        => ['BAD_REQUEST', 400, 400],
            'a deleted credential'       => ['CREDENTIAL_MISSING', 409, 400],
            'rate limited'               => ['RATE_LIMITED', 429, 503],
            'an upstream 403'            => ['BLOCKED', 403, 503],
            'an upstream 500'            => ['HTTP_ERROR', 500, 503],
            'a timeout'                  => ['TIMEOUT', 504, 503],
            'the network'                => ['CONNECT_FAILED', 502, 503],
            'a fixable code at 503'      => ['BAD_CONFIG', 503, 400],
        ];
    }

    #[DataProvider('statuses')]
    public function test_a_picker_route_answers_a_provider_error_with_400_or_503(string $code, int $status, int $answered): void
    {
        $error = PickerInput::error(new ProviderError($code, 'Airtable said no', $status));

        self::assertSame($code, $error->get_error_code());
        self::assertSame('Airtable said no', $error->get_error_message());
        self::assertSame(['status' => $answered], $error->get_error_data());
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function routeStatuses(): array
    {
        return [
            '400 stays' => [400, 400],
            '503 stays' => [503, 503],
            'a 401'     => [401, 400],
            'a 403'     => [403, 400],
            'a 409'     => [409, 400],
            'a 429'     => [429, 503],
            'a 500'     => [500, 503],
            'a 502'     => [502, 503],
            'a 504'     => [504, 503],
        ];
    }

    #[DataProvider('routeStatuses')]
    public function test_a_route_error_keeps_its_code_with_a_4xx_but_429_as_400_and_the_rest_as_503(
        int $status,
        int $answered
    ): void {
        $error = PickerInput::error(new \WP_Error('rest_invalid_param', 'Invalid parameter', ['status' => $status]));

        self::assertSame('rest_invalid_param', $error->get_error_code());
        self::assertSame('Invalid parameter', $error->get_error_message());
        self::assertSame(['status' => $answered], $error->get_error_data());
    }

    public function test_any_other_failure_is_503_provider_failed_without_its_message(): void
    {
        $error = PickerInput::error(new \RuntimeException('token pat-secret was refused'));

        self::assertSame('PROVIDER_FAILED', $error->get_error_code());
        self::assertSame('The connector failed', $error->get_error_message());
        self::assertSame(['status' => 503], $error->get_error_data());
    }
}
