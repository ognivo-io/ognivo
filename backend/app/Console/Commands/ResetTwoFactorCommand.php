<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\TwoFactor\ResetUserTwoFactorAction;
use App\Models\User;
use App\Support\Cast;
use Illuminate\Console\Command;

/**
 * Artisan CLI recovery command for resetting a user's or locked-out administrator's 2FA.
 */
final class ResetTwoFactorCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'auth:reset-2fa {email : Email address of the user} {--force : Skip confirmation prompt}';

    /**
     * @var string
     */
    protected $description = 'Reset two-factor authentication for a user account (CLI recovery)';

    public function handle(ResetUserTwoFactorAction $action): int
    {
        $email = strtolower(trim(Cast::string($this->argument('email'), '')));
        if ($email === '') {
            $this->error('Email address is required.');

            return self::FAILURE;
        }

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->error(sprintf('No user found with email [%s].', $email));

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled() && $user->twoFactorMethods()->count() === 0) {
            $this->warn(sprintf('User [%s] does not have two-factor authentication enabled.', $user->email));

            return self::SUCCESS;
        }

        if (! (bool) $this->option('force') && ! $this->confirm(sprintf('Reset 2FA and invalidate all sessions for [%s]?', $user->email))) {
            $this->line('Cancelled.');

            return self::SUCCESS;
        }

        $previousMethod = $action->handle($user, 'artisan');
        $this->info(sprintf(
            'Two-factor authentication reset for [%s]%s. All active sessions have been invalidated.',
            $user->email,
            $previousMethod !== null ? " (previous method: {$previousMethod->value})" : '',
        ));

        return self::SUCCESS;
    }
}
