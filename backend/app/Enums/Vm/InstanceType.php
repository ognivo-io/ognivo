<?php

declare(strict_types=1);

namespace App\Enums\Vm;

/**
 * Virtualization workload type for Incus/LXD instances, plan versions, and image profiles.
 */
enum InstanceType: string
{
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
     * Resolve an instance type from a backed enum or string, normalizing the legacy `'vm'` alias.
     */
    public static function tryFromNormalized(self|string|null $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value === null) {
            return null;
        }

        if ($value === 'vm') {
            return self::VirtualMachine;
        }

        return self::tryFrom($value);
    }

    public function isContainer(): bool
    {
        return $this === self::Container;
    }

    public function isVirtualMachine(): bool
    {
        return $this === self::VirtualMachine;
    }
}
