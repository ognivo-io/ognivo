<?php

declare(strict_types=1);

namespace App\Support\Vps;

use App\Enums\Vm\InstanceType;

/**
 * Single source of truth for VPS resource bounds and supported instance types.
 */
final class ResourceBounds
{
    public const int CPU_MIN = 1;

    public const int CPU_MAX = 64;

    public const int RAM_MB_MIN = 512;

    public const int RAM_MB_MAX = 131072;

    public const int DISK_GB_MIN = 5;

    public const int DISK_GB_MAX = 2000;

    public const int VOLUME_SIZE_GB_MIN = 1;

    public const int VOLUME_SIZE_GB_MAX = 10000;

    public const int NET_MBPS_MIN = 1;

    public const int NET_MBPS_MAX = 100000;

    public const int AUTO_SNAPSHOT_RETENTION_MIN = 1;

    public const int AUTO_SNAPSHOT_RETENTION_MAX = 14;

    public const int BYTES_PER_MIB = 1024 * 1024;

    public const int BYTES_PER_GIB = 1024 * 1024 * 1024;

    /**
     * Supported Incus/LXD instance types.
     *
     * @var list<string>
     */
    public const array INSTANCE_TYPES = [
        InstanceType::VirtualMachine->value,
        InstanceType::Container->value,
    ];
}
