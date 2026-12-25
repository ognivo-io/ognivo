<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StoragePoolUsage;
use App\Enums\Storage\VolumeContentType;
use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\States\Host\Ok as HostOk;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic root-disk storage pool placement selector (no storage_class in Phase 1).
 *
 * Ranks eligible root pools:
 * 1. is_default === true first
 * 2. Highest relative free space ratio on the pool's accounting scope S(p)
 * 3. Lowest pool id (deterministic tie-break)
 */
final class StoragePoolPlacementSelector
{
    public function __construct(
        private readonly PoolCapacityGuard $capacityGuard = new PoolCapacityGuard,
    ) {}

    /**
     * Select the highest-ranked eligible root pool on the given host, or null if none fits.
     */
    public function selectForHost(
        Host $host,
        InstanceType $instanceType,
        int $diskGb,
        bool $lock = false,
    ): ?HostStoragePool {
        $candidates = $this->eligibleRootPools($host, $instanceType, $diskGb, $lock);
        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['pool']->is_default !== $b['pool']->is_default) {
                return $a['pool']->is_default ? -1 : 1;
            }

            if (abs($a['relative_free'] - $b['relative_free']) > 0.000001) {
                return $b['relative_free'] <=> $a['relative_free'];
            }

            return $a['pool']->id <=> $b['pool']->id;
        });

        return $candidates[0]['pool'];
    }

    /**
     * Validate an explicitly requested storage pool on a host (admin custom deploy).
     *
     * @throws ValidationException
     */
    public function validateExplicitPool(
        Host $host,
        int $poolId,
        InstanceType $instanceType,
        int $diskGb,
        bool $lock = false,
    ): HostStoragePool {
        $query = HostStoragePool::query()
            ->where('id', $poolId)
            ->where('host_id', $host->id);

        if ($lock) {
            $query->lockForUpdate();
        }

        $pool = $query->first();
        if (! $pool instanceof HostStoragePool) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool does not belong to the chosen compute node.'],
            ]);
        }

        $this->assertPoolEligibleForRoot($pool, $instanceType, $diskGb, $lock);

        return $pool;
    }

    /**
     * @throws ValidationException
     */
    public function assertPoolEligibleForRoot(
        HostStoragePool $pool,
        InstanceType $instanceType,
        int $diskGb,
        bool $lock = false,
    ): void {
        if (! $pool->is_active || ! $pool->status->isHealthy()) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool is inactive or unavailable.'],
            ]);
        }

        if (! $pool->allowsInstances()) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool does not permit instance root disks.'],
            ]);
        }

        if (! $pool->allowed_instance_types->matches($instanceType)) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool does not allow this instance type.'],
            ]);
        }

        $metrics = $this->capacityGuard->getScopeMetrics($pool, $lock);
        if ($metrics['cutoff_tripped']) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool has reached its physical usage cutoff.'],
            ]);
        }

        if ($diskGb > $metrics['physical_limit_gb'] || $metrics['max_allocatable_gb'] < $metrics['committed_gb'] + $diskGb) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool does not have enough available capacity.'],
            ]);
        }
    }

    /**
     * @return list<array{pool: HostStoragePool, relative_free: float}>
     */
    public function eligibleRootPools(
        Host $host,
        InstanceType $instanceType,
        int $diskGb,
        bool $lock = false,
    ): array {
        $pools = $host->relationLoaded('storagePools') && ! $lock
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $eligible = [];

        foreach ($pools as $pool) {
            if (! $pool->is_active || ! $pool->status->isHealthy()) {
                continue;
            }

            if (! $pool->allowsInstances()) {
                continue;
            }

            if (! $pool->allowed_instance_types->matches($instanceType)) {
                continue;
            }

            $metrics = $this->capacityGuard->getScopeMetrics($pool, $lock);
            if ($metrics['cutoff_tripped']) {
                continue;
            }

            if ($diskGb > $metrics['physical_limit_gb'] || $metrics['max_allocatable_gb'] < $metrics['committed_gb'] + $diskGb) {
                continue;
            }

            $eligible[] = [
                'pool' => $pool,
                'relative_free' => $metrics['relative_free'],
            ];
        }

        return $eligible;
    }

    /**
     * Select the highest-ranked eligible pool for a new custom storage volume (D7).
     *
     * Ranking order:
     * 1. Dedicated StoragePoolUsage::Volumes pools ahead of InstancesAndVolumes
     * 2. Highest relative free space ratio
     * 3. Lowest pool id (deterministic tie-break)
     */
    public function selectForVolume(
        Host $host,
        VolumeContentType $contentType,
        int $sizeGb,
        bool $lock = false,
    ): ?HostStoragePool {
        if (! $host->is_active || ! ($host->status instanceof HostOk)) {
            return null;
        }

        $pools = $host->relationLoaded('storagePools') && ! $lock
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $candidates = [];

        foreach ($pools as $pool) {
            if (! $this->isPoolEligibleForVolume($pool, $contentType, $sizeGb, $lock)) {
                continue;
            }

            $metrics = $this->capacityGuard->getScopeMetrics($pool, $lock);
            $candidates[] = [
                'pool' => $pool,
                'dedicated' => $pool->usage === StoragePoolUsage::Volumes,
                'relative_free' => $metrics['relative_free'],
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['dedicated'] !== $b['dedicated']) {
                return $a['dedicated'] ? -1 : 1;
            }

            if (abs($a['relative_free'] - $b['relative_free']) > 0.000001) {
                return $b['relative_free'] <=> $a['relative_free'];
            }

            return $a['pool']->id <=> $b['pool']->id;
        });

        return $candidates[0]['pool'];
    }

    private function isPoolEligibleForVolume(
        HostStoragePool $pool,
        VolumeContentType $contentType,
        int $sizeGb,
        bool $lock,
    ): bool {
        if (! $pool->is_active || ! $pool->status->isHealthy() || ! $pool->allowsVolumes()) {
            return false;
        }

        if (! in_array($contentType->value, $pool->driver->supportedVolumeTypes(), true)) {
            return false;
        }

        if ($pool->max_volume_size_gb !== null && $sizeGb > $pool->max_volume_size_gb) {
            return false;
        }

        $metrics = $this->capacityGuard->getScopeMetrics($pool, $lock);
        if ($metrics['cutoff_tripped']) {
            return false;
        }

        return $sizeGb <= $metrics['physical_limit_gb']
            && $metrics['max_allocatable_gb'] >= $metrics['committed_gb'] + $sizeGb;
    }
}
