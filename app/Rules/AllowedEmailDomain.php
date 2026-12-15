<?php

namespace App\Rules;

use App\Models\BlockedEmailDomain;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an address at a throwaway-mail domain.
 *
 * Applied wherever an address enters the system and will later be trusted --
 * registration, a change of address on the profile, a reseller application,
 * and the address an order's codes are sent to. Registration alone is not
 * enough: an account opened with a real address and switched to a throwaway
 * one afterwards ends up in exactly the same place.
 *
 * The message deliberately says what is wrong and what to do, rather than
 * "invalid email". Somebody using a disposable address usually knows it, and
 * somebody who is not should not be left guessing at a rejection.
 */
class AllowedEmailDomain implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (BlockedEmailDomain::blocks($value)) {
            $fail('Please use a permanent e-mail address — temporary and disposable mail services are not accepted.');
        }
    }
}
