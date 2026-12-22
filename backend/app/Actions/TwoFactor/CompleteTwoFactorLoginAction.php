<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\TwoFactor\CompleteTwoFactorLoginDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Services\TwoFactor\PendingLoginChallengeStore;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\States\User\Active;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Validation\ValidationException;

/**
 * Verifies a pending login 2FA challenge under a distributed lock and records auth.login.success.
 */
final class CompleteTwoFactorLoginAction
{
    public function __construct(
        private readonly PendingLoginChallengeStore $challengeStore,
        private readonly VerifySecondFactorAction $verifySecondFactor,
        private readonly AuditLogger $auditLogger,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{user: User, method: TwoFactorMethod, used_recovery_code: bool, recovery_codes_remaining: int}|null
     *
     * @throws ValidationException
     */
    public function handle(CompleteTwoFactorLoginDTO $dto): ?array
    {
        return $this->challengeStore->withLock($dto->challengeId, function () use ($dto): ?array {
            $challenge = $this->challengeStore->get($dto->challengeId);
            if ($challenge === null) {
                return null;
            }

            /** @var User|null $user */
            $user = User::query()
                ->with(['activeTwoFactorMethod', 'quota', 'roles', 'quotaGroup'])
                ->find($challenge['user_id']);

            if ($user === null || ! $user->status->equals(Active::class)) {
                $this->challengeStore->delete($dto->challengeId);

                return null;
            }

            $method = TwoFactorMethod::tryFrom($challenge['method']);
            if ($method === null) {
                $this->challengeStore->delete($dto->challengeId);

                return null;
            }

            $result = $this->verifySecondFactor->handle(
                user: $user,
                method: $method,
                assertion: $dto->toAssertion(),
                context: new TwoFactorChallengeContext(EmailCodePurpose::Login, TwoFactorMethodStatus::Active),
                allowRecoveryCode: true,
                failureActorId: null,
            );

            if (! $result['verified']) {
                $this->handleVerificationFailure($dto, $user, $method);
            }

            $this->challengeStore->delete($dto->challengeId);

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::AuthLoginSuccess,
                outcome: AuditOutcome::Success,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                context: [
                    'two_factor' => true,
                    'method' => $method->value,
                    'used_recovery_code' => $result['used_recovery_code'],
                ],
                pii: [
                    'email' => $user->email,
                ],
                actorId: $user->id,
            ));

            return [
                'user' => $user,
                'method' => $method,
                'used_recovery_code' => $result['used_recovery_code'],
                'recovery_codes_remaining' => $result['remaining_recovery_codes'],
            ];
        });
    }

    /**
     * @throws ValidationException
     */
    private function handleVerificationFailure(CompleteTwoFactorLoginDTO $dto, User $user, TwoFactorMethod $method): never
    {
        $exhausted = $this->challengeStore->recordFailedAttempt($dto->challengeId);
        if ($exhausted) {
            $this->auditRecorder->challengeFailed($user, $method, EmailCodePurpose::Login->value, 'max_attempts_exceeded', null);
        }

        $field = $dto->toAssertion()->usesRecoveryCode() ? 'recovery_code' : 'code';
        $messageKey = $exhausted
            ? 'messages.two_factor.challenge_max_attempts'
            : ($field === 'recovery_code' ? 'messages.two_factor.invalid_recovery_code' : 'messages.two_factor.invalid_code');

        throw ValidationException::withMessages([
            $field => [__($messageKey)],
        ]);
    }
}
