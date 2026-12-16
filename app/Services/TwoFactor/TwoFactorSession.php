<?php

namespace App\Services\TwoFactor;

use App\Models\User;

/**
 * The one place that knows what "already challenged" means.
 *
 * Passing the challenge is a fact about a session, not about an account: the
 * admin proves they hold the phone once per sign-in, and the proof dies with
 * the session. Keeping the key and the user-id check in one class is what
 * stops the middleware and the pages from drifting apart on the question.
 *
 * The id is stored alongside the flag on purpose. Laravel keeps session data
 * across the id regeneration that happens at login, so a bare boolean could
 * in principle be carried from one account into another on a shared session;
 * comparing the id makes the proof belong to the admin who gave it.
 */
class TwoFactorSession
{
    private const PASSED_KEY = 'two_factor.passed_user_id';

    private const PENDING_SECRET_KEY = 'two_factor.pending_secret';

    public static function markPassed(User $user): void
    {
        // A fresh id for the session that is now fully authenticated: the
        // cookie somebody held while only half way through the door is not
        // the cookie they leave with.
        session()->regenerate();
        session()->put(self::PASSED_KEY, $user->getKey());
    }

    public static function hasPassed(User $user): bool
    {
        return session()->get(self::PASSED_KEY) === $user->getKey();
    }

    public static function forget(): void
    {
        session()->forget(self::PASSED_KEY);
    }

    /*
    |--------------------------------------------------------------------------
    | Enrolment
    |--------------------------------------------------------------------------
    |
    | The secret shown on the setup screen is held in the session, not on the
    | account, until a code proves the phone has it. Two reasons: an enrolment
    | abandoned halfway leaves nothing behind, and an admin moving to a new
    | phone keeps the old one working until the new one is proven.
    |
    */

    public static function pendingSecret(): ?string
    {
        return session()->get(self::PENDING_SECRET_KEY);
    }

    public static function setPendingSecret(string $secret): void
    {
        session()->put(self::PENDING_SECRET_KEY, $secret);
    }

    public static function forgetPendingSecret(): void
    {
        session()->forget(self::PENDING_SECRET_KEY);
    }
}
