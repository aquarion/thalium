<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

    }// end setUp()

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();

    }// end tearDown()

    private function makeUser(): User
    {
        return UserFactory::new()->create(['password' => bcrypt('secret-pass')]); // pragma: allowlist secret

    }// end makeUser()

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();

    }// end fresh()

    public function test_refresh_returns_new_working_token_with_same_name_and_fresh_expiry(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');
        $user = $this->makeUser();
        $old = $user->createToken('iPad')->plainTextToken;

        Carbon::setTestNow('2026-03-11 12:00:00');
        $response = $this->withToken($old)->postJson('/api/v1/token/refresh')
            ->assertOk()
            ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'name', 'email']])
            ->assertJsonPath('expires_at', '2026-06-09T12:00:00.000000Z')
            ->assertJsonPath('user.email', $user->email);

        $new = $response->json('token');
        $this->assertNotSame($old, $new);
        $this->assertSame('iPad', PersonalAccessToken::findToken($new)->name);

        $this->fresh();
        $this->withToken($new)->getJson('/api/v1/me')->assertOk();

    }// end test_refresh_returns_new_working_token_with_same_name_and_fresh_expiry()

    public function test_old_token_survives_a_grace_period_then_is_rejected_everywhere(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');
        $user = $this->makeUser();
        $old = $user->createToken('iPad')->plainTextToken;

        $new = $this->withToken($old)->postJson('/api/v1/token/refresh')->assertOk()->json('token');

        $this->fresh();
        $this->withToken($old)->getJson('/api/v1/me')->assertOk();
        $this->fresh();
        $this->withToken($old)->get('/auth/checkLogin')->assertOk();

        Carbon::setTestNow(now()->addMinutes(6));

        $this->fresh();
        $this->withToken($old)->getJson('/api/v1/me')->assertStatus(401);
        $this->fresh();
        $this->withToken($old)->get('/auth/checkLogin')->assertStatus(401);

        $this->fresh();
        $this->withToken($new)->getJson('/api/v1/me')->assertOk();
        $this->fresh();
        $this->withToken($new)->get('/auth/checkLogin')->assertOk();

    }// end test_old_token_survives_a_grace_period_then_is_rejected_everywhere()

    public function test_grace_period_is_five_minutes_and_rows_are_kept(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');
        $user = $this->makeUser();
        $old = $user->createToken('iPad');

        $this->withToken($old->plainTextToken)->postJson('/api/v1/token/refresh')->assertOk();

        $this->assertSame(2, $user->tokens()->count());
        $this->assertSame(
            '2026-03-01 12:05:00',
            $old->accessToken->fresh()->expires_at->format('Y-m-d H:i:s')
        );

    }// end test_grace_period_is_five_minutes_and_rows_are_kept()

    public function test_an_earlier_own_expires_at_is_not_extended(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');
        $user = $this->makeUser();
        $old = $user->createToken('iPad', ['*'], now()->addMinute());

        $this->withToken($old->plainTextToken)->postJson('/api/v1/token/refresh')->assertOk();

        $this->assertSame(
            '2026-03-01 12:01:00',
            $old->accessToken->fresh()->expires_at->format('Y-m-d H:i:s')
        );

    }// end test_an_earlier_own_expires_at_is_not_extended()

    public function test_refresh_without_token_is_json_401_without_accept_header(): void
    {
        $this->post('/api/v1/token/refresh')
            ->assertStatus(401)
            ->assertJsonStructure(['message']);

    }// end test_refresh_without_token_is_json_401_without_accept_header()

    public function test_refresh_with_a_transient_token_is_a_deliberate_4xx_not_500(): void
    {
        Sanctum::actingAs($this->makeUser(), ['*']);

        $this->postJson('/api/v1/token/refresh')
            ->assertStatus(400)
            ->assertJsonStructure(['message']);

        $this->assertSame(0, PersonalAccessToken::count());

    }// end test_refresh_with_a_transient_token_is_a_deliberate_4xx_not_500()

    public function test_other_tokens_of_the_user_are_untouched(): void
    {
        $user = $this->makeUser();
        $ipad = $user->createToken('iPad');
        $iphone = $user->createToken('iPhone');

        $this->withToken($ipad->plainTextToken)->postJson('/api/v1/token/refresh')->assertOk();

        $this->assertNull($iphone->accessToken->fresh()->expires_at);
        $this->fresh();
        $this->withToken($iphone->plainTextToken)->getJson('/api/v1/me')->assertOk();

    }// end test_other_tokens_of_the_user_are_untouched()

    public function test_refresh_has_its_own_throttle_key_separate_from_login(): void
    {
        $user = $this->makeUser();

        // Exhaust the login limiter.
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong', 'device_name' => 'x']) // pragma: allowlist secret
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong', 'device_name' => 'x']) // pragma: allowlist secret
            ->assertStatus(429);

        // Refresh still has its full allowance: ten calls pass, the eleventh is a JSON 429.
        $token = $user->createToken('iPad')->plainTextToken;
        for ($i = 1; $i <= 10; $i++) {
            $this->fresh();
            $response = $this->withToken($token)->postJson('/api/v1/token/refresh')->assertOk();
            $token = $response->json('token');
        }

        $this->fresh();
        $this->withToken($token)->postJson('/api/v1/token/refresh')
            ->assertStatus(429)
            ->assertJsonStructure(['message']);

    }// end test_refresh_has_its_own_throttle_key_separate_from_login()

    public function test_refresh_copies_the_abilities_of_the_old_token(): void
    {
        $user = $this->makeUser();
        $old = $user->createToken('iPad', ['read'])->plainTextToken;

        $response = $this->withToken($old)->postJson('/api/v1/token/refresh')->assertOk();

        $new = PersonalAccessToken::findToken($response->json('token'));
        $this->assertSame(['read'], $new->abilities);
        $this->assertTrue($new->can('read'));
        $this->assertFalse($new->can('write'));
        $this->assertSame('iPad', $new->name);

    }// end test_refresh_copies_the_abilities_of_the_old_token()
}// end class
