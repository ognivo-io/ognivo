<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\VolumeContentType;
use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\VirtualMachine;
use App\Services\Vps\ResourceReservationService;
use App\States\Host\Ok as HostOk;
use App\States\StorageVolume\Failed as VolumeFailed;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Computes per-pool disk capacity, committed usage, overcommit headroom, and hard physical fill cutoffs.
 */
final class PoolCapacityGuard
{
    public function __construct(
        private readonly ResourceReservationService $reservationService = new ResourceReservationService,
    ) {}

    /**
     * Effective physical total in GiB taking any admin manual_total_gb cap into account.
     */
    public function getEffectiveTotalGb(HostStoragePool $pool): int
    {
        if ($pool->manual_total_gb !== null) {
            return max(0, min($pool->total_gb, $pool->manual_total_gb));
        }

        return max(0, $pool->total_gb);
    }

    /**
     * Effective reserve in GiB (per-pool override or global config fallback).
     */
    public function getReserveGb(HostStoragePool $pool): int
    {
        if ($pool->disk_reserve_gb !== null) {
            return max(0, $pool->disk_reserve_gb);
        }

        return max(0, Cast::int(config('provisioning.host_disk_reserve_gb', 0), 0));
    }

    /**
     * Compute full per-pool accounting metrics.
     *
     * @return array{physical_total_gb: int, effective_total_gb: int, physical_used_gb: int, reserve_gb: int, overcommit: float, cutoff_percent: int, committed_gb: int, max_allocatable_gb: int, physical_limit_gb: int, cutoff_tripped: bool, free_gb: int, relative_free: float}
     */
    public function getScopeMetrics(
        HostStoragePool $pool,
        bool $lock = false,
        ?int $excludeChangeId = null,
    ): array {
        $targetPool = $lock
            ? (HostStoragePool::query()->where('id', $pool->id)->lockForUpdate()->first() ?? $pool)
            : $pool;

        $physicalTotal = max(0, $targetPool->total_gb);
        $effectiveTotal = $this->getEffectiveTotalGb($targetPool);
        $physicalUsed = max(0, $targetPool->used_gb);
        $reserve = $this->getReserveGb($targetPool);
        $overcommit = $targetPool->disk_overcommit > 0.0 ? $targetPool->disk_overcommit : 1.0;
        $cutoff = max(1, min(99, $targetPool->max_physical_usage_percent));

        $committed = $this->getCommittedDiskForPoolIds([$targetPool->id], $lock, $excludeChangeId);
        $maxAllocatable = max(0, (int) floor((float) $effectiveTotal * $overcommit) - $reserve);
        $physicalLimit = max(0, $effectiveTotal - $reserve);

        $cutoffTripped = $physicalTotal <= 0
            || (((float) $physicalUsed / (float) $physicalTotal) * 100.0) >= (float) $cutoff;

        $freeGb = $cutoffTripped
            ? 0
            : max(0, $maxAllocatable - $committed);

        $relativeFree = (! $cutoffTripped && $maxAllocatable > 0)
            ? ((float) $freeGb / (float) $maxAllocatable)
            : 0.0;

        return [
            'physical_total_gb' => $physicalTotal,
            'effective_total_gb' => $effectiveTotal,
            'physical_used_gb' => $physicalUsed,
            'reserve_gb' => $reserve,
            'overcommit' => $overcommit,
            'cutoff_percent' => $cutoff,
            'committed_gb' => $committed,
            'max_allocatable_gb' => $maxAllocatable,
            'physical_limit_gb' => $physicalLimit,
            'cutoff_tripped' => $cutoffTripped,
            'free_gb' => $freeGb,
            'relative_free' => $relativeFree,
        ];
    }

    /**
     * Determine whether the pool (and its accounting scope) can fit a requested disk allocation.
     */
    public function canFit(
        HostStoragePool $pool,
        int $requestedGb,
        bool $lock = false,
        ?int $excludeChangeId = null,
        int $alreadyCommittedGb = 0,
    ): bool {
        if ($requestedGb <= 0) {
            return true;
        }

        $metrics = $this->getScopeMetrics($pool, $lock, $excludeChangeId);

        if ($metrics['cutoff_tripped']) {
            return false;
        }

        if ($requestedGb > $metrics['physical_limit_gb']) {
            return false;
        }

        $projectedCommitted = $metrics['committed_gb'] - $alreadyCommittedGb + $requestedGb;

        return $projectedCommitted <= $metrics['max_allocatable_gb'];
    }

    /**
     * Return true if the pool's physical fill cutoff is currently tripped (or capacity is unknown).
     */
    public function isCutoffTripped(HostStoragePool $pool, bool $lock = false): bool
    {
        return $this->getScopeMetrics($pool, $lock)['cutoff_tripped'];
    }

    /**
     * Sum per-pool disk capacity across all pools on a host for overview display.
     *
     * @return array{total_gb: int, used_gb: int, committed_gb: int, max_allocatable_gb: int, free_gb: int}
     */
    public function getHostDiskAggregate(Host $host): array
    {
        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $totalGb = 0;
        $usedGb = 0;
        $committedGb = 0;
        $maxAllocatableGb = 0;
        $freeGb = 0;

        foreach ($pools as $pool) {
            $metrics = $this->getScopeMetrics($pool);
            $totalGb += $metrics['effective_total_gb'];
            $usedGb += $metrics['physical_used_gb'];
            $committedGb += $metrics['committed_gb'];
            $maxAllocatableGb += $metrics['max_allocatable_gb'];
            $freeGb += $metrics['free_gb'];
        }

        return [
            'total_gb' => $totalGb,
            'used_gb' => $usedGb,
            'committed_gb' => $committedGb,
            'max_allocatable_gb' => $maxAllocatableGb,
            'free_gb' => $freeGb,
        ];
    }

    /**
     * Return the maximum single-instance disk size (GiB) across active, healthy, root-eligible pools.
     * Always uses MAX across pools, never SUM.
     */
    public function getMaxSingleInstanceDiskGb(Host $host, ?InstanceType $instanceType = null): int
    {
        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $maxDisk = 0;

        foreach ($pools as $pool) {
            if (! $this->isRootCandidate($pool, $instanceType)) {
                continue;
            }

            $metrics = $this->getScopeMetrics($pool);
            if ($metrics['cutoff_tripped']) {
                continue;
            }

            $poolMax = min($metrics['physical_limit_gb'], $metrics['free_gb']);
            if ($poolMax > $maxDisk) {
                $maxDisk = $poolMax;
            }
        }

        return $maxDisk;
    }

    /**
     * Return the maximum physical single-instance disk limit across active, healthy, root-eligible pools.
     */
    public function getSingleInstancePhysicalDiskLimitGb(Host $host, ?InstanceType $instanceType = null): int
    {
        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $maxLimit = 0;

        foreach ($pools as $pool) {
            if (! $this->isRootCandidate($pool, $instanceType)) {
                continue;
            }

            $limit = max(0, $this->getEffectiveTotalGb($pool) - $this->getReserveGb($pool));
            if ($limit > $maxLimit) {
                $maxLimit = $limit;
            }
        }

        return $maxLimit;
    }

    /**
     * Check whether the host has at least one active, healthy, root-eligible pool with known capacity (> 0 GiB).
     */
    public function hasActiveRootPoolWithCapacity(Host $host): bool
    {
        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        foreach ($pools as $pool) {
            if (! $this->isRootCandidate($pool)) {
                continue;
            }

            if ($this->getEffectiveTotalGb($pool) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $poolIds
     */
    public function getCommittedDiskForPoolIds(array $poolIds, bool $lock = false, ?int $excludeChangeId = null): int
    {
        if ($poolIds === []) {
            return 0;
        }

        $query = DB::table('virtual_machines')
            ->whereIn('host_storage_pool_id', $poolIds);
        VirtualMachine::applyConsumingResourcesConstraint($query);

        if ($lock) {
            $query->lockForUpdate();
        }

        $vmDisk = Cast::int($query->sum('disk_gb'));
        $reservations = $this->reservationService->getPoolReservations($poolIds, $excludeChangeId, $lock);

        $volumeQuery = DB::table('storage_volumes')
            ->whereIn('host_storage_pool_id', $poolIds)
            ->where(static function (Builder $inner): void {
                $inner->where('status', '!=', VolumeFailed::$name)
                    ->orWhere('resources_held', true);
            });

        if ($lock) {
            $volumeQuery->lockForUpdate();
        }

        $volumeDisk = Cast::int($volumeQuery->sum('size_gb'));

        return $vmDisk + $reservations['disk'] + $volumeDisk;
    }

    /**
     * Maximum single custom volume size (GiB) that can be provisioned on this host for the content type.
     */
    public function getMaxSingleVolumeGb(Host $host, VolumeContentType $contentType): int
    {
        if (! $host->is_active || ! ($host->status instanceof HostOk)) {
            return 0;
        }

        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        $maxSize = 0;

        foreach ($pools as $pool) {
            if (! $pool->is_active || ! $pool->status->isHealthy() || ! $pool->allowsVolumes()) {
                continue;
            }

            if (! in_array($contentType->value, $pool->driver->supportedVolumeTypes(), true)) {
                continue;
            }

            $metrics = $this->getScopeMetrics($pool);
            if ($metrics['cutoff_tripped']) {
                continue;
            }

            $poolBound = $pool->max_volume_size_gb ?? ResourceBounds::VOLUME_SIZE_GB_MAX;
            $candidate = min(
                ResourceBounds::VOLUME_SIZE_GB_MAX,
                $poolBound,
                $metrics['physical_limit_gb'],
                $metrics['free_gb'],
            );

            if ($candidate > $maxSize) {
                $maxSize = $candidate;
            }
        }

        return max(0, $maxSize);
    }

    /**
     * Whether the host has at least one active, healthy, volume-capable storage pool.
     */
    public function hasEligibleVolumePool(Host $host): bool
    {
        if (! $host->is_active || ! ($host->status instanceof HostOk)) {
            return false;
        }

        $pools = $host->relationLoaded('storagePools')
            ? $host->storagePools
            : $host->storagePools()->orderBy('id')->get();

        foreach ($pools as $pool) {
            if ($pool->is_active && $pool->status->isHealthy() && $pool->allowsVolumes()) {
                return true;
            }
        }

        return false;
    }

    private function isRootCandidate(HostStoragePool $pool, ?InstanceType $instanceType = null): bool
    {
        if (! $pool->is_active || ! $pool->status->isHealthy()) {
            return false;
        }

        if (! $pool->allowsInstances()) {
            return false;
        }

        if ($instanceType !== null && ! $pool->allowed_instance_types->matches($instanceType)) {
            return false;
        }

        return true;
    }
}
