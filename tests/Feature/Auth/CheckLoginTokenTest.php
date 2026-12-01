<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class CheckLoginTokenTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return UserFactory::new()->create();

    }// end makeUser()

    public function test_session_login_still_passes(): void
    {
        $this->actingAs($this->makeUser())
            ->get('/auth/checkLogin')
            ->assertOk()
            ->assertSee('Yes');

    }// end test_session_login_still_passes()

    public function test_valid_token_passes(): void
    {
        $token = $this->makeUser()->createToken('t')->plainTextToken;

        $this->withToken($token)->get('/auth/checkLogin')->assertOk()->assertSee('Yes');

    }// end test_valid_token_passes()

    public function test_no_credentials_is_401(): void
    {
        $this->get('/auth/checkLogin')->assertStatus(401);

    }// end test_no_credentials_is_401()

    public function test_garbage_token_is_401(): void
    {
        $this->withToken('999|notarealtoken')->get('/auth/checkLogin')->assertStatus(401);

    }// end test_garbage_token_is_401()

    public function test_revoked_token_is_401(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('t');

        $this->withToken($token->plainTextToken)->get('/auth/checkLogin')->assertOk();

        $token->accessToken->delete();
        $this->app['auth']->forgetGuards();

        $this->withToken($token->plainTextToken)->get('/auth/checkLogin')->assertStatus(401);

    }// end test_revoked_token_is_401()

    public function test_token_request_starts_no_session_and_sets_no_cookie(): void
    {
        $token = $this->makeUser()->createToken('t')->plainTextToken;

        $response = $this->withToken($token)->get('/auth/checkLogin');

        $response->assertOk();
        $this->assertSame([], $response->headers->getCookies());
        $this->assertFalse(app('session.store')->isStarted());

    }// end test_token_request_starts_no_session_and_sets_no_cookie()

    public function test_cookie_request_still_gets_its_session(): void
    {
        $user = $this->makeUser();

        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password']); // pragma: allowlist secret
        $login->assertRedirect();
        $cookie = collect($login->headers->getCookies())
            ->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertNotNull($cookie);

        // A brand new "browser request": no leftover session store or guard state.
        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->get('/auth/checkLogin')->assertStatus(401);

        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->get('/auth/checkLogin')
            ->assertOk()
            ->assertSee('Yes');

    }// end test_cookie_request_still_gets_its_session()

    public function test_token_of_deleted_user_is_401(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('t')->plainTextToken;
        $user->delete();

        $this->withToken($token)->get('/auth/checkLogin')->assertStatus(401);

    }// end test_token_of_deleted_user_is_401()

    public function test_token_created_already_expired_is_401(): void
    {
        // sanctum.expiration is null, so the token row's own expires_at is what applies.
        $token = $this->makeUser()->createToken('t', ['*'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->get('/auth/checkLogin')->assertStatus(401);

    }// end test_token_created_already_expired_is_401()

    public function test_session_cookie_with_basic_auth_header_still_passes(): void
    {
        // A non-bearer Authorization header (e.g. nginx basic auth) must not stop the cookie session being used.
        $cookie = $this->sessionCookieFor($this->makeUser());

        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('Authorization', 'Basic '.base64_encode('a:b'))
            ->get('/auth/checkLogin')
            ->assertOk()
            ->assertSee('Yes');

    }// end test_session_cookie_with_basic_auth_header_still_passes()

    public function test_session_cookie_with_invalid_bearer_is_401(): void
    {
        $cookie = $this->sessionCookieFor($this->makeUser());

        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->withToken('999|notarealtoken')
            ->get('/auth/checkLogin')
            ->assertStatus(401);

    }// end test_session_cookie_with_invalid_bearer_is_401()

    public function test_empty_bearer_is_401(): void
    {
        $this->withHeader('Authorization', 'Bearer ')->get('/auth/checkLogin')->assertStatus(401);

    }// end test_empty_bearer_is_401()

    private function sessionCookieFor(User $user): Cookie
    {
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password']); // pragma: allowlist secret
        $login->assertRedirect();
        $cookie = collect($login->headers->getCookies())
            ->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertNotNull($cookie);

        return $cookie;

    }// end sessionCookieFor()

}// end class
