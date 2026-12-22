<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\Services\TwoFactor\TwoFactorMethodRegistry;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;

/**
 * Method-agnostic second-factor verification action supporting active drivers and recovery codes.
 */
final class VerifySecondFactorAction
{
    public function __construct(
        private readonly TwoFactorMethodRegistry $registry,
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * Verify a second-factor assertion against the specified method or recovery code.
     *
     * @return array{verified: bool, used_recovery_code: bool, remaining_recovery_codes: int}
     */
    public function handle(
        User $user,
        TwoFactorMethod $method,
        TwoFactorAssertionDTO $assertion,
        TwoFactorChallengeContext $context,
        bool $allowRecoveryCode = true,
        ?int $failureActorId = null,
    ): array {
        if ($assertion->usesRecoveryCode()) {
            return $this->verifyRecoveryCode($user, $method, $assertion, $context, $allowRecoveryCode, $failureActorId);
        }

        $driver = $this->registry->for($method);
        $verified = $driver->verifyAssertion($user, $assertion, $context);
        $remaining = $this->recoveryCodes->remainingCount($user);

        if (! $verified) {
            $this->auditRecorder->challengeFailed($user, $method, $context->purpose->value, 'invalid_code', $failureActorId);

            return [
                'verified' => false,
                'used_recovery_code' => false,
                'remaining_recovery_codes' => $remaining,
            ];
        }

        $this->auditRecorder->challengeSucceeded($user, $method, $context->purpose->value, false);

        return [
            'verified' => true,
            'used_recovery_code' => false,
            'remaining_recovery_codes' => $remaining,
        ];
    }

    /**
     * @return array{verified: bool, used_recovery_code: bool, remaining_recovery_codes: int}
     */
    private function verifyRecoveryCode(
        User $user,
        TwoFactorMethod $method,
        TwoFactorAssertionDTO $assertion,
        TwoFactorChallengeContext $context,
        bool $allowRecoveryCode,
        ?int $failureActorId,
    ): array {
        if (! $allowRecoveryCode || $assertion->recoveryCode === null) {
            $this->auditRecorder->challengeFailed($user, $method, $context->purpose->value, 'invalid_recovery_code', $failureActorId);

            return [
                'verified' => false,
                'used_recovery_code' => true,
                'remaining_recovery_codes' => $this->recoveryCodes->remainingCount($user),
            ];
        }

        $consumed = $this->recoveryCodes->consume($user, $assertion->recoveryCode);
        $remaining = $this->recoveryCodes->remainingCount($user);

        if (! $consumed) {
            $this->auditRecorder->challengeFailed($user, $method, $context->purpose->value, 'invalid_recovery_code', $failureActorId);

            return [
                'verified' => false,
                'used_recovery_code' => true,
                'remaining_recovery_codes' => $remaining,
            ];
        }

        $this->auditRecorder->recoveryCodeUsed($user, $method, $context->purpose->value, $remaining);
        $this->auditRecorder->challengeSucceeded($user, $method, $context->purpose->value, true);

        return [
            'verified' => true,
            'used_recovery_code' => true,
            'remaining_recovery_codes' => $remaining,
        ];
    }
}
