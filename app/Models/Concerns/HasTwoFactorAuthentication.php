<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Hash;

/**
 * The authenticator state carried by an account.
 *
 * Kept out of User itself because it is a self-contained subject -- a secret,
 * a set of recovery codes, and the two facts about when each was last used --
 * and User is long enough already.
 *
 * None of these columns are mass-assignable (see User::$fillable). Everything
 * here writes with forceFill, which is deliberate: the only way a secret gets
 * set is by calling one of these methods, so there is no request shape that
 * can set one by accident.
 */
trait HasTwoFactorAuthentication
{
    /**
     * Who the challenge applies to.
     *
     * The super admin, and nobody else. There is no separate tier in this
     * shop -- `is_admin` is that account -- so the gate reads the flag that
     * already exists rather than inventing a second one. Shoppers sign in at
     * the storefront exactly as before; this is a panel door, not a site one.
     */
    public function requiresTwoFactor(): bool
    {
        return (bool) $this->is_admin;
    }

    /** Enrolled and proven: a code from the app has been checked at least once. */
    public function hasTwoFactorEnabled(): bool
    {
        return filled($this->two_factor_secret) && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Switch it on, once the first code from the app has checked out.
     *
     * Confirming at the same moment the secret is stored is what stops an
     * account being locked out by a half-finished enrolment: a secret that
     * was never proven against the phone holding it is never written here.
     */
    public function enableTwoFactor(string $secret, array $recoveryCodes, int $usedAt): void
    {
        $this->forceFill([
            'two_factor_secret'         => $secret,
            'two_factor_recovery_codes' => $recoveryCodes,
            'two_factor_confirmed_at'   => now(),
            'two_factor_last_used_at'   => $usedAt,
        ])->save();
    }

    /**
     * Back to square one: next time they open the panel they enrol again.
     *
     * This is the lost-phone path, and the only thing that clears a secret.
     */
    public function resetTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_secret'         => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_last_used_at'   => null,
        ])->save();
    }

    /** Remember the slice a code came from, so the same code is refused twice. */
    public function markTwoFactorCodeUsed(int $usedAt): void
    {
        $this->forceFill(['two_factor_last_used_at' => $usedAt])->save();
    }

    /** @return array<int, string> */
    public function twoFactorRecoveryCodes(): array
    {
        return $this->two_factor_recovery_codes ?? [];
    }

    public function replaceRecoveryCodes(array $codes): void
    {
        $this->forceFill(['two_factor_recovery_codes' => $codes])->save();
    }

    /**
     * Spend a recovery code.
     *
     * One use each: the code is struck off the list before this returns true,
     * so a list that leaks is worth less every time it is used. Comparison is
     * through hash_equals over the whole list rather than in_array, so the
     * time this takes does not depend on how close a guess was.
     */
    public function consumeRecoveryCode(string $code): bool
    {
        $candidate = strtoupper(trim($code));

        if ($candidate === '') {
            return false;
        }

        $remaining = [];
        $matched = false;

        foreach ($this->twoFactorRecoveryCodes() as $stored) {
            if (! $matched && hash_equals($stored, $candidate)) {
                $matched = true;

                continue;
            }

            $remaining[] = $stored;
        }

        if ($matched) {
            $this->replaceRecoveryCodes($remaining);
        }

        return $matched;
    }

    /**
     * Confirm the account's own password.
     *
     * Asked for before anything that would weaken the second factor, so a
     * borrowed desk with an open panel cannot be used to swap the
     * authenticator over to another phone.
     */
    public function confirmPassword(string $password): bool
    {
        return Hash::check($password, $this->password);
    }
}
