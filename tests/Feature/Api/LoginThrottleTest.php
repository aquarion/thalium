<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

    }// end setUp()

    private function badLogin(User $user)
    {
        return $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong', // pragma: allowlist secret
            'device_name' => 'iPad',
        ]);

    }// end badLogin()

    public function test_login_allows_five_attempts_then_returns_json_429(): void
    {
        $user = UserFactory::new()->create();

        for ($i = 1; $i <= 5; $i++) {
            $this->badLogin($user)->assertStatus(422);
        }

        $this->badLogin($user)
            ->assertStatus(429)
            ->assertJsonStructure(['message']);

    }// end test_login_allows_five_attempts_then_returns_json_429()

    public function test_throttled_login_has_retry_after_and_rejects_a_correct_password_too(): void
    {
        $user = UserFactory::new()->create(['password' => bcrypt('secret-pass')]); // pragma: allowlist secret

        for ($i = 1; $i <= 5; $i++) {
            $this->badLogin($user)->assertStatus(422);
        }

        $this->badLogin($user)->assertStatus(429)->assertHeader('Retry-After');

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
            'device_name' => 'iPad',
        ])->assertStatus(429);

    }// end test_throttled_login_has_retry_after_and_rejects_a_correct_password_too()

    public function test_token_holder_is_unaffected_by_the_login_limit(): void
    {
        $user = UserFactory::new()->create();
        $token = $user->createToken('t')->plainTextToken;

        for ($i = 1; $i <= 6; $i++) {
            $this->badLogin($user);
        }

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

    }// end test_token_holder_is_unaffected_by_the_login_limit()

    public function test_other_api_routes_keep_the_general_limiter(): void
    {
        $token = UserFactory::new()->create()->createToken('t')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        $this->assertTrue($response->headers->has('X-RateLimit-Limit'));
        $this->assertGreaterThan(5, (int) $response->headers->get('X-RateLimit-Limit'));

    }// end test_other_api_routes_keep_the_general_limiter()

}// end class
