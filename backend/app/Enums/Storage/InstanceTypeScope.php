<?php

declare(strict_types=1);

namespace App\Enums\Storage;

use App\Enums\Vm\InstanceType;

/**
 * Instance type filter restricting which workloads may place root disks on a storage pool.
 */
enum InstanceTypeScope: string
{
    case Both = 'both';
    case VirtualMachine = 'virtual-machine';
    case Container = 'container';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether this scope permits the given instance type.
     */
    public function matches(InstanceType $type): bool
    {
        return match ($this) {
            self::Both => true,
            self::VirtualMachine => $type === InstanceType::VirtualMachine,
            self::Container => $type === InstanceType::Container,
        };
    }
}
