<?php

declare(strict_types=1);

namespace App\Actions\TwoFactor;

use App\DTO\TwoFactor\StartTotpSetupDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\AuthService;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\ValueObjects\TwoFactor\TotpSetupData;
use Illuminate\Validation\ValidationException;

/**
 * Starts TOTP setup by verifying current password and persisting a pending encrypted secret.
 */
final class StartTotpSetupAction
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly TotpDriver $totpDriver,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, StartTotpSetupDTO $dto): TotpSetupData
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

        $setup = $this->totpDriver->generateSetupData($user);

        UserTwoFactorMethod::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'status' => TwoFactorMethodStatus::Pending->value,
            ],
            [
                'method' => TwoFactorMethod::Totp,
                'secret' => $setup->secret,
                'last_totp_timestamp' => null,
                'confirmed_at' => null,
                'last_used_at' => null,
            ],
        );

        return $setup;
    }
}
