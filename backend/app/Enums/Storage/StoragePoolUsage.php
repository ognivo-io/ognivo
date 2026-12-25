<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Admin-configured usage role determining what new resources may be placed on a storage pool.
 */
enum StoragePoolUsage: string
{
    case Instances = 'instances';
    case Volumes = 'volumes';
    case InstancesAndVolumes = 'instances_and_volumes';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether new instance root disks may be placed on a pool with this role.
     */
    public function allowsInstances(): bool
    {
        return match ($this) {
            self::Instances,
            self::InstancesAndVolumes => true,
            self::Volumes => false,
        };
    }

    /**
     * Whether new custom storage volumes may be placed on a pool with this role.
     */
    public function allowsVolumes(): bool
    {
        return match ($this) {
            self::Volumes,
            self::InstancesAndVolumes => true,
            self::Instances => false,
        };
    }
}
