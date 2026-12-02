<?php

namespace Tests\Feature\WellKnown;

use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppleAppSiteAssociationTest extends TestCase
{
    private const URL = '/.well-known/apple-app-site-association';

    private const TEAM = 'ABCDE12345'; // pragma: allowlist secret

    private function configure(?string $team, array $bundles): void
    {
        config(['applinks.team_id' => $team, 'applinks.bundle_ids' => $bundles]);

    }// end configure()

    private function components(): array
    {
        return [
            ['/' => '/api/*', 'exclude' => true],
            ['/' => '/auth/*', 'exclude' => true],
            ['/' => '/login*', 'exclude' => true],
            ['/' => '/logout*', 'exclude' => true],
            ['/' => '/password/*', 'exclude' => true],
            ['/' => '/_libris/*', 'exclude' => true],
            ['/' => '/_maps/*', 'exclude' => true],
            ['/' => '/_thumbnails/*', 'exclude' => true],
            ['/' => '/document'],
            ['/' => '/system/*'],
            ['/' => '/search'],
        ];

    }// end components()

    private function expected(array $appIds): array
    {
        return [
            'applinks' => ['details' => [['appIDs' => $appIds, 'components' => $this->components()]]],
            'webcredentials' => ['apps' => $appIds],
        ];

    }// end expected()

    public function test_serves_exact_document_for_one_bundle_id(): void
    {
        $this->configure(self::TEAM, ['com.example.thalium']);

        $response = $this->get(self::URL);

        $response->assertStatus(200)
            ->assertExactJson($this->expected(['ABCDE12345.com.example.thalium'])); // pragma: allowlist secret
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertEmpty($response->headers->getCookies());
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertFalse($response->isRedirection());
        $cache = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cache);
        $this->assertStringContainsString('max-age=3600', $cache);

    }// end test_serves_exact_document_for_one_bundle_id()

    public function test_slashes_are_not_escaped(): void
    {
        $this->configure(self::TEAM, ['com.example.thalium']);

        $this->assertStringContainsString('"/api/*"', $this->get(self::URL)->getContent());

    }// end test_slashes_are_not_escaped()

    public function test_two_bundle_ids_keep_order(): void
    {
        $this->configure(self::TEAM, ['com.example.thalium', 'com.example.thalium.beta']);

        $ids = ['ABCDE12345.com.example.thalium', 'ABCDE12345.com.example.thalium.beta']; // pragma: allowlist secret
        $response = $this->get(self::URL)->assertStatus(200);
        $response->assertExactJson($this->expected($ids));
        $this->assertSame($ids, $response->json('applinks.details.0.appIDs'));
        $this->assertSame($ids, $response->json('webcredentials.apps'));

    }// end test_two_bundle_ids_keep_order()

    public function test_missing_team_id_is_404(): void
    {
        $this->configure(null, ['com.example.thalium']);
        $this->get(self::URL)->assertStatus(404);

        $this->configure('', ['com.example.thalium']);
        $this->get(self::URL)->assertStatus(404);

    }// end test_missing_team_id_is_404()

    public function test_invalid_team_ids_are_404(): void
    {
        foreach (['ABCDE1234', 'abcde12345', 'ABCDE123456', 'ABCDE1234-', ' BCDE12345'] as $team) { // pragma: allowlist secret
            $this->configure($team, ['com.example.thalium']);
            $this->get(self::URL)->assertStatus(404);
        }

    }// end test_invalid_team_ids_are_404()

    public function test_no_bundle_ids_is_404(): void
    {
        $this->configure(self::TEAM, []);

        $this->get(self::URL)->assertStatus(404);

    }// end test_no_bundle_ids_is_404()

    public function test_only_invalid_bundle_ids_is_404_and_warns(): void
    {
        Log::spy();
        $this->configure(self::TEAM, ['nodot', 'has space.app']);

        $this->get(self::URL)->assertStatus(404);

        Log::shouldHaveReceived('warning')->times(3); // one per bad id, plus the summary
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'nodot'))->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'has space.app'))->once();

    }// end test_only_invalid_bundle_ids_is_404_and_warns()

    public function test_valid_bundle_ids_are_kept_when_mixed_with_invalid(): void
    {
        Log::spy();
        $this->configure(self::TEAM, ['nodot', 'com.example.thalium', 'has space.app', '.bad.start', 'bad.end.']);

        $this->get(self::URL)->assertStatus(200)
            ->assertExactJson($this->expected(['ABCDE12345.com.example.thalium'])); // pragma: allowlist secret

    }// end test_valid_bundle_ids_are_kept_when_mixed_with_invalid()

    public function test_head_request_works(): void
    {
        $this->configure(self::TEAM, ['com.example.thalium']);

        $response = $this->call('HEAD', self::URL);

        $response->assertStatus(200);
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

    }// end test_head_request_works()

    public function test_no_session_is_started_and_guest_is_served(): void
    {
        $this->configure(self::TEAM, ['com.example.thalium']);

        $response = $this->get(self::URL);

        $response->assertStatus(200);
        $this->assertFalse($this->app['session.store']->isStarted());
        $this->assertFalse($response->isRedirection());
        $this->assertFalse($this->app['auth']->check());

    }// end test_no_session_is_started_and_guest_is_served()

    public static function brokenSettings(): array
    {
        return [
            'missing team id' => [null, ['com.example.thalium'], 'APPLE_TEAM_ID is missing'],
            'invalid team id' => ['nope', ['com.example.thalium'], 'APPLE_TEAM_ID is invalid'],
            'no bundle ids' => [self::TEAM, [], 'APPLE_APP_BUNDLE_IDS has no valid bundle id'],
            'only invalid bundle ids' => [self::TEAM, ['bad id!'], 'APPLE_APP_BUNDLE_IDS has no valid bundle id'],
        ];

    }// end brokenSettings()

    #[DataProvider('brokenSettings')]
    public function test_a_404_logs_which_setting_is_bad_once(?string $team, array $bundles, string $expected): void
    {
        Log::spy();
        $this->configure($team, $bundles);

        $this->get(self::URL)->assertStatus(404);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains($message, '[AASA]') && str_contains($message, $expected))
            ->once();

    }// end test_a_404_logs_which_setting_is_bad_once()

}// end class
