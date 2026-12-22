<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resets a user's 2FA configuration (used by Admin UI reset and Artisan CLI recovery).
 *
 * Deletes all methods and recovery codes, invalidates email codes, clears switch cache,
 * and increments session_version to invalidate all active browser sessions for the target user.
 */
final class ResetUserTwoFactorAction
{
    public function __construct(
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @param  'admin'|'artisan'  $via
     */
    public function handle(User $target, string $via = 'admin'): ?TwoFactorMethod
    {
        return DB::transaction(function () use ($target, $via): ?TwoFactorMethod {
            $active = $target->activeTwoFactorMethod()->lockForUpdate()->first();
            $previousMethod = $active?->method;

            $target->twoFactorMethods()->delete();
            $this->recoveryCodes->deleteAll($target);
            $this->emailCodeDriver->invalidateAll($target);
            Cache::forget(StartTwoFactorSwitchAction::SWITCH_CACHE_PREFIX.$target->id);
            $target->bumpSessionVersion();

            if ($previousMethod !== null) {
                $this->recordAudit($target, $previousMethod, $via);
            }

            return $previousMethod;
        });
    }

    private function recordAudit(User $target, TwoFactorMethod $previousMethod, string $via): void
    {
        if ($via === 'artisan') {
            $this->auditRecorder->artisanReset($target, $previousMethod);

            return;
        }

        $this->auditRecorder->adminReset($target, $previousMethod);
    }
}
