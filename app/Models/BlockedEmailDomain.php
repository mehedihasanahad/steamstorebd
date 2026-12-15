<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A mail domain no account may be opened with.
 *
 * Matching is on the domain and everything under it, so blocking
 * "mailinator.com" also refuses "mail.mailinator.com" -- throwaway providers
 * hand out wildcard subdomains freely, and a list that only matched the apex
 * would be worked around by the next sign-up.
 *
 * The whole list is cached, because every registration, profile change and
 * reseller application asks it the same question. Any write clears the cache,
 * so an admin adding a domain sees it take effect on the next request.
 */
class BlockedEmailDomain extends Model
{
    public const CACHE_KEY = 'blocked_email_domains';

    protected $fillable = [
        'domain',
        'note',
        'created_by_admin_id',
    ];

    protected static function booted(): void
    {
        $forget = fn () => Cache::forget(self::CACHE_KEY);

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Stored bare and lower-case however it was typed, so "@Mailinator.COM ",
     * "mailinator.com" and "https://mailinator.com" are one row and not three.
     */
    public function setDomainAttribute(?string $value): void
    {
        $this->attributes['domain'] = static::normalise($value);
    }

    public static function normalise(?string $value): string
    {
        $value = Str::of((string) $value)->trim()->lower()
            ->replaceMatches('#^[a-z]+://#', '')   // a pasted URL
            ->after('@')                            // a pasted address
            ->before('/')                           // a trailing path
            ->trim('.')
            ->value();

        return $value;
    }

    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_admin_id');
    }

    /** @return list<string> */
    public static function all_domains(): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn () => static::query()->orderBy('domain')->pluck('domain')->all(),
        );
    }

    /** Is this address at a blocked domain, or at a subdomain of one? */
    public static function blocks(?string $email): bool
    {
        $host = Str::of((string) $email)->trim()->lower()->after('@')->value();

        if ($host === '') {
            return false;
        }

        foreach (static::all_domains() as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when(
            filled($term),
            fn (Builder $q) => $q->where('domain', 'like', '%' . addcslashes((string) $term, '%_\\') . '%'),
        );
    }
}
