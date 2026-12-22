<?php

declare(strict_types=1);

namespace App\Enums\TwoFactor;

/**
 * Lifecycle status of a user's two-factor authentication method binding.
 */
enum TwoFactorMethodStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
}
