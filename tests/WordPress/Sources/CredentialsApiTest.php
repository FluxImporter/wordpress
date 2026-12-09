<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Plugin;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/credentials` as the Sources tab's Credentials section uses it (Task 24c): adding, replacing and
 * deleting a credential, never a value in any answer, the shape each kind takes, and a delete refused while a source
 * uses the credential unless `force` is sent.
 */
final class CredentialsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    public function test_deleting_a_credential_a_url_source_uses_is_refused_unless_forced(): void
    {
        $this->call('PUT', '/credentials/feed-key', ['header' => 'X-Api-Key', 'value' => 'k3y-in-use']);
        $source = $this->call('POST', '/sources', [
            'name' => 'Shop feed',
            'url' => 'https://feeds.example.com/a.csv',
            'credential' => 'feed-key',
        ]);
        self::assertSame(201, $source->get_status(), (string) wp_json_encode($source->get_data()));

        $refused = $this->call('DELETE', '/credentials/feed-key');
        self::assertSame(409, $refused->get_status());
        self::assertSame('credential_in_use', $refused->get_data()['code']);
        self::assertSame(['Shop feed'], $refused->get_data()['data']['sources']);
        self::assertStringContainsString('Shop feed', $refused->get_data()['message']);
        self::assertSame(1, $this->call('GET', '/credentials')->get_data()['items'][0]['sources']);

        $forced = $this->call('DELETE', '/credentials/feed-key', [], ['force' => 'true']);
        self::assertSame(200, $forced->get_status());
        self::assertSame(0, $this->call('GET', '/credentials')->get_data()['total']);
        // The source keeps the name: its fetches fail with CREDENTIAL_MISSING until the credential is set again.
        $row = $this->call('GET', '/sources/' . $source->get_data()['id'])->get_data();
        self::assertSame('feed-key', $row['credential']);
    }

    public function test_a_provider_source_naming_a_secret_uses_it_too(): void
    {
        $this->call('PUT', '/credentials/sftp-key', ['kind' => 'secret', 'value' => "-----BEGIN KEY-----\nabc\n"]);
        $this->call('PUT', '/credentials/unused', ['header' => 'Authorization', 'value' => 'Bearer x']);
        Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Nightly files',
            'kind' => 'sftp',
            'config' => ['host' => 'files.example.com', 'credentials' => ['privateKey' => 'sftp-key']],
        ]);

        $refused = $this->call('DELETE', '/credentials/sftp-key');
        self::assertSame(409, $refused->get_status());
        self::assertSame(['Nightly files'], $refused->get_data()['data']['sources']);
        // `force` false is no force; a credential no source uses goes without it.
        self::assertSame(409, $this->call('DELETE', '/credentials/sftp-key', [], ['force' => 'false'])->get_status());
        self::assertSame(200, $this->call('DELETE', '/credentials/unused')->get_status());
        self::assertSame(['sftp-key'], array_column($this->call('GET', '/credentials')->get_data()['items'], 'name'));
    }

    public function test_replacing_a_credential_keeps_one_entry_and_no_answer_holds_a_value(): void
    {
        $first = $this->call('PUT', '/credentials/feed-key', ['header' => 'X-Api-Key', 'value' => 'first-v4lue']);
        $second = $this->call('PUT', '/credentials/feed-key', [
            'header' => 'Authorization',
            'value' => 'Bearer second-v4lue',
        ]);
        self::assertSame(['name' => 'feed-key', 'kind' => 'header', 'header' => 'Authorization'], $second->get_data());

        $list = $this->call('GET', '/credentials');
        self::assertSame(1, $list->get_data()['total']);
        $all = (string) wp_json_encode([
            $first->get_data(),
            $second->get_data(),
            $list->get_data(),
            get_option(CredentialStore::OPTION),
        ]);
        self::assertStringNotContainsString('first-v4lue', $all);
        self::assertStringNotContainsString('second-v4lue', $all);
        self::assertSame(
            'Bearer second-v4lue',
            Plugin::getInstance()->container()->get(CredentialStore::class)->get('feed-key'),
        );
    }

    public function test_a_secret_takes_several_lines_and_comes_back_without_its_value(): void
    {
        $pem = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXk\n-----END OPENSSH PRIVATE KEY-----\n";
        $set = $this->call('PUT', '/credentials/sftp-key', ['kind' => 'secret', 'value' => $pem]);
        self::assertSame(200, $set->get_status());
        self::assertSame(['name' => 'sftp-key', 'kind' => 'secret'], $set->get_data());
        self::assertSame(
            [['name' => 'sftp-key', 'kind' => 'secret', 'sources' => 0]],
            $this->call('GET', '/credentials')->get_data()['items'],
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function refusedCredentials(): array
    {
        return [
            'an upper-case name' => ['Feed_Key', ['header' => 'X-Api-Key', 'value' => 'v']],
            'a name over 64 characters' => [str_repeat('a', 65), ['header' => 'X-Api-Key', 'value' => 'v']],
            'a header with a space' => ['feed-key', ['header' => 'X Api Key', 'value' => 'v']],
            'no header' => ['feed-key', ['value' => 'v']],
            'a header the fetcher owns' => ['feed-key', ['header' => 'Host', 'value' => 'v']],
            'a value with a line break' => ['feed-key', ['header' => 'X-Api-Key', 'value' => "v\r\nX-Other: 1"]],
            'an empty value' => ['feed-key', ['header' => 'X-Api-Key', 'value' => '']],
            'a value that is not text' => ['feed-key', ['header' => 'X-Api-Key', 'value' => 42]],
            'an empty secret' => ['feed-key', ['kind' => 'secret', 'value' => '']],
            'a secret with a control character' => ['feed-key', ['kind' => 'secret', 'value' => "a\x07b"]],
            'an unknown kind' => ['feed-key', ['kind' => 'password', 'value' => 'v']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedCredentials')]
    public function test_a_malformed_credential_is_refused_and_nothing_is_stored(string $name, array $body): void
    {
        $answer = $this->call('PUT', '/credentials/' . $name, $body);
        self::assertSame(400, $answer->get_status());
        self::assertSame('invalid_credential', $answer->get_data()['code']);
        self::assertSame(0, $this->call('GET', '/credentials')->get_data()['total']);
    }

    public function test_deleting_a_credential_needs_the_capability(): void
    {
        $this->call('PUT', '/credentials/feed-key', ['header' => 'X-Api-Key', 'value' => 'v']);
        $editor = wp_insert_user([
            'user_login' => 'flux-editor-' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'editor',
        ]);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        self::assertSame(403, $this->call('DELETE', '/credentials/feed-key', [], ['force' => 'true'])->get_status());
        wp_set_current_user(1);
        self::assertSame(1, $this->call('GET', '/credentials')->get_data()['total']);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $query
     */
    private function call(string $method, string $route, array $body = [], array $query = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        if ([] !== $query) {
            $request->set_query_params($query);
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
