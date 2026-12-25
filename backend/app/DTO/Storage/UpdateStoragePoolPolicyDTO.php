<?php

declare(strict_types=1);

namespace App\DTO\Storage;

use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StoragePoolUsage;
use App\Support\Cast;
use App\Support\Unchanged;

/**
 * Immutable PATCH DTO for updating a host storage pool's administrative policy.
 */
final readonly class UpdateStoragePoolPolicyDTO
{
    public function __construct(
        public StoragePoolUsage|Unchanged $usage = Unchanged::Value,
        public InstanceTypeScope|Unchanged $allowedInstanceTypes = Unchanged::Value,
        public bool|Unchanged $isActive = Unchanged::Value,
        public bool|Unchanged $allowSnapshots = Unchanged::Value,
        public int|null|Unchanged $manualTotalGb = Unchanged::Value,
        public int|null|Unchanged $diskReserveGb = Unchanged::Value,
        public float|Unchanged $diskOvercommit = Unchanged::Value,
        public int|Unchanged $maxPhysicalUsagePercent = Unchanged::Value,
        public int|null|Unchanged $maxVolumeSizeGb = Unchanged::Value,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $usage = Unchanged::Value;
        if (array_key_exists('usage', $data) && is_string($data['usage'])) {
            $parsed = StoragePoolUsage::tryFrom($data['usage']);
            if ($parsed !== null) {
                $usage = $parsed;
            }
        }

        $allowedTypes = Unchanged::Value;
        if (array_key_exists('allowed_instance_types', $data) && is_string($data['allowed_instance_types'])) {
            $parsedType = InstanceTypeScope::tryFrom($data['allowed_instance_types']);
            if ($parsedType !== null) {
                $allowedTypes = $parsedType;
            }
        }

        return new self(
            usage: $usage,
            allowedInstanceTypes: $allowedTypes,
            isActive: array_key_exists('is_active', $data) ? Cast::bool($data['is_active']) : Unchanged::Value,
            allowSnapshots: array_key_exists('allow_snapshots', $data) ? Cast::bool($data['allow_snapshots']) : Unchanged::Value,
            manualTotalGb: array_key_exists('manual_total_gb', $data) ? Cast::intOrNull($data['manual_total_gb']) : Unchanged::Value,
            diskReserveGb: array_key_exists('disk_reserve_gb', $data) ? Cast::intOrNull($data['disk_reserve_gb']) : Unchanged::Value,
            diskOvercommit: array_key_exists('disk_overcommit', $data) ? Cast::float($data['disk_overcommit'], 1.0) : Unchanged::Value,
            maxPhysicalUsagePercent: array_key_exists('max_physical_usage_percent', $data) ? Cast::int($data['max_physical_usage_percent'], 85) : Unchanged::Value,
            maxVolumeSizeGb: array_key_exists('max_volume_size_gb', $data) ? Cast::intOrNull($data['max_volume_size_gb']) : Unchanged::Value,
        );
    }
}
