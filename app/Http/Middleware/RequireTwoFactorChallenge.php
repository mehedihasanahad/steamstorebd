<?php

namespace App\Http\Middleware;

use App\Filament\Pages\TwoFactorChallenge;
use App\Filament\Pages\TwoFactorSetup;
use App\Services\TwoFactor\TwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second half of the admin door.
 *
 * A password gets the super admin as far as this middleware and no further.
 * Every authenticated panel request passes through here, so the panel cannot
 * be reached by deep-linking past the challenge: there is no page in it that
 * is not behind this check.
 *
 * Three states, in order:
 *
 * 1. Not enrolled yet -> the setup page, and nothing else. Enrolment is
 *    forced rather than offered, because 2FA that an admin has to remember to
 *    switch on is 2FA that the one account worth attacking does not have.
 * 2. Enrolled, not challenged on this session -> the challenge page.
 * 3. Challenged -> through, for the life of the session.
 *
 * Exempt: the two pages above, which would otherwise redirect to themselves,
 * and logout, which has to work from inside the gate -- an admin who cannot
 * get past the challenge must still be able to leave, rather than being stuck
 * on a page with no way out of it.
 *
 * On Livewire: the panel's AJAX requests do not come through this stack --
 * Livewire re-applies its own persistent middleware instead. That is not a
 * way round the gate, because mounting a component needs a snapshot signed by
 * this server, and a snapshot only exists once the page it belongs to has
 * rendered. This middleware is what stops those pages rendering.
 */
class RequireTwoFactorChallenge
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->requiresTwoFactor()) {
            return $next($request);
        }

        if ($this->isExempt($request)) {
            return $next($request);
        }

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->to(TwoFactorSetup::getUrl());
        }

        if (! TwoFactorSession::hasPassed($user)) {
            return redirect()->to(TwoFactorChallenge::getUrl());
        }

        return $next($request);
    }

    /**
     * The routes that have to work from inside the gate.
     *
     * Matched on the name's tail rather than the full name so this holds if
     * the panel is ever renamed or a second one is added.
     */
    private function isExempt(Request $request): bool
    {
        return $request->routeIs(
            '*.pages.two-factor-setup',
            '*.pages.two-factor-challenge',
            '*.auth.logout',
        );
    }
}
