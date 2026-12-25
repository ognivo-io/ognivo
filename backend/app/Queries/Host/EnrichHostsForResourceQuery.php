<?php

declare(strict_types=1);

namespace App\Queries\Host;

use App\Models\DriftReport;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\IpPool;
use App\Models\VirtualMachine;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use App\Services\HostCapacityGuard;
use App\Services\Storage\PoolCapacityGuard;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only query precomputing committed usage and available IP families on Host models to avoid N+1 queries.
 */
final readonly class EnrichHostsForResourceQuery
{
    public function __construct(
        private HostCapacityGuard $capacityGuard,
        private GetPoolUtilizationQuery $poolUtilizationQuery,
    ) {}

    /**
     * @param  iterable<int, Host>  $hosts
     */
    public function handle(iterable $hosts): void
    {
        [$hostList, $hostIds] = $this->extractHostsAndIds($hosts);
        if ($hostIds === []) {
            return;
        }

        $this->attachCommittedUsage($hostList, $hostIds);
        $this->attachIpFamiliesAvailable($hostList, $hostIds);
        $this->attachUnresolvedDriftsCount($hostList, $hostIds);
        $this->attachStoragePoolAggregates($hostList, $hostIds);
    }

    /**
     * Precompute storage pool relations, counts, deduplicated disk aggregate, and max single-instance disk
     * using batch queries so HostNodeResource and TenantHostResource trigger zero per-host SUM queries.
     *
     * @param  list<Host>  $hostList
     * @param  list<int>  $hostIds
     */
    private function attachStoragePoolAggregates(array $hostList, array $hostIds): void
    {
        $allPools = HostStoragePool::query()
            ->whereIn('host_id', $hostIds)
            ->orderBy('id')
            ->get();

        /** @var array<int, list<HostStoragePool>> $poolsByHost */
        $poolsByHost = [];
        /** @var list<int> $allPoolIds */
        $allPoolIds = [];

        foreach ($allPools as $pool) {
            $poolsByHost[$pool->host_id][] = $pool;
            $allPoolIds[] = $pool->id;
        }

        $committedByPool = $this->loadCommittedDiskByPool($allPoolIds);
        $poolGuard = app(PoolCapacityGuard::class);

        foreach ($hostList as $host) {
            $hostPools = $poolsByHost[Cast::int($host->id)] ?? [];
            $this->attachDiskStatsToHost($host, $hostPools, $committedByPool, $poolGuard);
        }
    }

    /**
     * @param  list<int>  $allPoolIds
     * @return array<int, int>
     */
    private function loadCommittedDiskByPool(array $allPoolIds): array
    {
        if ($allPoolIds === []) {
            return [];
        }

        $vmDiskQuery = DB::table('virtual_machines')
            ->whereIn('host_storage_pool_id', $allPoolIds);
        VirtualMachine::applyConsumingResourcesConstraint($vmDiskQuery);
        $rows = $vmDiskQuery
            ->groupBy('host_storage_pool_id')
            ->selectRaw('host_storage_pool_id, COALESCE(SUM(disk_gb), 0) as disk')
            ->get();

        /** @var array<int, int> $committedByPool */
        $committedByPool = [];
        foreach ($rows as $row) {
            /** @var object{host_storage_pool_id: int|string, disk: int|float|string|null} $row */
            $committedByPool[Cast::int($row->host_storage_pool_id)] = Cast::int($row->disk);
        }

        return $committedByPool;
    }

    /**
     * @param  list<HostStoragePool>  $hostPools
     * @param  array<int, int>  $committedByPool
     */
    private function attachDiskStatsToHost(
        Host $host,
        array $hostPools,
        array $committedByPool,
        PoolCapacityGuard $poolGuard,
    ): void {
        $host->setRelation('storagePools', new EloquentCollection($hostPools));

        $pendingCount = 0;
        $totals = ['total_gb' => 0, 'used_gb' => 0, 'committed_gb' => 0, 'max_allocatable_gb' => 0, 'free_gb' => 0];
        $maxSingleDisk = 0;
        $maxPhysicalDisk = 0;
        $hasActiveRoot = false;

        foreach ($hostPools as $pool) {
            $pendingCount += $pool->needs_review ? 1 : 0;
            $poolStats = $this->evaluatePoolStats($pool, $committedByPool[$pool->id] ?? 0, $poolGuard);
            $totals['total_gb'] += $poolStats['total_gb'];
            $totals['used_gb'] += $poolStats['used_gb'];
            $totals['committed_gb'] += $poolStats['committed_gb'];
            $totals['max_allocatable_gb'] += $poolStats['max_allocatable_gb'];
            $totals['free_gb'] += $poolStats['free_gb'];
            $maxSingleDisk = max($maxSingleDisk, $poolStats['max_single_disk_gb']);
            $maxPhysicalDisk = max($maxPhysicalDisk, $poolStats['max_physical_disk_gb']);
            $hasActiveRoot = $hasActiveRoot || $poolStats['has_active_root'];
        }

        $host->setAttribute('precomputed_storage_pools_count', count($hostPools));
        $host->setAttribute('precomputed_pending_storage_pools_count', $pendingCount);
        $host->setAttribute('precomputed_disk_aggregate', $totals);
        $host->setAttribute('precomputed_max_single_disk_gb', $maxSingleDisk);
        $host->setAttribute('precomputed_physical_disk_limit_gb', $maxPhysicalDisk);
        $host->setAttribute('precomputed_has_active_root_pool', $hasActiveRoot);
    }

    /**
     * @return array{total_gb: int, used_gb: int, committed_gb: int, max_allocatable_gb: int, free_gb: int, max_single_disk_gb: int, max_physical_disk_gb: int, has_active_root: bool}
     */
    private function evaluatePoolStats(
        HostStoragePool $pool,
        int $committed,
        PoolCapacityGuard $poolGuard,
    ): array {
        $pTotal = max(0, $pool->total_gb);
        $eTotal = $poolGuard->getEffectiveTotalGb($pool);
        $physicalUsed = max(0, $pool->used_gb);
        $reserve = $poolGuard->getReserveGb($pool);
        $overcommit = $pool->disk_overcommit > 0.0 ? $pool->disk_overcommit : 1.0;
        $cutoff = max(1, min(99, $pool->max_physical_usage_percent));

        $maxAlloc = max(0, (int) floor((float) $eTotal * $overcommit) - $reserve);
        $cutoffTripped = $pTotal <= 0 || (((float) $physicalUsed / (float) $pTotal) * 100.0) >= (float) $cutoff;
        $freeGb = $cutoffTripped ? 0 : max(0, $maxAlloc - $committed);

        $isEligibleRoot = $pool->is_active && $pool->status->isHealthy() && $pool->allowsInstances();
        $physLimit = $isEligibleRoot ? max(0, $eTotal - $reserve) : 0;
        $maxSingleDisk = ($isEligibleRoot && ! $cutoffTripped) ? min($physLimit, $freeGb) : 0;

        return [
            'total_gb' => $eTotal,
            'used_gb' => $physicalUsed,
            'committed_gb' => $committed,
            'max_allocatable_gb' => $maxAlloc,
            'free_gb' => $freeGb,
            'max_single_disk_gb' => $maxSingleDisk,
            'max_physical_disk_gb' => $physLimit,
            'has_active_root' => $isEligibleRoot && $eTotal > 0,
        ];
    }

    /**
     * @param  list<Host>  $hostList
     * @param  list<int>  $hostIds
     */
    private function attachUnresolvedDriftsCount(array $hostList, array $hostIds): void
    {
        /** @var array<int, int|string> $counts */
        $counts = DriftReport::query()
            ->whereIn('host_id', $hostIds)
            ->whereNull('resolved_at')
            ->groupBy('host_id')
            ->selectRaw('host_id, COUNT(*) as cnt')
            ->toBase()
            ->pluck('cnt', 'host_id')
            ->all();

        foreach ($hostList as $host) {
            $hostId = Cast::int($host->id);
            $host->setAttribute('precomputed_unresolved_drifts_count', Cast::int($counts[$hostId] ?? 0));
        }
    }

    /**
     * @param  iterable<int, Host>  $hosts
     * @return array{0: list<Host>, 1: list<int>}
     */
    private function extractHostsAndIds(iterable $hosts): array
    {
        $hostList = [];
        $hostIds = [];

        foreach ($hosts as $host) {
            $hostList[] = $host;
            $id = Cast::int($host->id);
            if ($id > 0) {
                $hostIds[] = $id;
            }
        }

        return [$hostList, array_values(array_unique($hostIds))];
    }

    /**
     * @param  list<Host>  $hostList
     * @param  list<int>  $hostIds
     */
    private function attachCommittedUsage(array $hostList, array $hostIds): void
    {
        $usages = $this->capacityGuard->getCommittedUsageForHostIds($hostIds);

        foreach ($hostList as $host) {
            $host->setAttribute(
                'precomputed_committed_usage',
                $usages[$host->id] ?? ['cpu' => 0, 'ram' => 0, 'disk' => 0],
            );
        }
    }

    /**
     * @param  list<Host>  $hostList
     * @param  list<int>  $hostIds
     */
    private function attachIpFamiliesAvailable(array $hostList, array $hostIds): void
    {
        $activePools = IpPool::whereIn('host_id', $hostIds)
            ->where('active', true)
            ->whereIn('ip_version', [4, 6])
            ->orderBy('id', 'asc')
            ->get();

        if ($activePools->isNotEmpty()) {
            $this->poolUtilizationQuery->attachToPools($activePools);
        }

        /** @var array<int, list<IpPool>> $freeV4ByHost */
        $freeV4ByHost = [];
        /** @var array<int, list<IpPool>> $freeV6ByHost */
        $freeV6ByHost = [];

        foreach ($activePools as $pool) {
            $this->bucketFreePool($pool, $freeV4ByHost, $freeV6ByHost);
        }

        foreach ($hostList as $host) {
            $hostId = Cast::int($host->id);
            $families = $this->resolveAvailableFamilies(
                $freeV4ByHost[$hostId] ?? [],
                $freeV6ByHost[$hostId] ?? [],
            );

            $host->setAttribute('precomputed_ip_families_available', $families);
        }
    }

    /**
     * @param  array<int, list<IpPool>>  $freeV4ByHost
     * @param  array<int, list<IpPool>>  $freeV6ByHost
     */
    private function bucketFreePool(IpPool $pool, array &$freeV4ByHost, array &$freeV6ByHost): void
    {
        /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
        $util = $pool->utilization;
        if ($util === null || ! $util['has_free']) {
            return;
        }

        $poolHostId = Cast::int($pool->host_id);
        if ($pool->ip_version === 4) {
            $freeV4ByHost[$poolHostId][] = $pool;

            return;
        }

        if ($pool->ip_version === 6) {
            $freeV6ByHost[$poolHostId][] = $pool;
        }
    }

    /**
     * @param  list<IpPool>  $v4Pools
     * @param  list<IpPool>  $v6Pools
     * @return list<int>
     */
    private function resolveAvailableFamilies(array $v4Pools, array $v6Pools): array
    {
        if ($v4Pools === []) {
            return [];
        }

        foreach ($v4Pools as $v4Pool) {
            if ($this->hasMatchingV6Pool($v4Pool, $v6Pools)) {
                return [4, 6];
            }
        }

        return [4];
    }

    /**
     * @param  list<IpPool>  $v6Pools
     */
    private function hasMatchingV6Pool(IpPool $v4Pool, array $v6Pools): bool
    {
        foreach ($v6Pools as $v6Pool) {
            if ($v4Pool->network_mode === $v6Pool->network_mode && $v4Pool->parent_interface === $v6Pool->parent_interface) {
                return true;
            }
        }

        return false;
    }
}
