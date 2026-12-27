<?php

declare(strict_types=1);

namespace App\Enums\Vm;

/**
 * Reason backing an administrative or account-propagated virtual machine policy lock.
 */
enum VmSuspensionReason: string
{
    case Unpaid = 'unpaid';
    case Abuse = 'abuse';
    case Security = 'security';
    case Manual = 'manual';
    case AccountSuspended = 'account_suspended';

    /**
     * Values that callers (admin and external APIs) may assign directly when locking a VM.
     *
     * @return list<string>
     */
    public static function assignableValues(): array
    {
        return [
            self::Unpaid->value,
            self::Abuse->value,
            self::Security->value,
            self::Manual->value,
        ];
    }
}
