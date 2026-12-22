<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\ConfirmTwoFactorSetupDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\RecoveryCodesBatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Confirms pending TOTP setup, activates it, generates 8 recovery codes, and bumps session_version.
 */
final class ConfirmTotpSetupAction
{
    public function __construct(
        private readonly TotpDriver $totpDriver,
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{recovery_codes: RecoveryCodesBatch, session_version: int}
     *
     * @throws ValidationException
     */
    public function handle(User $user, ConfirmTwoFactorSetupDTO $dto): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages([
                'method' => [__('messages.two_factor.already_enabled')],
            ]);
        }

        $verified = $this->totpDriver->verifyAndAdvanceTimestamp($user, $dto->code, TwoFactorMethodStatus::Pending);
        if (! $verified) {
            $this->auditRecorder->challengeFailed($user, TwoFactorMethod::Totp, 'setup', 'invalid_code', $user->id);

            throw ValidationException::withMessages([
                'code' => [__('messages.two_factor.invalid_code')],
            ]);
        }

        return DB::transaction(function () use ($user): array {
            $pending = UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('method', TwoFactorMethod::Totp->value)
                ->where('status', TwoFactorMethodStatus::Pending->value)
                ->lockForUpdate()
                ->first();

            if ($pending === null) {
                throw ValidationException::withMessages([
                    'code' => [__('messages.two_factor.no_pending_setup')],
                ]);
            }

            $pending->status = TwoFactorMethodStatus::Active;
            $pending->confirmed_at = Carbon::now();
            $pending->save();

            $batch = $this->recoveryCodes->regenerateBatch($user);
            $sessionVersion = $user->bumpSessionVersion();
            $this->auditRecorder->enabled($user, TwoFactorMethod::Totp);

            return [
                'recovery_codes' => $batch,
                'session_version' => $sessionVersion,
            ];
        });
    }
}
