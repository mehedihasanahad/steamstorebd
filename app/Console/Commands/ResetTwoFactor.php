<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * The way back in when the phone and the recovery codes are both gone.
 *
 * It has to exist, and it has to be here rather than in the panel: an admin
 * who cannot answer the challenge cannot reach a screen inside the panel to
 * clear it, and a screen that let one admin clear another's authenticator
 * would make the second factor only as strong as the weakest admin account.
 * Server access is the authority this falls back on, which is the same
 * authority that could read APP_KEY anyway.
 *
 *     php artisan admin:two-factor-reset admin@example.com
 *
 * Clearing is all it does. The next time that account opens the panel it is
 * sent to the setup page and pairs a phone again before it can do anything.
 */
class ResetTwoFactor extends Command
{
    protected $signature = 'admin:two-factor-reset
                            {email : The admin account to clear the authenticator from}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Clear an admin\'s authenticator so they can pair a new phone.';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No account with that address.');

            return self::FAILURE;
        }

        if (! $user->is_admin) {
            $this->error($user->email . ' is not an admin, so there is nothing to clear.');

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->info($user->email . ' has no authenticator set up. They will be asked to pair one on their next sign-in.');

            return self::SUCCESS;
        }

        $this->warn('This clears the authenticator and every recovery code on ' . $user->email . '.');
        $this->line('Anyone holding that password can then pair their own phone at the next sign-in.');

        if (! $this->option('force') && ! $this->confirm('Clear it?')) {
            $this->line('Left alone.');

            return self::SUCCESS;
        }

        $user->resetTwoFactor();

        $this->info('Cleared. ' . $user->email . ' will be asked to pair a phone the next time they open the panel.');

        return self::SUCCESS;
    }
}
