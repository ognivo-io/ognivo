<?php

declare(strict_types=1);

namespace App\Queries\TwoFactor;

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\Services\TwoFactor\SmtpAvailabilityChecker;

/**
 * Read-only query returning a user's two-factor authentication status and available methods.
 */
final class GetUserTwoFactorStatusQuery
{
    public function __construct(
        private readonly RecoveryCodeManager $recoveryCodes,
        private readonly SmtpAvailabilityChecker $smtpChecker,
    ) {}

    /**
     * @return array{
     *     enabled: bool,
     *     method: string|null,
     *     confirmed_at: string|null,
     *     last_used_at: string|null,
     *     pending_method: string|null,
     *     recovery_codes_remaining: int,
     *     smtp_configured: bool,
     *     available_methods: list<array{method: string, recommended: bool, available: bool}>
     * }
     */
    public function handle(User $user): array
    {
        $active = $user->activeTwoFactorMethod()->first();
        $pending = $user->pendingTwoFactorMethod()->first();
        $smtpConfigured = $this->smtpChecker->isConfigured();

        return [
            'enabled' => $active !== null,
            'method' => $active?->method->value,
            'confirmed_at' => $active?->confirmed_at?->toISOString(),
            'last_used_at' => $active?->last_used_at?->toISOString(),
            'pending_method' => $pending?->method->value,
            'recovery_codes_remaining' => $active !== null ? $this->recoveryCodes->remainingCount($user) : 0,
            'smtp_configured' => $smtpConfigured,
            'available_methods' => [
                [
                    'method' => TwoFactorMethod::Totp->value,
                    'recommended' => true,
                    'available' => true,
                ],
                [
                    'method' => TwoFactorMethod::Email->value,
                    'recommended' => false,
                    'available' => $smtpConfigured,
                ],
            ],
        ];
    }
}
