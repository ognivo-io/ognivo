<?php

declare(strict_types=1);

namespace App\Enums\TwoFactor;

/**
 * Supported two-factor authentication methods.
 */
enum TwoFactorMethod: string
{
    case Totp = 'totp';
    case Email = 'email';

    public function isRecommended(): bool
    {
        return $this === self::Totp;
    }

    public function requiresSmtp(): bool
    {
        return $this === self::Email;
    }

    public function labelKey(): string
    {
        return match ($this) {
            self::Totp => 'messages.two_factor.method_totp',
            self::Email => 'messages.two_factor.method_email',
        };
    }
}
