<?php

declare(strict_types=1);

namespace App\ValueObjects\TwoFactor;

use App\Enums\TwoFactor\TwoFactorMethod;

/**
 * Non-secret metadata returned when preparing a second-factor challenge.
 */
final readonly class TwoFactorChallengeMetadata
{
    public function __construct(
        public TwoFactorMethod $method,
        public ?string $maskedEmail = null,
        public ?string $expiresAt = null,
        public ?string $resendAvailableAt = null,
    ) {}
}
