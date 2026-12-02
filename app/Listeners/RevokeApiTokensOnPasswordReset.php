<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;

/**
 * A completed web password reset signs the user out of every API (iOS app) session.
 * Auto-discovered from the type-hinted handle() argument (no manual registration).
 */
class RevokeApiTokensOnPasswordReset
{
    public function handle(PasswordReset $event): void
    {
        // Fail loudly if the password broker is ever pointed at a user model without API tokens.
        if (! $event->user instanceof User) {
            throw new \LogicException('Cannot revoke API tokens for '.get_debug_type($event->user));
        }

        $event->user->tokens()->delete();

    }// end handle()

}// end class
