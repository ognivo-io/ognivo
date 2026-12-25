<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;

/**
 * Discovered storage pool metadata returned from an Incus/LXD node.
 */
final readonly class DiscoveredStoragePool
{
    /**
     * @param  array<string, string>  $driverConfig  Allowlisted non-secret config entries only.
     */
    public function __construct(
        public string $name,
        public StorageDriver $driver,
        public StoragePoolStatus $status,
        public array $driverConfig = [],
        public int $totalGb = 0,
        public int $usedGb = 0,
    ) {}
}
