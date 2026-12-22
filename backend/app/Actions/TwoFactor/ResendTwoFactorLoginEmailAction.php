<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Models\User;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\PendingLoginChallengeStore;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;

/**
 * Resends a login 2FA email code for an active pending email challenge while enforcing cooldown.
 */
final class ResendTwoFactorLoginEmailAction
{
    public function __construct(
        private readonly PendingLoginChallengeStore $challengeStore,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{
     *     status: 'sent'|'expired'|'cooldown'|'mail_failed',
     *     metadata: TwoFactorChallengeMetadata|null,
     *     retry_after: int,
     *     reason: string|null,
     *     masked_email: string|null,
     *     expires_at: string|null,
     * }
     */
    public function handle(string $challengeId): array
    {
        $challenge = $this->challengeStore->get($challengeId);
        if ($challenge === null || $challenge['method'] !== TwoFactorMethod::Email->value) {
            return [
                'status' => 'expired',
                'metadata' => null,
                'retry_after' => 0,
                'reason' => null,
                'masked_email' => null,
                'expires_at' => null,
            ];
        }

        /** @var User|null $user */
        $user = User::query()->find($challenge['user_id']);
        if ($user === null) {
            $this->challengeStore->delete($challengeId);

            return [
                'status' => 'expired',
                'metadata' => null,
                'retry_after' => 0,
                'reason' => null,
                'masked_email' => null,
                'expires_at' => null,
            ];
        }

        $cooldownRemaining = $this->emailCodeDriver->resendCooldownRemainingSeconds($user, EmailCodePurpose::Login);
        if ($cooldownRemaining > 0) {
            $this->auditRecorder->throttled($user, TwoFactorMethod::Email, 'email_send', 'cooldown');

            return [
                'status' => 'cooldown',
                'metadata' => null,
                'retry_after' => $cooldownRemaining,
                'reason' => null,
                'masked_email' => null,
                'expires_at' => null,
            ];
        }

        try {
            $metadata = $this->emailCodeDriver->prepareChallenge(
                $user,
                new TwoFactorChallengeContext(EmailCodePurpose::Login, TwoFactorMethodStatus::Active),
            );
            $this->auditRecorder->emailCodeSent($user, EmailCodePurpose::Login->value, null);

            return [
                'status' => 'sent',
                'metadata' => $metadata,
                'retry_after' => 0,
                'reason' => null,
                'masked_email' => $metadata->maskedEmail,
                'expires_at' => $metadata->expiresAt,
            ];
        } catch (TwoFactorMailDeliveryException $e) {
            $this->auditRecorder->emailCodeFailed($user, EmailCodePurpose::Login->value, $e->reason, $e->errorClass, null);

            return [
                'status' => 'mail_failed',
                'metadata' => null,
                'retry_after' => 0,
                'reason' => $e->reason,
                'masked_email' => EmailCodeDriver::maskEmail($user->email),
                'expires_at' => $challenge['expires_at'],
            ];
        }
    }
}
