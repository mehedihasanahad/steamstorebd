<?php

namespace App\Models;

use App\Jobs\SendEmailVerification;
use App\Models\Concerns\HasTwoFactorAuthentication;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasTwoFactorAuthentication, Notifiable;

    /**
     * Deliberately without `is_admin` and `wallet_balance`.
     *
     * Everything here can be set straight from a validated request. Those two
     * cannot: one is the admin flag and the other is money. Leaving them
     * fillable meant that the day somebody wrote `$user->update($validated)`
     * against a request carrying `is_admin=1`, the request would have been
     * granted -- no call site did, but the gap does not need a call site
     * today, it needs one ever.
     *
     * The two-factor columns are guarded for the same reason and written the
     * same way -- see HasTwoFactorAuthentication.
     *
     * The legitimate writers assign the attribute directly, which is not mass
     * assignment and is not guarded. Factories run inside Model::unguarded(),
     * so the test suite is unaffected.
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'google_id',
        'avatar',
        'referral_code',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Send the confirm-your-address message through the store's own template.
     *
     * Laravel's default builds a MailMessage from its markdown components and
     * sends it inline. This one is a queued job on the house template, so the
     * shopper is not left waiting on an SMTP handshake at the one moment they
     * are deciding whether this shop works. SendEmailVerification builds the
     * signed link, so `verification.verify` is unchanged.
     */
    public function sendEmailVerificationNotification(): void
    {
        SendEmailVerification::dispatch($this);
    }

    protected function casts(): array
    {
        return [
            'email_verified_at'         => 'datetime',
            'blocked_at'                => 'datetime',
            'password'                  => 'hashed',
            'is_admin'                  => 'boolean',
            'wallet_balance'            => 'decimal:2',

            // Ciphertext at rest, under APP_KEY. A copy of the users table is
            // not a working set of authenticators, and the recovery codes in
            // it are not a way in.
            'two_factor_secret'         => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at'   => 'datetime',
            'two_factor_last_used_at'   => 'integer',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_admin && ! $this->isBlocked();
    }

    /*
    |--------------------------------------------------------------------------
    | Blocking
    |--------------------------------------------------------------------------
    |
    | A blocked account cannot sign in, cannot keep a session it already had,
    | and cannot be sent a password-reset link to get back in with. The flag
    | is a nullable timestamp rather than a boolean so the admin screen can
    | say when it happened as well as that it did.
    |
    | Like is_admin, these columns are not mass-assignable -- see $fillable.
    | block() and unblock() are the way they move.
    |
    */

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    public function block(?string $reason = null, ?self $by = null): void
    {
        $this->forceFill([
            'blocked_at'          => now(),
            'blocked_reason'      => $reason,
            'blocked_by_admin_id' => $by?->id,
            // Nothing they were already signed in with survives this.
            'remember_token'      => null,
        ])->save();
    }

    public function unblock(): void
    {
        $this->forceFill([
            'blocked_at'          => null,
            'blocked_reason'      => null,
            'blocked_by_admin_id' => null,
        ])->save();
    }

    public function blockedByAdmin(): BelongsTo
    {
        return $this->belongsTo(self::class, 'blocked_by_admin_id');
    }

    public function scopeBlocked(Builder $query): Builder
    {
        return $query->whereNotNull('blocked_at');
    }

    public function scopeNotBlocked(Builder $query): Builder
    {
        return $query->whereNull('blocked_at');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function addedGiftCardCodes(): HasMany
    {
        return $this->hasMany(GiftCardCode::class, 'added_by_admin_id');
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class)->latest();
    }

    /** Products this shopper saved for later. */
    public function favourites(): HasMany
    {
        return $this->hasMany(Favourite::class);
    }

    public function hasFavourited(int $giftCardCategoryId): bool
    {
        return $this->favourites()->where('gift_card_category_id', $giftCardCategoryId)->exists();
    }

    public function referralUsages(): HasMany
    {
        return $this->hasMany(ReferralUsage::class, 'referrer_id')->latest();
    }
}
