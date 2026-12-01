<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Support\TokenExpiration;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();

    }// end tearDown()

    private function makeUser(): User
    {
        return UserFactory::new()->create(['password' => bcrypt('secret-pass')]); // pragma: allowlist secret

    }// end makeUser()

    private function login(User $user): TestResponse
    {
        return $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
            'device_name' => 'iPad',
        ]);

    }// end login()

    public function test_default_expiry_is_ninety_days(): void
    {
        $this->assertSame(60 * 24 * 90, config('sanctum.expiration'));
        $this->assertSame('', config('sanctum.token_prefix'));

    }// end test_default_expiry_is_ninety_days()

    public function test_expired_token_is_json_401_on_api_and_gate_but_fresh_token_passes(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = $this->makeUser();
        $old = $user->createToken('old')->plainTextToken;

        Carbon::setTestNow(now()->addMinutes(61));
        $fresh = $user->createToken('fresh')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($old)->get('/api/v1/me')->assertStatus(401)->assertJsonStructure(['message']);
        $this->app['auth']->forgetGuards();
        $this->withToken($old)->get('/auth/checkLogin')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($fresh)->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($fresh)->get('/auth/checkLogin')->assertOk();

    }// end test_expired_token_is_json_401_on_api_and_gate_but_fresh_token_passes()

    public function test_default_config_expires_a_token_after_ninety_days(): void
    {
        $token = $this->makeUser()->createToken('t')->plainTextToken;

        Carbon::setTestNow(now()->addMinutes(config('sanctum.expiration') - 1));
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        Carbon::setTestNow(now()->addMinutes(2));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertStatus(401);

    }// end test_default_config_expires_a_token_after_ninety_days()

    public function test_invalid_expiration_env_fails_safe_and_still_expires_tokens(): void
    {
        config(['sanctum.expiration' => TokenExpiration::fromEnv('abc')]);
        $user = $this->makeUser();
        $old = $user->createToken('old')->plainTextToken;

        Carbon::setTestNow(now()->addDays(91));
        $fresh = $user->createToken('fresh')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($old)->getJson('/api/v1/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($old)->get('/auth/checkLogin')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($fresh)->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($fresh)->get('/auth/checkLogin')->assertOk();

    }// end test_invalid_expiration_env_fails_safe_and_still_expires_tokens()

    public function test_token_with_own_expires_at_is_rejected_after_it(): void
    {
        $token = $this->makeUser()->createToken('t', ['*'], now()->addMinutes(10))->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        Carbon::setTestNow(now()->addMinutes(11));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/auth/checkLogin')->assertStatus(401);

    }// end test_token_with_own_expires_at_is_rejected_after_it()

    public function test_null_expiration_never_expires(): void
    {
        config(['sanctum.expiration' => null]);
        $token = $this->makeUser()->createToken('t')->plainTextToken;

        Carbon::setTestNow(now()->addYears(5));
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/auth/checkLogin')->assertOk();

    }// end test_null_expiration_never_expires()

    public function test_login_returns_expires_at_ninety_days_out(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');

        $this->login($this->makeUser())
            ->assertOk()
            ->assertJsonPath('expires_at', '2026-05-30T12:00:00.000000Z')
            ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'name', 'email']]);

    }// end test_login_returns_expires_at_ninety_days_out()

    public function test_login_expires_at_honours_configured_expiration(): void
    {
        config(['sanctum.expiration' => 30]);
        Carbon::setTestNow('2026-03-01 12:00:00');

        $this->login($this->makeUser())->assertJsonPath('expires_at', '2026-03-01T12:30:00.000000Z');

    }// end test_login_expires_at_honours_configured_expiration()

    public function test_login_expires_at_is_null_when_expiration_is_null(): void
    {
        config(['sanctum.expiration' => null]);

        $response = $this->login($this->makeUser())->assertOk();

        $this->assertArrayHasKey('expires_at', $response->json());
        $this->assertNull($response->json('expires_at'));

    }// end test_login_expires_at_is_null_when_expiration_is_null()

}// end class
