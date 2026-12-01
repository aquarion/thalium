<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Session\Middleware\StartSession;

/**
 * Requests carrying a bearer token (the iOS app, via nginx auth_request) never
 * start a session, so every Range chunk of a file does not create session rows.
 */
class StartSessionUnlessBearer extends StartSession
{
    public function handle($request, Closure $next)
    {
        if ($request->bearerToken() !== null) {
            return $next($request);
        }

        return parent::handle($request, $next);

    }// end handle()

}// end class
