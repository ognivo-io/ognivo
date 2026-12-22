<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\StartTotpSetupDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\AuthService;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\SmtpAvailabilityChecker;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;
use Illuminate\Validation\ValidationException;

/**
 * Starts Email 2FA setup by verifying password and SMTP availability and sending a setup code synchronously.
 */
final class StartEmailTwoFactorSetupAction
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly SmtpAvailabilityChecker $smtpChecker,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @throws ValidationException
     * @throws TwoFactorMailDeliveryException
     */
    public function handle(User $user, StartTotpSetupDTO $dto): TwoFactorChallengeMetadata
    {
        if (! $this->authService->verifyAndUpgradePassword($user, $dto->currentPassword)) {
            throw ValidationException::withMessages([
                'current_password' => [__('messages.auth.current_password_invalid')],
            ]);
        }

        if ($user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages([
                'method' => [__('messages.two_factor.already_enabled')],
            ]);
        }

        if (! $this->smtpChecker->isConfigured()) {
            throw TwoFactorMailDeliveryException::smtpNotConfigured();
        }

        UserTwoFactorMethod::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'status' => TwoFactorMethodStatus::Pending->value,
            ],
            [
                'method' => TwoFactorMethod::Email,
                'secret' => null,
                'last_totp_timestamp' => null,
                'confirmed_at' => null,
                'last_used_at' => null,
            ],
        );

        try {
            $meta = $this->emailCodeDriver->prepareChallenge(
                $user,
                new TwoFactorChallengeContext(EmailCodePurpose::Setup, TwoFactorMethodStatus::Pending),
            );
            $this->auditRecorder->emailCodeSent($user, EmailCodePurpose::Setup->value, $user->id);

            return $meta;
        } catch (TwoFactorMailDeliveryException $e) {
            $this->auditRecorder->emailCodeFailed($user, EmailCodePurpose::Setup->value, $e->reason, $e->errorClass, $user->id);

            throw $e;
        }
    }
}
