<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\TwoFactor\TwoFactorAuthenticator;
use App\Services\TwoFactor\TwoFactorSession;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The gate itself: the password is already right, the phone is not yet shown.
 *
 * Nothing on this page is reachable from the panel, and nothing in the panel
 * is reachable from this page until the code checks out -- the middleware
 * sees to that. All that is left here is the typing.
 *
 * Two ways through it. A six-digit code from the authenticator, which is the
 * normal one, and a recovery code for the day the phone is in a river. Each
 * recovery code works once and is struck off as it is spent, so a printed
 * list that is found later is worth less than it looks.
 *
 * Both are throttled together: five attempts a minute from one account and
 * address. Six digits is a million combinations, and five a minute turns a
 * brute force into something measured in years rather than hours.
 */
class TwoFactorChallenge extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $title = 'Two-factor authentication';
    protected static string $view = 'filament.pages.two-factor-challenge';
    protected static ?string $slug = 'two-factor-challenge';
    protected static bool $shouldRegisterNavigation = false;

    public bool $usingRecoveryCode = false;

    public ?array $data = [];

    public function mount(): void
    {
        $user = $this->admin();

        if (! $user?->requiresTwoFactor()) {
            redirect()->to(filament()->getUrl());

            return;
        }

        // Nothing to challenge yet: they have never paired a phone.
        if (! $user->hasTwoFactorEnabled()) {
            redirect()->to(TwoFactorSetup::getUrl());

            return;
        }

        // Already through on this session. Landing here again, by a stale tab
        // or the back button, should not look like a second demand.
        if (TwoFactorSession::hasPassed($user)) {
            redirect()->to(filament()->getUrl());

            return;
        }

        $this->form->fill();
    }

    public function getLayout(): string
    {
        return 'filament-panels::components.layout.simple';
    }

    /** Only read by the simple layout, which draws the brand above the card. */
    public function hasLogo(): bool
    {
        return true;
    }

    protected function getLayoutData(): array
    {
        // No topbar: the user menu on it offers the panel this page exists to
        // keep them out of. Signing out is offered below the form instead.
        return ['hasTopbar' => false, 'maxWidth' => null];
    }

    public function getHeading(): string
    {
        return $this->usingRecoveryCode ? 'Use a recovery code' : 'Enter your code';
    }

    public function getSubheading(): ?string
    {
        return $this->usingRecoveryCode
            ? 'One of the codes you saved when you set this up. Each works once.'
            : 'Open your authenticator app and type the six digits it shows for ' . config('app.name') . '.';
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                $this->usingRecoveryCode
                    ? TextInput::make('code')
                        ->label('Recovery code')
                        ->placeholder('XXXXXXXX-XXXXXXXX')
                        ->required()
                        ->autofocus()
                        ->autocomplete('off')
                    : TextInput::make('code')
                        ->label('Six-digit code')
                        ->placeholder('000000')
                        ->required()
                        ->autofocus()
                        ->autocomplete('one-time-code')
                        ->extraInputAttributes(['inputmode' => 'numeric', 'maxlength' => 7]),
            ])
            ->statePath('data');
    }

    public function toggleRecoveryCode(): void
    {
        $this->usingRecoveryCode = ! $this->usingRecoveryCode;
        $this->form->fill();
    }

    public function submit()
    {
        $user = $this->admin();
        $this->throttle($user);

        $code = (string) ($this->form->getState()['code'] ?? '');

        $passed = $this->usingRecoveryCode
            ? $this->attemptRecoveryCode($user, $code)
            : $this->attemptAuthenticatorCode($user, $code);

        if (! $passed) {
            throw ValidationException::withMessages([
                'data.code' => $this->usingRecoveryCode
                    ? 'That recovery code is not on your list, or it has been used.'
                    : 'That code is not right. It changes every 30 seconds -- wait for the next one.',
            ]);
        }

        RateLimiter::clear($this->throttleKey($user));
        TwoFactorSession::markPassed($user);

        return redirect()->to(filament()->getUrl());
    }

    private function attemptAuthenticatorCode(User $user, string $code): bool
    {
        $usedAt = app(TwoFactorAuthenticator::class)->verify(
            $user->two_factor_secret,
            $code,
            $user->two_factor_last_used_at,
        );

        if ($usedAt === null) {
            return false;
        }

        // Burn the slice this code came from, so the same digits cannot be
        // replayed for the rest of their 30 seconds.
        $user->markTwoFactorCodeUsed($usedAt);

        return true;
    }

    private function attemptRecoveryCode(User $user, string $code): bool
    {
        if (! $user->consumeRecoveryCode($code)) {
            return false;
        }

        $remaining = count($user->twoFactorRecoveryCodes());

        Notification::make()
            ->title('Recovery code used')
            ->body($remaining > 0
                ? $remaining . ' ' . str('code')->plural($remaining) . ' left. Issue a new set from Settings once you have your phone back.'
                : 'That was your last one. Pair a phone and print a new set from Settings now.')
            ->warning()
            ->persistent()
            ->send();

        return true;
    }

    private function throttle(User $user): void
    {
        $key = $this->throttleKey($user);

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'data.code' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }

    private function throttleKey(User $user): string
    {
        return 'two-factor:challenge:' . $user->getKey() . '|' . request()->ip();
    }

    private function admin(): ?User
    {
        return auth()->user();
    }
}
