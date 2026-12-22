<?php

declare(strict_types=1);

namespace App\Services\TwoFactor\Contracts;

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;

/**
 * Contract for pluggable second-factor verification drivers (TOTP, Email, future WebAuthn).
 */
interface TwoFactorMethodDriverInterface
{
    public function method(): TwoFactorMethod;

    public function isAvailableForSetup(User $user): bool;

    public function prepareChallenge(User $user, TwoFactorChallengeContext $context): TwoFactorChallengeMetadata;

    public function verifyAssertion(User $user, TwoFactorAssertionDTO $assertion, TwoFactorChallengeContext $context): bool;
}
