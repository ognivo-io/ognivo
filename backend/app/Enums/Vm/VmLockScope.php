<?php

declare(strict_types=1);

namespace App\Enums\Vm;

/**
 * Independent source scope for a virtual machine policy lock slot.
 */
enum VmLockScope: string
{
    case Admin = 'admin';
    case External = 'external';
    case Account = 'account';

    /**
     * Precedence order when selecting the primary summary lock (lower = higher precedence).
     */
    public function priority(): int
    {
        return match ($this) {
            self::Admin => 0,
            self::Account => 1,
            self::External => 2,
        };
    }

    /**
     * Allowed `scope` values for administrative unsuspend overrides (account locks are lifted via user reactivation).
     *
     * @return list<string>
     */
    public static function adminRemovableValues(): array
    {
        return [
            self::Admin->value,
            self::External->value,
            'all',
        ];
    }
}
