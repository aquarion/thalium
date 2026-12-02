<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Session\Middleware\StartSession;

/**
 * Requests carrying a bearer token (the iOS app, via nginx auth_request) never
 * start a session, so that a Range request for a file does not create a session
 * row per chunk. Only has effect on routes that use this middleware.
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
