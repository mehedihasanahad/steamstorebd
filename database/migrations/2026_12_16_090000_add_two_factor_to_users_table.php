<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Somewhere for an authenticator secret to live.
 *
 * No new rank: `is_admin` is already the flag that says somebody holds the
 * panel, and in this shop that account is the super admin. These columns hang
 * off it rather than off a tier of their own.
 *
 * All four are nullable and start empty, so running this changes nothing for
 * anybody. An admin enrols on their next visit to the panel -- the middleware
 * sends them to the setup page and will not let them past it until the first
 * code from their phone checks out.
 *
 * Both secret columns are written through Laravel's `encrypted` casts, so what
 * lands in the database is ciphertext under APP_KEY: a dump of the users table
 * is not a working set of authenticators.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Text, not string: the ciphertext of a 32-character secret is
            // already past 255 bytes once Laravel's envelope is around it.
            $table->text('two_factor_secret')->nullable()->after('is_admin');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');

            // The TOTP counter of the last code accepted. Codes are valid for
            // a 30-second window, so without this a code read over somebody's
            // shoulder stays usable for the rest of that window. Holding the
            // counter makes every code single-use.
            $table->unsignedBigInteger('two_factor_last_used_at')->nullable()->after('two_factor_confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'two_factor_secret',
                'two_factor_recovery_codes',
                'two_factor_confirmed_at',
                'two_factor_last_used_at',
            ]);
        });
    }
};
