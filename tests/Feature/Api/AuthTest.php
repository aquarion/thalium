<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return UserFactory::new()->create(['password' => bcrypt('secret-pass')]); // pragma: allowlist secret

    }// end makeUser()

    private function loginToken(User $user, string $device = 'iPad'): string
    {
        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
            'device_name' => $device,
        ]);
        $response->assertOk();

        return $response->json('token');

    }// end loginToken()

    public function test_login_returns_token_and_user(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
            'device_name' => 'iPad',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email']])
            ->assertJsonMissingPath('user.password');

    }// end test_login_returns_token_and_user()

    public function test_login_rejects_bad_password(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong', // pragma: allowlist secret
            'device_name' => 'iPad',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

    }// end test_login_rejects_bad_password()

    public function test_login_requires_email_and_password(): void
    {
        $this->postJson('/api/v1/login', ['password' => 'x', 'device_name' => 'iPad']) // pragma: allowlist secret
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/v1/login', ['email' => 'a@example.com', 'device_name' => 'iPad'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

    }// end test_login_requires_email_and_password()

    public function test_unknown_email_gets_the_same_error_as_a_wrong_password(): void
    {
        $user = $this->makeUser();

        $wrongPassword = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong', // pragma: allowlist secret
            'device_name' => 'iPad',
        ])->assertStatus(422)->json();

        $unknownEmail = $this->postJson('/api/v1/login', [
            'email' => 'nobody@example.com',
            'password' => 'wrong', // pragma: allowlist secret
            'device_name' => 'iPad',
        ])->assertStatus(422)->json();

        $this->assertSame($wrongPassword, $unknownEmail);

    }// end test_unknown_email_gets_the_same_error_as_a_wrong_password()

    public function test_login_requires_device_name(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_name');

    }// end test_login_requires_device_name()

    public function test_login_rejects_overlong_device_name(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'secret-pass', // pragma: allowlist secret
            'device_name' => str_repeat('a', 256),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_name');

    }// end test_login_rejects_overlong_device_name()

    public function test_me_requires_a_token(): void
    {
        $this->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertJsonStructure(['message']);

    }// end test_me_requires_a_token()

    public function test_me_without_accept_header_is_json_401_not_redirect(): void
    {
        $response = $this->get('/api/v1/me');

        $response->assertStatus(401);
        $response->assertJsonStructure(['message']);

    }// end test_me_without_accept_header_is_json_401_not_redirect()

    public function test_me_returns_user_with_valid_token(): void
    {
        $user = $this->makeUser();
        $token = $this->loginToken($user);

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertExactJson(['id' => $user->id, 'name' => $user->name, 'email' => $user->email]);

    }// end test_me_returns_user_with_valid_token()

    public function test_logout_revokes_only_current_token(): void
    {
        $user = $this->makeUser();
        $t1 = $this->loginToken($user, 'iPad');
        $t2 = $this->loginToken($user, 'iPhone');

        $this->withToken($t1)->postJson('/api/v1/logout')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->withToken($t1)->getJson('/api/v1/me')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($t2)->getJson('/api/v1/me')->assertOk();

    }// end test_logout_revokes_only_current_token()

    public function test_web_login_still_works(): void
    {
        $user = $this->makeUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-pass']) // pragma: allowlist secret
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);

    }// end test_web_login_still_works()

}// end class
