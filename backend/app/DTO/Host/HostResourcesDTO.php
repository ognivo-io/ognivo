<?php

declare(strict_types=1);

namespace App\DTO\Host;

use App\ValueObjects\Hypervisor\DiscoveredStoragePool;

/**
 * Data Transfer Object representing compute resources, server version, and discovered
 * storage pools retrieved from a hypervisor host.
 */
final readonly class HostResourcesDTO
{
    /**
     * @param  list<DiscoveredStoragePool>  $pools
     */
    public function __construct(
        public int $cpuCores,
        public int $ramMb,
        public ?string $serverVersion = null,
        public array $pools = [],
    ) {}

    /**
     * @return array{cpu_cores: int, ram_mb: int, server_version: string|null, pools_count: int}
     */
    public function toArray(): array
    {
        return [
            'cpu_cores' => $this->cpuCores,
            'ram_mb' => $this->ramMb,
            'server_version' => $this->serverVersion,
            'pools_count' => count($this->pools),
        ];
    }
}
