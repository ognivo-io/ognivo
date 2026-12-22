<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Models\User;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;
use Illuminate\Validation\ValidationException;

/**
 * Sends a single-use email code for sensitive actions (disable, switch, regenerate, email/password change)
 * or resends a pending email setup code.
 */
final class RequestSensitiveActionEmailCodeAction
{
    public function __construct(
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{status: 'sent'|'cooldown', metadata: TwoFactorChallengeMetadata|null, retry_after: int}
     *
     * @throws ValidationException
     * @throws TwoFactorMailDeliveryException
     */
    public function handle(User $user, EmailCodePurpose $purpose = EmailCodePurpose::SensitiveAction): array
    {
        if ($purpose === EmailCodePurpose::Setup) {
            $pending = $user->pendingTwoFactorMethod()->first();
            if ($pending === null || $pending->method !== TwoFactorMethod::Email) {
                throw ValidationException::withMessages([
                    'method' => [__('messages.two_factor.no_pending_setup')],
                ]);
            }
        }

        if ($purpose === EmailCodePurpose::SensitiveAction) {
            $active = $user->activeTwoFactorMethod()->first();
            if ($active === null || $active->method !== TwoFactorMethod::Email) {
                throw ValidationException::withMessages([
                    'method' => [__('messages.two_factor.email_method_not_active')],
                ]);
            }
        }

        $cooldown = $this->emailCodeDriver->resendCooldownRemainingSeconds($user, $purpose);
        if ($cooldown > 0) {
            $this->auditRecorder->throttled($user, TwoFactorMethod::Email, 'email_send', 'cooldown');

            return [
                'status' => 'cooldown',
                'metadata' => null,
                'retry_after' => $cooldown,
            ];
        }

        try {
            $metadata = $this->emailCodeDriver->prepareChallenge(
                $user,
                new TwoFactorChallengeContext(
                    $purpose,
                    $purpose === EmailCodePurpose::Setup ? TwoFactorMethodStatus::Pending : TwoFactorMethodStatus::Active,
                ),
            );
            $this->auditRecorder->emailCodeSent($user, $purpose->value, $user->id);

            return [
                'status' => 'sent',
                'metadata' => $metadata,
                'retry_after' => 0,
            ];
        } catch (TwoFactorMailDeliveryException $e) {
            $this->auditRecorder->emailCodeFailed($user, $purpose->value, $e->reason, $e->errorClass, $user->id);

            throw $e;
        }
    }
}
