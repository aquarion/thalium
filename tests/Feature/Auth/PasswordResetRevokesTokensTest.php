<?php

namespace Tests\Feature\Auth;

use App\Listeners\RevokeApiTokensOnPasswordReset;
use Database\Factories\UserFactory;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PasswordResetRevokesTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_listener_is_registered_for_password_reset(): void
    {
        $this->assertTrue(Event::hasListeners(PasswordReset::class));

    }// end test_a_listener_is_registered_for_password_reset()

    public function test_web_password_reset_revokes_all_of_that_users_tokens_only(): void
    {
        $user = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $user->createToken('iPad');
        $user->createToken('iPhone');
        $otherToken = $other->createToken('iPad');

        $resetToken = Password::createToken($user);

        $this->post('/password/reset', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'brand-new-pass', // pragma: allowlist secret
            'password_confirmation' => 'brand-new-pass', // pragma: allowlist secret
        ])->assertRedirect();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, PersonalAccessToken::count());
        $this->assertSame($other->id, PersonalAccessToken::first()->tokenable_id);

        // Web behaviour unchanged: the reset logs the user into the web session.
        $this->assertAuthenticatedAs($user);

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken->plainTextToken)->getJson('/api/v1/me')->assertOk();

    }// end test_web_password_reset_revokes_all_of_that_users_tokens_only()

    public function test_the_listener_fails_loudly_for_a_user_model_without_api_tokens(): void
    {
        $user = new class extends User {};

        $this->expectException(\LogicException::class);

        (new RevokeApiTokensOnPasswordReset)->handle(new PasswordReset($user));

    }// end test_the_listener_fails_loudly_for_a_user_model_without_api_tokens()

}// end class
