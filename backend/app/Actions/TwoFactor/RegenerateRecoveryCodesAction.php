<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\RegenerateRecoveryCodesDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Services\AuthService;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\RecoveryCodesBatch;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Validation\ValidationException;

/**
 * Replaces a user's recovery codes with a freshly generated batch after verifying password + 2FA.
 */
final class RegenerateRecoveryCodesAction
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly VerifySecondFactorAction $verifySecondFactor,
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, RegenerateRecoveryCodesDTO $dto): RecoveryCodesBatch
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

        $batch = $this->recoveryCodes->regenerateBatch($user);
        $this->auditRecorder->recoveryCodesRegenerated($user, $active->method, $verification['used_recovery_code'], $batch->count());

        return $batch;
    }
}
