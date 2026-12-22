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
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\Services\TwoFactor\TwoFactorMethodRegistry;
use App\Support\Cast;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 2 of switching between TOTP and Email 2FA.
 *
 * Atomically promotes the pending target method to active, deletes the old method,
 * preserves existing unused recovery codes intact (Google 2SV model), and bumps session_version.
 */
final class ConfirmTwoFactorSwitchAction
{
    public function __construct(
        private readonly TwoFactorMethodRegistry $registry,
        private readonly EmailCodeDriver $emailCodeDriver,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * @return array{method: TwoFactorMethod, session_version: int}
     *
     * @throws ValidationException
     */
    public function handle(User $user, ConfirmTwoFactorSetupDTO $dto): array
    {
        $authData = Cache::get(StartTwoFactorSwitchAction::SWITCH_CACHE_PREFIX.$user->id);
        if (! is_array($authData)) {
            throw ValidationException::withMessages([
                'code' => [__('messages.two_factor.no_pending_switch')],
            ]);
        }

        $targetMethod = TwoFactorMethod::tryFrom(Cast::string($authData['target_method'] ?? '', ''));
        $previousMethod = TwoFactorMethod::tryFrom(Cast::string($authData['previous_method'] ?? '', ''));
        $usedRecoveryCode = Cast::bool($authData['used_recovery_code'] ?? false);

        if ($targetMethod === null || $previousMethod === null) {
            throw ValidationException::withMessages([
                'code' => [__('messages.two_factor.no_pending_switch')],
            ]);
        }

        $verified = $this->registry->for($targetMethod)->verifyAssertion(
            $user,
            new TwoFactorAssertionDTO(code: $dto->code),
            new TwoFactorChallengeContext(EmailCodePurpose::Setup, TwoFactorMethodStatus::Pending),
        );

        if (! $verified) {
            $this->auditRecorder->challengeFailed($user, $targetMethod, EmailCodePurpose::Setup->value, 'invalid_code', $user->id);

            throw ValidationException::withMessages([
                'code' => [__('messages.two_factor.invalid_code')],
            ]);
        }

        return DB::transaction(function () use ($user, $targetMethod, $previousMethod, $usedRecoveryCode): array {
            $pending = UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('method', $targetMethod->value)
                ->where('status', TwoFactorMethodStatus::Pending->value)
                ->lockForUpdate()
                ->first();

            if ($pending === null) {
                throw ValidationException::withMessages([
                    'code' => [__('messages.two_factor.no_pending_switch')],
                ]);
            }

            UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('status', TwoFactorMethodStatus::Active->value)
                ->delete();

            $pending->status = TwoFactorMethodStatus::Active;
            $pending->confirmed_at = Carbon::now();
            $pending->save();

            $this->emailCodeDriver->invalidateAll($user);
            Cache::forget(StartTwoFactorSwitchAction::SWITCH_CACHE_PREFIX.$user->id);
            $sessionVersion = $user->bumpSessionVersion();

            $this->auditRecorder->methodChanged($user, $previousMethod, $targetMethod, $usedRecoveryCode);

            return [
                'method' => $targetMethod,
                'session_version' => $sessionVersion,
            ];
        });
    }
}
