<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A starting list, so the feature is useful the minute it deploys.
 *
 * These are throwaway-mail providers: an address at one of them is readable by
 * anyone who guesses it and is gone within the hour, which is why they turn up
 * on sign-ups that place orders nobody pays for. The list is deliberately
 * short and uncontroversial -- it is a floor, not an attempt at completeness,
 * and the admin screen is where it is meant to grow.
 *
 * euploading.com and mailtest.cc are on it because they are the two that
 * were actually used here -- the first for the fake orders, the second for the
 * reseller application carrying an XSS probe in its name field.
 *
 * Inserted with a guard rather than a plain insert so re-running the migration
 * on a database where an admin has already added one of these by hand cannot
 * fail on the unique index.
 */
return new class extends Migration
{
    private const DOMAINS = [
        'euploading.com',
        'mailtest.cc',
        'mailinator.com',
        'guerrillamail.com',
        'sharklasers.com',
        'grr.la',
        '10minutemail.com',
        'tempmail.com',
        'temp-mail.org',
        'throwawaymail.com',
        'yopmail.com',
        'getnada.com',
        'dispostable.com',
        'maildrop.cc',
        'trashmail.com',
        'fakeinbox.com',
        'mohmal.com',
        'emailondeck.com',
        'tempmailo.com',
        'moakt.com',
        'luxusmail.org',
        'mailnesia.com',
        'spamgourmet.com',
        'mintemail.com',
        'inboxkitten.com',
        'burnermail.io',
        'anonaddy.me',
        'mail-temp.com',
        'tmpmail.org',
        'minuteinbox.com',
        'nowmymail.com',
    ];

    public function up(): void
    {
        $existing = DB::table('blocked_email_domains')->pluck('domain')->all();

        $rows = collect(self::DOMAINS)
            ->reject(fn (string $domain) => in_array($domain, $existing, true))
            ->map(fn (string $domain) => [
                'domain'     => $domain,
                'note'       => 'Known disposable mail provider',
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        if ($rows !== []) {
            DB::table('blocked_email_domains')->insert($rows);
        }
    }

    public function down(): void
    {
        // Only the rows this migration is responsible for. Anything an admin
        // added themselves stays, because rolling back a seed should not throw
        // away somebody else's work.
        DB::table('blocked_email_domains')->whereIn('domain', self::DOMAINS)->delete();
    }
};
