<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a block into something that takes effect now, not at next sign-in.
 *
 * Refusing a blocked account at the login form is the easy half. The half
 * that matters is the session the account already has: without this, blocking
 * somebody who is signed in does nothing at all until their cookie expires,
 * and they carry on placing orders for another two hours.
 *
 * So the check runs on every authenticated request, on the storefront and in
 * the admin panel alike. The session is destroyed rather than merely refused,
 * which is what makes "cannot do anything in any way" true: the next request
 * arrives as a guest and every `auth` route turns it away on its own.
 *
 * One query per authenticated request, on an indexed column, against a row
 * the session guard has already loaded.
 */
class EnsureUserIsNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->isBlocked()) {
            return $next($request);
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $message = 'This account has been suspended. Contact support if you believe this is a mistake.';

        // A JSON caller gets JSON. The storefront's cart and favourite
        // endpoints answer that way, and handing them a redirect to a login
        // page would be parsed as a successful response.
        if ($request->expectsJson()) {
            abort(403, $message);
        }

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
