<?php

namespace App\Listeners;

use Illuminate\Auth\Events\PasswordReset;

/**
 * A completed web password reset signs the user out of every API (iOS app) session.
 * Auto-discovered from the type-hinted handle() argument (no manual registration).
 */
class RevokeApiTokensOnPasswordReset
{
    public function handle(PasswordReset $event): void
    {
        if (method_exists($event->user, 'tokens')) {
            $event->user->tokens()->delete();
        }

    }// end handle()

}// end class
