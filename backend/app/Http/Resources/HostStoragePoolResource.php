<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Storage\StorageDriver;
use App\Models\HostStoragePool;
use App\Services\Storage\PoolCapacityGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Admin-only API resource representing a discovered HostStoragePool and its derived accounting state.
 *
 * @property-read HostStoragePool $resource
 *
 * @mixin HostStoragePool
 */
final class HostStoragePoolResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $pool = $this->resource;
        $guard = app(PoolCapacityGuard::class);
        $metrics = $guard->getScopeMetrics($pool);

        $driverConfig = is_array($pool->driver_config) ? $pool->driver_config : [];
        $zfsRefquotaEnabled = ($driverConfig['volume.zfs.use_refquota'] ?? null) === 'true';
        $zfsRefquotaAdvisory = $pool->driver === StorageDriver::Zfs && ! $zfsRefquotaEnabled;

        return [
            'id' => $pool->id,
            'host_id' => $pool->host_id,
            'name' => $pool->name,
            'driver' => $pool->driver->value,
            'status' => $pool->status->value,
            'usage' => $pool->usage->value,
            'allowed_instance_types' => $pool->allowed_instance_types->value,
            'is_default' => (bool) $pool->is_default,
            'is_active' => (bool) $pool->is_active,
            'needs_review' => (bool) $pool->needs_review,
            'allow_snapshots' => (bool) $pool->allow_snapshots,
            'supports_root' => $pool->supportsRoot(),
            'allow_instances' => $pool->allowsInstances(),
            'allow_custom_volumes' => $pool->allowsVolumes(),
            'supported_volume_types' => $pool->supportedVolumeTypes(),
            'total_gb' => $pool->total_gb,
            'used_gb' => $pool->used_gb,
            'manual_total_gb' => $pool->manual_total_gb,
            'disk_reserve_gb' => $pool->disk_reserve_gb,
            'effective_reserve_gb' => $guard->getReserveGb($pool),
            'disk_overcommit' => (float) $pool->disk_overcommit,
            'max_physical_usage_percent' => $pool->max_physical_usage_percent,
            'max_volume_size_gb' => $pool->max_volume_size_gb,
            'committed_gb' => $metrics['committed_gb'],
            'free_gb' => $metrics['free_gb'],
            'max_allocatable_gb' => $metrics['max_allocatable_gb'],
            'physical_limit_gb' => $metrics['physical_limit_gb'],
            'cutoff_tripped' => $metrics['cutoff_tripped'],
            'zfs_refquota_advisory' => $zfsRefquotaAdvisory,
            'synced_at' => $pool->synced_at?->toISOString(),
            'created_at' => $pool->created_at?->toISOString(),
            'updated_at' => $pool->updated_at?->toISOString(),
        ];
    }
}
