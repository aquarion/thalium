<?php

namespace App\Support;

/**
 * Resolves SANCTUM_TOKEN_EXPIRATION into the value for config('sanctum.expiration').
 *
 * Sanctum treats a falsy expiration as "tokens never expire", so a blank or mistyped
 * value must not collapse to 0. Anything invalid falls back to the default instead.
 */
class TokenExpiration
{
    /** 90 days, in minutes. */
    public const DEFAULT_MINUTES = 60 * 24 * 90;

    /** 10 years, in minutes: the largest accepted value. */
    public const MAX_MINUTES = 60 * 24 * 3650;

    /**
     * @return int|null Minutes until a token expires; null means expiry is disabled.
     */
    public static function fromEnv(mixed $value): ?int
    {
        if ($value === null) {
            return self::DEFAULT_MINUTES;
        }

        if (is_int($value)) {
            return ($value > 0 && $value <= self::MAX_MINUTES) ? $value : self::DEFAULT_MINUTES;
        }

        if (! is_string($value)) {
            return self::DEFAULT_MINUTES;
        }

        $value = trim($value);

        if ($value === '0' || strtolower($value) === 'never') {
            return null;
        }

        // Digits only, and short enough that the int cast cannot overflow.
        if (preg_match('/^[0-9]{1,9}$/', $value) !== 1) {
            return self::DEFAULT_MINUTES;
        }

        $minutes = (int) $value;

        return ($minutes > 0 && $minutes <= self::MAX_MINUTES) ? $minutes : self::DEFAULT_MINUTES;

    }// end fromEnv()

}// end class
