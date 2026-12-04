<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Console\Command;

/**
 * Lost phone and lost recovery codes: whoever can run artisan on the server
 * turns two-factor authentication off for that user.
 */
class DisableTwoFactor extends Command
{
    protected $signature = 'user:two-factor-disable {email : The user\'s email}';

    protected $description = 'Turn two-factor authentication off for a Pete Panel user (lost phone)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (! $user) {
            $this->error('No user with that email.');
            return self::FAILURE;
        }

        if (! $user->hasTwoFactor()) {
            $this->info('Two-factor authentication is already off for ' . $user->email . '.');
            return self::SUCCESS;
        }

        TwoFactor::disable($user);
        $this->info('Two-factor authentication is off for ' . $user->email . '. They can sign in with the password and turn it on again.');

        return self::SUCCESS;
    }
}
