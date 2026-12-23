<?php

declare(strict_types=1);

namespace App\Queries\Host;

use App\Models\DriftReport;
use App\Models\Host;
use App\Models\IpPool;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use App\Services\HostCapacityGuard;
use App\Support\Cast;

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
