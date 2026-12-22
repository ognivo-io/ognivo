<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\StartTwoFactorSwitchDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\AuthService;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\Services\TwoFactor\SmtpAvailabilityChecker;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\TotpSetupData;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Step 1 of switching between TOTP and Email 2FA.
 *
 * Keeps the old method active until Step 2 verifies the new method, and stores a short-lived
 * switch authorization record in Cache (preserving recovery codes per Google's 2SV model).
 */
final class StartTwoFactorSwitchAction
{
    public const string SWITCH_CACHE_PREFIX = '2fa:switch:';

    public function __construct(
        private readonly AuthService $authService,
        private readonly VerifySecondFactorAction $verifySecondFactor,
        private readonly TotpDriver $totpDriver,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly SmtpAvailabilityChecker $smtpChecker,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{target_method: TwoFactorMethod, totp: TotpSetupData|null, email: TwoFactorChallengeMetadata|null}
     *
     * @throws ValidationException
     * @throws TwoFactorMailDeliveryException
     */
    public function handle(User $user, StartTwoFactorSwitchDTO $dto): array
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

        if ($active->method === $dto->targetMethod) {
            throw ValidationException::withMessages([
                'target_method' => [__('messages.two_factor.same_method')],
            ]);
        }

        if ($dto->targetMethod === TwoFactorMethod::Email && ! $this->smtpChecker->isConfigured()) {
            throw TwoFactorMailDeliveryException::smtpNotConfigured();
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

        Cache::put(
            self::SWITCH_CACHE_PREFIX.$user->id,
            [
                'previous_method' => $active->method->value,
                'target_method' => $dto->targetMethod->value,
                'used_recovery_code' => $verification['used_recovery_code'],
            ],
            now()->addMinutes(10),
        );

        if ($dto->targetMethod === TwoFactorMethod::Totp) {
            return $this->initializeTotpPending($user);
        }

        return $this->initializeEmailPending($user);
    }

    /**
     * @return array{target_method: TwoFactorMethod, totp: TotpSetupData, email: null}
     */
    private function initializeTotpPending(User $user): array
    {
        $setup = $this->totpDriver->generateSetupData($user);

        UserTwoFactorMethod::query()->updateOrCreate(
            ['user_id' => $user->id, 'status' => TwoFactorMethodStatus::Pending->value],
            [
                'method' => TwoFactorMethod::Totp,
                'secret' => $setup->secret,
                'last_totp_timestamp' => null,
                'confirmed_at' => null,
                'last_used_at' => null,
            ],
        );

        return [
            'target_method' => TwoFactorMethod::Totp,
            'totp' => $setup,
            'email' => null,
        ];
    }

    /**
     * @return array{target_method: TwoFactorMethod, totp: null, email: TwoFactorChallengeMetadata}
     */
    private function initializeEmailPending(User $user): array
    {
        UserTwoFactorMethod::query()->updateOrCreate(
            ['user_id' => $user->id, 'status' => TwoFactorMethodStatus::Pending->value],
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

            return [
                'target_method' => TwoFactorMethod::Email,
                'totp' => null,
                'email' => $meta,
            ];
        } catch (TwoFactorMailDeliveryException $e) {
            $this->auditRecorder->emailCodeFailed($user, EmailCodePurpose::Setup->value, $e->reason, $e->errorClass, $user->id);

            throw $e;
        }
    }
}
