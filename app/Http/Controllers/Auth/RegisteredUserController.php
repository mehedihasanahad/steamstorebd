<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\AllowedEmailDomain;
use App\Rules\PersonName;
use App\Rules\Turnstile as TurnstileRule;
use App\Services\ReferralService;
use App\Services\Turnstile;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $rules = [
            'name'     => ['required', 'string', 'max:100', new PersonName],
            'email'    => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class, new AllowedEmailDomain],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ];

        // Added only when keys are configured: an environment without them
        // must not reject every sign-up over a field its form never rendered.
        if (Turnstile::enabled()) {
            $rules[Turnstile::FIELD] = ['required', 'string', new TurnstileRule('register')];
        }

        $request->validate($rules);

        $user = User::create([
            'name'          => $request->name,
            'email'         => $request->email,
            'password'      => Hash::make($request->password),
            'referral_code' => app(ReferralService::class)->generateUniqueCode(),
        ]);

        event(new Registered($user));

        Auth::login($user);

        // Continue to checkout if the cart has items, otherwise go home
        if (! empty($request->session()->get('cart'))) {
            return redirect()->route('checkout');
        }

        return redirect()->route('home');
    }
}
