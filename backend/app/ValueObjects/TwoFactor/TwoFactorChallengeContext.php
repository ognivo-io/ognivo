<?php

declare(strict_types=1);

namespace App\ValueObjects\TwoFactor;

use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethodStatus;

/**
 * Context passed to a two-factor method driver when preparing or verifying a challenge.
 */
final readonly class TwoFactorChallengeContext
{
    public function __construct(
        public EmailCodePurpose $purpose,
        public TwoFactorMethodStatus $methodStatus = TwoFactorMethodStatus::Active,
        public ?string $targetEmail = null,
    ) {}
}
