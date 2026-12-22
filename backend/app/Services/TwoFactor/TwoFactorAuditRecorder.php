<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;

/**
 * Collaborator responsible for recording all two-factor authentication audit events.
 *
 * Strictly forbids secrets, TOTP URIs, QR payloads, 6-digit codes, and recovery codes.
 */
final class TwoFactorAuditRecorder
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly AuditContext $auditContext,
    ) {}

    public function enabled(User $user, TwoFactorMethod $method): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorEnabled,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: ['method' => $method->value],
            pii: ['email' => $user->email],
        ));
    }

    public function disabled(User $user, TwoFactorMethod $previousMethod, bool $usedRecoveryCode): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorDisabled,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'previous_method' => $previousMethod->value,
                'used_recovery_code' => $usedRecoveryCode,
            ],
            pii: ['email' => $user->email],
        ));
    }

    public function methodChanged(User $user, TwoFactorMethod $previousMethod, TwoFactorMethod $newMethod, bool $usedRecoveryCode): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorMethodChanged,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'previous_method' => $previousMethod->value,
                'new_method' => $newMethod->value,
                'used_recovery_code' => $usedRecoveryCode,
            ],
            pii: ['email' => $user->email],
        ));
    }

    public function challengeSucceeded(User $user, TwoFactorMethod $method, string $purpose, bool $usedRecoveryCode): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorChallengeSucceeded,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => $method->value,
                'purpose' => $purpose,
                'used_recovery_code' => $usedRecoveryCode,
            ],
            pii: ['email' => $user->email],
            actorId: $user->id,
        ));
    }

    public function challengeFailed(User $user, TwoFactorMethod $method, string $purpose, string $reason, ?int $actorId = null): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
            action: AuditAction::AuthTwoFactorChallengeFailed,
            outcome: AuditOutcome::Failed,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => $method->value,
                'purpose' => $purpose,
                'reason' => $reason,
            ],
            pii: ['email' => $user->email],
            actorId: $actorId,
        ));
    }

    public function throttled(?User $user, ?TwoFactorMethod $method, string $purpose, string $scope): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
            action: AuditAction::AuthTwoFactorThrottled,
            outcome: AuditOutcome::Denied,
            subject: $user,
            tenantUserId: $user?->id,
            visibility: $user !== null ? 'tenant' : 'admin',
            context: [
                'method' => $method?->value,
                'purpose' => $purpose,
                'scope' => $scope,
            ],
            pii: $user !== null ? ['email' => $user->email] : [],
            actorId: $user?->id,
        ));
    }

    public function emailCodeSent(User $user, string $purpose, ?int $actorId = null): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
            action: AuditAction::AuthTwoFactorEmailCodeSent,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => TwoFactorMethod::Email->value,
                'purpose' => $purpose,
            ],
            pii: ['email' => $user->email],
            actorId: $actorId,
        ));
    }

    public function emailCodeFailed(User $user, string $purpose, string $reason, ?string $errorClass = null, ?int $actorId = null): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
            action: AuditAction::AuthTwoFactorEmailCodeFailed,
            outcome: AuditOutcome::Failed,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => TwoFactorMethod::Email->value,
                'purpose' => $purpose,
                'reason' => $reason,
                'error_class' => $errorClass,
            ],
            pii: ['email' => $user->email],
            actorId: $actorId,
        ));
    }

    public function recoveryCodeUsed(User $user, TwoFactorMethod $method, string $purpose, int $remainingCount): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorRecoveryCodeUsed,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => $method->value,
                'purpose' => $purpose,
                'remaining_recovery_codes' => $remainingCount,
            ],
            pii: ['email' => $user->email],
            actorId: $user->id,
        ));
    }

    public function recoveryCodesRegenerated(User $user, TwoFactorMethod $method, bool $usedRecoveryCode, int $count): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorRecoveryCodesRegenerated,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'method' => $method->value,
                'used_recovery_code' => $usedRecoveryCode,
                'count' => $count,
            ],
            pii: ['email' => $user->email],
        ));
    }

    public function adminReset(User $target, TwoFactorMethod $previousMethod): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorAdminReset,
            outcome: AuditOutcome::Success,
            subject: $target,
            tenantUserId: $target->id,
            visibility: 'tenant',
            context: [
                'previous_method' => $previousMethod->value,
                'reset_via' => 'admin',
            ],
            pii: ['email' => $target->email],
        ));
    }

    public function artisanReset(User $target, TwoFactorMethod $previousMethod): void
    {
        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::AuthTwoFactorArtisanReset,
            outcome: AuditOutcome::Success,
            subject: $target,
            tenantUserId: $target->id,
            visibility: 'tenant',
            context: [
                'previous_method' => $previousMethod->value,
                'reset_via' => 'artisan',
            ],
            pii: ['email' => $target->email],
            actorType: 'system',
            actorLabel: 'artisan:auth:reset-2fa',
        ));
    }

    public function deniedWhileImpersonating(User $user, string $action): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
            action: AuditAction::AuthTwoFactorDenied,
            outcome: AuditOutcome::Denied,
            subject: $user,
            tenantUserId: $user->id,
            impersonatorId: $this->auditContext->getImpersonatorId(),
            visibility: 'tenant',
            context: [
                'reason' => 'forbidden_while_impersonating',
                'action' => $action,
            ],
        ));
    }
}
