<?php

declare(strict_types=1);

namespace App\Enums\User;

/**
 * Reason metadata describing why a user account was placed in a non-active state.
 */
enum UserStatusReason: string
{
    case Unpaid = 'unpaid';
    case Abuse = 'abuse';
    case Security = 'security';
    case Manual = 'manual';

    /**
     * Determine whether accounts restricted with this reason cannot be reactivated by external integrations.
     */
    public function isRestrictedFromExternalReactivation(): bool
    {
        return $this === self::Abuse || $this === self::Security;
    }
}
