<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\Turnstile as TurnstileRule;
use App\Services\Turnstile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $rules = ['email' => ['required', 'email']];

        // This form sends mail to an address the sender chooses, which makes
        // it the one endpoint on the site an attacker can point at other
        // people. The per-IP throttle on the route is not enough on its own:
        // a forwarded-for header is cheap and a fresh IP resets the count.
        //
        // Added only when keys are configured, so an environment without them
        // does not reject every request over a field its form never rendered.
        if (Turnstile::enabled()) {
            $rules[Turnstile::FIELD] = ['required', 'string', new TurnstileRule('password_reset')];
        }

        $request->validate($rules);

        // A reset link is a way back into an account. Sending one to a
        // suspended account would undo the suspension by e-mail.
        if (User::where('email', $request->string('email')->lower()->value())->first()?->isBlocked()) {
            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'This account has been suspended. Contact support if you believe this is a mistake.',
            ]);
        }

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        $status = Password::sendResetLink(
            $request->only('email')
        );

        return $status == Password::RESET_LINK_SENT
                    ? back()->with('status', __($status))
                    : back()->withInput($request->only('email'))
                        ->withErrors(['email' => __($status)]);
    }
}
