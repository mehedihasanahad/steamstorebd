<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\TwoFactor\TwoFactorAuthenticator;
use App\Services\TwoFactor\TwoFactorSession;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Pairing a phone with the account, and the paper way back in.
 *
 * Reached two ways. The first time, nobody chooses to come here: the gate
 * sends every super admin who has no authenticator yet, and will not let them
 * into the panel until they have one. Afterwards it sits under Settings, for
 * moving to a new phone or printing a fresh set of recovery codes.
 *
 * The secret lives in the session while the admin is pointing their camera at
 * it and only reaches the account once a code proves the phone has it. An
 * enrolment abandoned at the QR screen therefore leaves nothing behind, and
 * an admin re-pairing keeps their old phone working until the new one is
 * proven -- the window in which neither phone works is never opened.
 *
 * Everything that would weaken the factor -- a new phone, new codes -- asks
 * for the account password first. The attacker this guards against is not a
 * stranger but an unlocked laptop.
 */
class TwoFactorSetup extends Page implements HasForms
{
    use InteractsWithForms;

    public const STEP_ENROL = 'enrol';

    public const STEP_RECOVERY = 'recovery';

    public const STEP_MANAGE = 'manage';

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static ?string $navigationGroup = 'Settings';
    protected static ?string $navigationLabel = 'Two-Factor Auth';
    protected static ?string $title = 'Two-factor authentication';
    protected static ?int $navigationSort = 20;
    protected static string $view = 'filament.pages.two-factor-setup';
    protected static ?string $slug = 'two-factor-setup';

    public string $step = self::STEP_MANAGE;

    /**
     * Whether to drop the panel chrome. Decided once, at mount, and left
     * alone: Livewire swaps the component's own HTML but not the layout
     * around it, so a flag that moved with $step would put a sidebar-less
     * page inside a sidebar halfway through the flow.
     */
    public bool $chromeless = false;

    /** Shown once, on the screen that creates them, and never again. */
    public array $recoveryCodes = [];

    public ?array $data = [];

    public function mount(): void
    {
        $user = $this->admin();

        // The gate lets this page through unchallenged so a new admin can
        // enrol. That hole has to close the moment there is something to
        // challenge: otherwise a stolen password alone would be enough to
        // pair a new phone from here.
        if ($user->hasTwoFactorEnabled() && ! TwoFactorSession::hasPassed($user)) {
            redirect()->to(TwoFactorChallenge::getUrl());

            return;
        }

        $this->step = $user->hasTwoFactorEnabled() ? self::STEP_MANAGE : self::STEP_ENROL;
        $this->chromeless = $this->step === self::STEP_ENROL;

        if ($this->step === self::STEP_ENROL) {
            $this->prepareSecret();
        }

        $this->form->fill();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->requiresTwoFactor() ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * The panel chrome is hidden until there is an authenticator on the
     * account: every link in it would bounce straight back here anyway, and a
     * sidebar full of dead ends reads as a broken panel rather than a step.
     */
    public function getLayout(): string
    {
        return $this->chromeless
            ? 'filament-panels::components.layout.simple'
            : parent::getLayout();
    }

    /** Only read by the simple layout, which draws the brand above the card. */
    public function hasLogo(): bool
    {
        return true;
    }

    public function getHeading(): string
    {
        return match ($this->step) {
            self::STEP_RECOVERY => 'Save your recovery codes',
            self::STEP_ENROL    => 'Set up your authenticator',
            default             => 'Two-factor authentication',
        };
    }

    public function getSubheading(): ?string
    {
        return match ($this->step) {
            self::STEP_RECOVERY => 'Shown once. Store them somewhere that is not the phone you just paired.',
            self::STEP_ENROL    => 'Scan this with Google Authenticator, Microsoft Authenticator, Authy, or any app that takes a QR code.',
            default             => null,
        };
    }

    protected function getLayoutData(): array
    {
        return ['hasTopbar' => false, 'maxWidth' => null];
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('code')
                    ->label('Code from your app')
                    ->placeholder('000000')
                    ->helperText('Six digits, refreshed every 30 seconds.')
                    ->required()
                    ->autofocus()
                    ->autocomplete('one-time-code')
                    ->extraInputAttributes(['inputmode' => 'numeric', 'maxlength' => 7]),
            ])
            ->statePath('data');
    }

    /**
     * Prove the phone, then switch it on.
     *
     * The recovery codes are made here rather than at the QR screen so they
     * belong to a pairing that is known to work -- a set of codes for an
     * enrolment that was abandoned would be a set of codes that opens an
     * account whose owner never finished setting it up.
     */
    public function confirm(): void
    {
        $user = $this->admin();
        $this->throttle($user, 'confirm');

        $secret = TwoFactorSession::pendingSecret();

        if (blank($secret)) {
            // Session expired while they were fetching their phone.
            $this->prepareSecret();

            throw ValidationException::withMessages([
                'data.code' => 'That setup expired. Scan the new code and try again.',
            ]);
        }

        $code = $this->form->getState()['code'] ?? '';
        $usedAt = app(TwoFactorAuthenticator::class)->verify($secret, $code);

        if ($usedAt === null) {
            throw ValidationException::withMessages([
                'data.code' => 'That code is not right. Check your phone\'s clock if it keeps failing.',
            ]);
        }

        RateLimiter::clear($this->throttleKey($user, 'confirm'));

        $this->recoveryCodes = app(TwoFactorAuthenticator::class)->generateRecoveryCodes();
        $user->enableTwoFactor($secret, $this->recoveryCodes, $usedAt);

        TwoFactorSession::forgetPendingSecret();

        // They have just proved the phone, so this sign-in counts as
        // challenged: sending them back to the challenge page to type a
        // second code from the same app would be ceremony, not security.
        TwoFactorSession::markPassed($user);

        $this->step = self::STEP_RECOVERY;
        $this->form->fill();

        Notification::make()
            ->title('Two-factor authentication is on')
            ->body('Keep the recovery codes somewhere that is not your phone.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reenrol')
                ->label('Pair a new phone')
                ->icon('heroicon-o-device-phone-mobile')
                ->color('gray')
                ->visible(fn (): bool => $this->canManage())
                ->modalHeading('Pair a new phone')
                ->modalDescription('The authenticator on your current phone stops working as soon as the new one is confirmed.')
                ->modalSubmitActionLabel('Start')
                ->form([
                    TextInput::make('password')
                        ->label('Your password')
                        ->password()
                        ->required()
                        ->currentPassword(),
                ])
                ->action(function (): void {
                    $this->prepareSecret();
                    $this->step = self::STEP_ENROL;
                    $this->form->fill();
                }),

            Action::make('regenerateRecoveryCodes')
                ->label('New recovery codes')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => $this->canManage())
                ->modalHeading('Replace your recovery codes')
                ->modalDescription('The codes you have now stop working. Any that were already used stay used.')
                ->modalSubmitActionLabel('Replace them')
                ->form([
                    TextInput::make('password')
                        ->label('Your password')
                        ->password()
                        ->required()
                        ->currentPassword(),
                ])
                ->action(function (): void {
                    $user = $this->admin();

                    $this->recoveryCodes = app(TwoFactorAuthenticator::class)->generateRecoveryCodes();
                    $user->replaceRecoveryCodes($this->recoveryCodes);

                    $this->step = self::STEP_RECOVERY;

                    Notification::make()->title('New recovery codes issued')->success()->send();
                }),
        ];
    }

    /**
     * Whether the two destructive actions may run.
     *
     * Asks the account, not $step. A Livewire property is something the
     * browser can set, and "which step am I on" is not a question an
     * authorisation decision should be taking from the browser.
     */
    private function canManage(): bool
    {
        return $this->step === self::STEP_MANAGE && $this->admin()->hasTwoFactorEnabled();
    }

    /** View data rather than Livewire state: the secret is not a form value. */
    protected function getViewData(): array
    {
        $secret = TwoFactorSession::pendingSecret();
        $authenticator = app(TwoFactorAuthenticator::class);

        return [
            'qrCode'          => $secret ? $authenticator->qrCodeSvg($this->admin(), $secret) : null,
            'manualKey'       => $secret ? $authenticator->formatSecretForDisplay($secret) : null,
            'remainingCodes'  => count($this->admin()->twoFactorRecoveryCodes()),
            'confirmedAt'     => $this->admin()->two_factor_confirmed_at,
            'panelUrl'        => filament()->getUrl(),
        ];
    }

    private function prepareSecret(): void
    {
        TwoFactorSession::setPendingSecret(
            app(TwoFactorAuthenticator::class)->generateSecret(),
        );
    }

    /**
     * Five goes a minute. Brute-forcing six digits needs tens of thousands of
     * tries, and this turns that into weeks of them.
     */
    private function throttle(User $user, string $action): void
    {
        $key = $this->throttleKey($user, $action);

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'data.code' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }

    private function throttleKey(User $user, string $action): string
    {
        return 'two-factor:' . $action . ':' . $user->getKey() . '|' . request()->ip();
    }

    private function admin(): User
    {
        return auth()->user();
    }
}
