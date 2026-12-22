<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\ConfirmTwoFactorSetupDTO;
use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\ValueObjects\TwoFactor\RecoveryCodesBatch;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Confirms pending Email 2FA setup, activates it, generates 8 recovery codes, and bumps session_version.
 */
final class ConfirmEmailTwoFactorSetupAction
{
    public function __construct(
        private readonly EmailCodeDriver $emailCodeDriver,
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

        $verified = $this->emailCodeDriver->verifyAssertion(
            $user,
            new TwoFactorAssertionDTO(code: $dto->code),
            new TwoFactorChallengeContext(EmailCodePurpose::Setup, TwoFactorMethodStatus::Pending),
        );

        if (! $verified) {
            $this->auditRecorder->challengeFailed($user, TwoFactorMethod::Email, EmailCodePurpose::Setup->value, 'invalid_code', $user->id);

            throw ValidationException::withMessages([
                'code' => [__('messages.two_factor.invalid_code')],
            ]);
        }

        return DB::transaction(function () use ($user): array {
            $pending = UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('method', TwoFactorMethod::Email->value)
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
            $this->auditRecorder->enabled($user, TwoFactorMethod::Email);

            return [
                'recovery_codes' => $batch,
                'session_version' => $sessionVersion,
            ];
        });
    }
}
