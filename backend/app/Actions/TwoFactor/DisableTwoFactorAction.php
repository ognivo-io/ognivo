<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\DisableTwoFactorDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Services\AuthService;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Disables 2FA after verifying current password and active second factor (or recovery code).
 */
final class DisableTwoFactorAction
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly VerifySecondFactorAction $verifySecondFactor,
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * Returns the new session_version after invalidating all other active sessions.
     *
     * @throws ValidationException
     */
    public function handle(User $user, DisableTwoFactorDTO $dto): int
    {
        if (! $this->authService->verifyAndUpgradePassword($user, $dto->currentPassword)) {
            throw ValidationException::withMessages([
                'current_password' => [__('messages.auth.current_password_invalid')],
            ]);
        }

        $active = $user->activeTwoFactorMethod()->first();
        if ($active === null) {
            throw ValidationException::withMessages([
                'method' => [__('messages.two_factor.not_enabled')],
            ]);
        }

        $verification = $this->verifySecondFactor->handle(
            user: $user,
            method: $active->method,
            assertion: $dto->toAssertion(),
            context: new TwoFactorChallengeContext(EmailCodePurpose::SensitiveAction, TwoFactorMethodStatus::Active),
            allowRecoveryCode: true,
            failureActorId: $user->id,
        );

        if (! $verification['verified']) {
            $field = $dto->toAssertion()->usesRecoveryCode() ? 'recovery_code' : 'code';

            throw ValidationException::withMessages([
                $field => [__($field === 'recovery_code' ? 'messages.two_factor.invalid_recovery_code' : 'messages.two_factor.invalid_code')],
            ]);
        }

        return DB::transaction(function () use ($user, $active, $verification): int {
            $previousMethod = $active->method;
            $user->twoFactorMethods()->delete();
            $this->recoveryCodes->deleteAll($user);
            $this->emailCodeDriver->invalidateAll($user);
            $sessionVersion = $user->bumpSessionVersion();

            $this->auditRecorder->disabled($user, $previousMethod, $verification['used_recovery_code']);

            return $sessionVersion;
        });
    }
}
