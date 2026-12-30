<?php

namespace App\Console\Commands;

use App\Models\StaffLog;
use App\Models\User;
use Illuminate\Console\Command;

/** For a super admin who lost their phone and recovery codes, when no other super admin can reset it. */
class StaffResetTwoStep extends Command
{
    protected $signature = 'staff:reset-two-step {email : The email they sign in with}';

    protected $description = 'Turn off a member of staff\'s two-step sign-in, so they set it up again';

    public function handle(): int
    {
        $user = User::whereRaw('lower(email) = ?', [strtolower(trim((string) $this->argument('email')))])->first();

        if (! $user) {
            $this->error('No member of staff has that email.');

            return self::FAILURE;
        }

        $user->forgetTwoFactor();
        StaffLog::record($user->id, 'two_step_reset', 'From the command line');
        $this->info("{$user->name}'s two-step sign-in is off. Super admins set it up again at their next sign-in.");

        return self::SUCCESS;
    }
}
