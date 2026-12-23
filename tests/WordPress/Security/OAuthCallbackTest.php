<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Security;

use DateTimeImmutable;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthStates;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The provider's callback, `admin-post.php?action=flux_importer_oauth` (connectors.md §10.3 step 3, §10.8; Review
 * Focus: the callback is bound to the session and only stores the code).
 */
final class OAuthCallbackTest extends OAuthTestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/shared/oauth/callback';

    /**
     * @return array<string, array{string}>
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (glob(self::FIXTURES . '/*.json') ?: [] as $file) {
            $cases[basename($file, '.json')] = [basename($file, '.json')];
        }
        ksort($cases);

        return $cases;
    }

    #[DataProvider('cases')]
    public function test_callback_fixture_replays(string $case): void
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURES . "/{$case}.json"), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        $this->clock->now = (float) self::time($fixture['now']);
        if (false === ($fixture['protocol'] ?? true)) {
            OAuthProtocols::clear();
        }
        $admin = $this->admin('fixture-admin');
        wp_set_current_user($admin);
        $record = $fixture['record'];
        $record['userId'] = $admin;
        foreach (['createdAt', 'codeAt'] as $key) {
            if (isset($record[$key])) {
                $record[$key] = self::time($record[$key]);
            }
        }
        if ('shopify' === $record['profile']) {
            $this->credentials->setOAuth((string) $record['credential'], CredentialStore::OAUTH_CODE, [
                'profile'  => 'shopify',
                'shop'     => (string) $record['shop'],
                'clientId' => 'test-shopify-client-id-not-real',
            ], (string) $fixture['secrets']['clientSecret']);
        }
        $this->states->create((string) $fixture['state'], $record);

        $location = $this->oauthCallback()->respond((string) $fixture['rawQuery']);

        $expected = $fixture['expected'];
        $query = self::query($location);
        self::assertSame($expected['oauth'], $query['oauth'] ?? null);
        self::assertStringStartsWith(admin_url('admin.php?page=flux-importer&tab=sources&oauth='), $location);
        $stored = $this->states->read((string) $fixture['state']);
        if ('kept' === $expected['record']) {
            self::assertSame($expected['state'], $query['state'] ?? null);
            self::assertNotNull($stored);
            self::assertSame($expected['code'], $stored['record']['code'] ?? null);
            self::assertSame((int) $this->clock->now, $stored['record']['codeAt'] ?? null);
        } else {
            self::assertNull($stored, 'the record is deleted');
            self::assertArrayNotHasKey('state', $query);
        }
        foreach ($expected['absent'] ?? [] as $text) {
            self::assertStringNotContainsString((string) $text, $location);
            self::assertStringNotContainsString((string) $text, (string) wp_json_encode($this->stateRows()));
        }
        self::assertSame(0, $this->protocol->calls['exchange'], 'the callback never exchanges');
    }

    public function test_callback_stores_code_never_exchanges(): void
    {
        $this->signIn();
        $admin = $this->admin();

        $signedIn = $this->signedIn($admin);

        self::assertSame(['page' => 'flux-importer', 'tab' => 'sources', 'oauth' => 'complete', 'state' => $signedIn['state']], self::query($signedIn['location']));
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNull($this->tokens->read('example-api'));
        self::assertSame('test-code-not-real', $this->states->read($signedIn['state'])['record']['code'] ?? null);
    }

    public function test_code_from_link_in_admin_browser_connects_nothing(): void
    {
        // The admin starts a sign-in; someone approves it with another provider account and delivers that redirect
        // to the admin's signed-in browser. The callback stores the code, but the tab the link opened has no
        // sessionStorage entry, so nothing posts completion (Jest: "ignores a state it didn't start").
        $this->signIn('api');
        $admin = $this->admin();
        wp_set_current_user($admin);
        $started = $this->start()->start('api', $admin);
        $delivered = $this->oauthCallback()->respond('code=test-other-account-code-not-real&state=' . $started['state']);
        self::assertSame('complete', self::query($delivered)['oauth'] ?? null);

        // The admin's own callback then finds a code already there.
        $own = $this->oauthCallback()->respond('code=test-admin-code-not-real&state=' . $started['state']);

        self::assertSame('expired', self::query($own)['oauth'] ?? null);
        self::assertNull($this->states->read($started['state']));
        self::assertSame(0, $this->protocol->calls['exchange']);
        self::assertNull($this->tokens->read('api'));
    }

    public function test_link_from_a_sign_in_started_by_another_user_is_other_user(): void
    {
        // An attacker starts a sign-in under their own account and sends the callback link to an admin.
        $this->signIn();
        $attacker = $this->admin('attacker');
        $victim = $this->admin('victim');
        wp_set_current_user($attacker);
        $started = $this->start()->start('example-api', $attacker);

        wp_set_current_user($victim);
        $location = $this->oauthCallback()->respond('code=test-attacker-code-not-real&state=' . $started['state']);

        self::assertSame('other_user', self::query($location)['oauth'] ?? null);
        self::assertNull($this->states->read($started['state']), 'the record is gone');
        self::assertNull($this->tokens->read('example-api'));
        self::assertSame(0, $this->protocol->calls['exchange']);
        // Without the tab's secret the victim's page can't complete it either.
        self::assertSame('expired', $this->complete()->complete($started['state'], '', $victim)['result']);
    }

    public function test_a_user_without_manage_options_is_other_user(): void
    {
        $this->signIn();
        $admin = $this->admin();
        wp_set_current_user($admin);
        $started = $this->start()->start('example-api', $admin);
        $user = get_user_by('id', $admin);
        self::assertNotFalse($user);
        $user->set_role('editor');
        // Reload the signed-in user, whose capabilities WordPress caches.
        wp_set_current_user(0);
        wp_set_current_user($admin);
        self::assertFalse(current_user_can('manage_options'));

        $location = $this->oauthCallback()->respond('code=test-code-not-real&state=' . $started['state']);

        self::assertSame('other_user', self::query($location)['oauth'] ?? null);
    }

    public function test_second_callback_deletes(): void
    {
        $this->signIn();
        $admin = $this->admin();
        $signedIn = $this->signedIn($admin, 'example-api', 'test-first-code-not-real');

        $second = $this->oauthCallback()->respond('code=test-second-code-not-real&state=' . $signedIn['state']);

        self::assertSame('expired', self::query($second)['oauth'] ?? null);
        self::assertNull($this->states->read($signedIn['state']));
        self::assertSame(['result' => 'expired'], $this->complete()->complete($signedIn['state'], $signedIn['tabSecret'], $admin));
        $rows = (string) wp_json_encode($this->stateRows());
        self::assertStringNotContainsString('test-first-code-not-real', $rows);
        self::assertStringNotContainsString('test-second-code-not-real', $rows);
    }

    public function test_iss_mismatch_is_mixup(): void
    {
        $this->credentials->setOAuth('sheets', CredentialStore::OAUTH_CODE, ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');
        $admin = $this->admin();
        wp_set_current_user($admin);
        $started = $this->start()->start('sheets', $admin);

        $location = $this->oauthCallback()->respond('state=' . $started['state'] . '&iss=https%3A%2F%2Fevil.example&code=test-code-not-real');

        self::assertSame('mixup', self::query($location)['oauth'] ?? null);
        self::assertNull($this->states->read($started['state']));
    }

    public function test_shop_mismatch(): void
    {
        $this->credentials->setOAuth('shop', CredentialStore::OAUTH_CODE, ['profile' => 'shopify', 'shop' => 'flux-fixture.myshopify.com', 'clientId' => 'test-shopify-client-not-real'], 'test-shopify-secret-not-real');
        $admin = $this->admin();
        wp_set_current_user($admin);
        $started = $this->start()->start('shop', $admin);
        $this->protocol->verify = static fn (): bool => true;

        $location = $this->oauthCallback()->respond('code=test-code-not-real&shop=other-store.myshopify.com&state=' . $started['state']);

        self::assertSame('shop_mismatch', self::query($location)['oauth'] ?? null);
        self::assertStringNotContainsString('other-store', $location);
        self::assertNull($this->states->read($started['state']));
    }

    public function test_no_provider_text_in_location(): void
    {
        $this->signIn();
        $admin = $this->admin();
        wp_set_current_user($admin);
        $started = $this->start()->start('example-api', $admin);

        $location = $this->oauthCallback()->respond(
            'error=access_denied&error_description=%3Cb%3EYou+were+refused%3C%2Fb%3E&error_uri=https%3A%2F%2Fevil.example%2F&state=' . $started['state'],
        );

        self::assertSame(admin_url('admin.php?page=flux-importer&tab=sources&oauth=denied'), $location);
    }

    public function test_an_unknown_state_is_expired_and_stores_nothing(): void
    {
        $admin = $this->admin();
        wp_set_current_user($admin);

        $location = $this->oauthCallback()->respond('code=test-code-not-real&state=never-issued');

        self::assertSame(admin_url('admin.php?page=flux-importer&tab=sources&oauth=expired'), $location);
        self::assertSame([], $this->stateRows());
    }

    public function test_state_records_capped_at_20(): void
    {
        $this->signIn();
        $admin = $this->admin();
        wp_set_current_user($admin);
        $states = [];
        for ($i = 0; $i < 25; $i++) {
            $states[] = $this->start()->start('example-api', $admin)['state'];
            $this->clock->advance(1);
        }

        self::assertCount(OAuthStates::MAX, $this->stateRows());
        self::assertNull($this->states->read($states[0]), 'the oldest went first');
        self::assertNotNull($this->states->read($states[24]));
        // Expired records are swept when the next one is made.
        $this->clock->advance(OAuthStates::TTL_SECONDS + 1);
        $this->start()->start('example-api', $admin);
        self::assertCount(1, $this->stateRows());
    }

    public function test_start_refuses_without_protocol_and_without_https_redirect(): void
    {
        $this->signIn();
        $admin = $this->admin();
        OAuthProtocols::clear();
        try {
            $this->start()->start('example-api', $admin);
            self::fail('Started without Flux Importer Pro');
        } catch (\FluxImporter\Sources\Provider\ProviderError $e) {
            self::assertSame('PRO_REQUIRED', $e->errorCode);
        }
        OAuthProtocols::register($this->protocol);
        $plain = static fn (string $url): string => str_replace(['https://', 'http://localhost', 'http://127.0.0.1'], ['http://', 'http://cms.example.com', 'http://cms.example.com'], $url);
        add_filter('admin_url', $plain);
        try {
            $this->start()->start('example-api', $admin);
            self::fail('Started with a plain http redirect URL');
        } catch (\FluxImporter\Sources\Provider\ProviderError $e) {
            self::assertSame('BAD_CONFIG', $e->errorCode);
            self::assertStringContainsString('https', $e->getMessage());
        } finally {
            remove_filter('admin_url', $plain);
        }
        self::assertSame([], $this->stateRows());
    }

    /**
     * @return array<string, string>
     */
    private function stateRows(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(OAuthStates::PREFIX) . '%'),
            ARRAY_A,
        );

        return array_column(is_array($rows) ? $rows : [], 'option_value', 'option_name');
    }

    private static function time(string $iso): int
    {
        return (new DateTimeImmutable($iso))->getTimestamp();
    }
}
