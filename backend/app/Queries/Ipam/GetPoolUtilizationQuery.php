<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\Enums\IpAllocationStatus;
use App\Models\IpPool;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Read-only query computing live capacity and utilization metrics for IP pools.
 */
final readonly class GetPoolUtilizationQuery
{
    /**
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    public function forPool(IpPool $pool): array
    {
        return $this->computeUtilizationMetrics($pool);
    }

    /**
     * Pre-compute live utilization metrics for a collection of pools in batch queries (avoiding N+1).
     *
     * @param  iterable<IpPool>  $pools
     */
    public function attachToPools(iterable $pools): void
    {
        $poolList = is_array($pools) ? $pools : iterator_to_array($pools);
        if ($poolList === []) {
            return;
        }

        $poolIds = array_values(array_unique(array_filter(
            array_map(static fn (IpPool $p): int => $p->id, $poolList),
        )));
        if ($poolIds === []) {
            return;
        }

        /** @var array<int, int> $poolCooldowns */
        $poolCooldowns = [];
        /** @var array<int, array<string, true>> $excludedIpsByPool */
        $excludedIpsByPool = [];
        $allExcludedIps = [];

        foreach ($poolList as $pool) {
            $poolCooldowns[$pool->id] = $pool->cooldown_seconds;
            $excludedMap = $this->buildExcludedIpMap($pool, $allExcludedIps);
            $excludedIpsByPool[$pool->id] = $excludedMap;
        }

        $allExcludedIps = array_values(array_unique($allExcludedIps));

        [$allocatedCounts, $allocatedOverlaps] = $this->fetchBatchAllocatedStats($poolIds, $allExcludedIps);
        [$coolingCounts, $coolingOverlaps] = $this->fetchBatchCoolingStats($poolIds, $poolCooldowns, $excludedIpsByPool);

        foreach ($poolList as $pool) {
            $allocated = $allocatedCounts[$pool->id] ?? 0;
            $cooling = $coolingCounts[$pool->id] ?? 0;
            $totalOverlap = ($allocatedOverlaps[$pool->id] ?? 0) + ($coolingOverlaps[$pool->id] ?? 0);

            $pool->utilization = $this->computeUtilizationMetrics(
                pool: $pool,
                allocatedCount: $allocated,
                coolingCount: $cooling,
                overlapCount: $totalOverlap,
            );
        }
    }

    /**
     * @param  list<string>  $allExcludedIps
     * @return array<string, true>
     */
    private function buildExcludedIpMap(IpPool $pool, array &$allExcludedIps): array
    {
        $excludedMap = [];
        foreach ($pool->effectiveExcludedAddresses() as $addr) {
            $canonical = $addr->toString();
            $excludedMap[$canonical] = true;
            $allExcludedIps[] = $canonical;
        }

        return $excludedMap;
    }

    /**
     * @param  list<int>  $poolIds
     * @param  list<string>  $allExcludedIps
     * @return array{array<int, int>, array<int, int>}
     */
    private function fetchBatchAllocatedStats(array $poolIds, array $allExcludedIps): array
    {
        $allocatedQuery = DB::table('ip_allocations')
            ->whereIn('pool_id', $poolIds)
            ->where('status', IpAllocationStatus::Allocated->value);

        $allocatedData = $this->executeBatchAllocatedQuery($allocatedQuery, $allExcludedIps);

        /** @var array<int, int> $counts */
        $counts = [];
        /** @var array<int, int> $overlaps */
        $overlaps = [];

        foreach ($allocatedData as $row) {
            $pid = is_numeric($row->pool_id) ? (int) $row->pool_id : 0;
            $counts[$pid] = is_numeric($row->total_allocated) ? (int) $row->total_allocated : 0;
            $overlaps[$pid] = is_numeric($row->overlap_allocated) ? (int) $row->overlap_allocated : 0;
        }

        return [$counts, $overlaps];
    }

    /**
     * @param  list<string>  $allExcludedIps
     * @return Collection<int, stdClass>
     */
    private function executeBatchAllocatedQuery(QueryBuilder $query, array $allExcludedIps): Collection
    {
        if ($allExcludedIps !== []) {
            $placeholders = implode(',', array_fill(0, count($allExcludedIps), '?'));

            return $query
                ->selectRaw("pool_id, COUNT(*) as total_allocated, SUM(CASE WHEN ip_string IN ({$placeholders}) THEN 1 ELSE 0 END) as overlap_allocated", $allExcludedIps)
                ->groupBy('pool_id')
                ->get();
        }

        return $query
            ->selectRaw('pool_id, COUNT(*) as total_allocated, 0 as overlap_allocated')
            ->groupBy('pool_id')
            ->get();
    }

    /**
     * @param  list<int>  $poolIds
     * @param  array<int, int>  $poolCooldowns
     * @param  array<int, array<string, true>>  $excludedIpsByPool
     * @return array{array<int, int>, array<int, int>}
     */
    private function fetchBatchCoolingStats(array $poolIds, array $poolCooldowns, array $excludedIpsByPool): array
    {
        $coolingRows = DB::table('ip_allocations')
            ->whereIn('pool_id', $poolIds)
            ->where('status', IpAllocationStatus::Cooling->value)
            ->whereNotNull('released_at')
            ->get(['pool_id', 'ip_string', 'released_at']);

        /** @var array<int, int> $counts */
        $counts = [];
        /** @var array<int, int> $overlaps */
        $overlaps = [];
        $now = now();

        foreach ($coolingRows as $row) {
            $this->accumulateCoolingRow($row, $now, $poolCooldowns, $excludedIpsByPool, $counts, $overlaps);
        }

        return [$counts, $overlaps];
    }

    /**
     * @param  array<int, int>  $poolCooldowns
     * @param  array<int, array<string, true>>  $excludedIpsByPool
     * @param  array<int, int>  $counts
     * @param  array<int, int>  $overlaps
     */
    private function accumulateCoolingRow(
        object $row,
        CarbonInterface $now,
        array $poolCooldowns,
        array $excludedIpsByPool,
        array &$counts,
        array &$overlaps,
    ): void {
        $pid = property_exists($row, 'pool_id') && is_numeric($row->pool_id) ? (int) $row->pool_id : 0;
        $releasedAtRaw = property_exists($row, 'released_at') ? $row->released_at : null;

        if (! is_string($releasedAtRaw) || $releasedAtRaw === '' || ! array_key_exists($pid, $poolCooldowns)) {
            return;
        }

        $cooldownSeconds = $poolCooldowns[$pid];
        if (! Carbon::parse($releasedAtRaw)->addSeconds($cooldownSeconds)->greaterThan($now)) {
            return;
        }

        $counts[$pid] = ($counts[$pid] ?? 0) + 1;

        $ipString = property_exists($row, 'ip_string') ? $row->ip_string : null;
        if (! is_string($ipString) || $ipString === '') {
            return;
        }

        try {
            $canonicalIp = IpAddress::fromString($ipString)->toString();
            if (isset($excludedIpsByPool[$pid][$canonicalIp])) {
                $overlaps[$pid] = ($overlaps[$pid] ?? 0) + 1;
            }
        } catch (InvalidIpAddressException) {
            // Ignore malformed ip_string rows when matching exclusions.
        }
    }

    /**
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    private function computeUtilizationMetrics(
        IpPool $pool,
        ?int $allocatedCount = null,
        ?int $coolingCount = null,
        ?int $overlapCount = null,
    ): array {
        $bounds = $this->parsePoolBounds($pool);
        if ($bounds === null) {
            return $this->emptyMetrics();
        }

        [$first, $last] = $bounds;
        $effectiveExcluded = $pool->effectiveExcludedAddresses();
        $excludedCount = count($effectiveExcluded);
        $capWithExclusions = $excludedCount <= (PHP_INT_MAX - NetworkConstants::JS_SAFE_MAX_INT)
            ? NetworkConstants::JS_SAFE_MAX_INT + $excludedCount
            : PHP_INT_MAX;
        $rangeCount = Cidr::rangeCountCapped($first, $last, $capWithExclusions);

        $capped = $rangeCount['capped'] || ($rangeCount['value'] - $excludedCount) > NetworkConstants::JS_SAFE_MAX_INT;
        $usableTotal = $capped
            ? NetworkConstants::JS_SAFE_MAX_INT
            : max(0, $rangeCount['value'] - $excludedCount);

        if ($allocatedCount === null || $coolingCount === null || $overlapCount === null) {
            [$allocatedCount, $coolingCount, $overlapCount] = $this->fetchSinglePoolCounts($pool, $effectiveExcluded);
        }

        $effectiveOccupied = max(0, ($allocatedCount + $coolingCount) - $overlapCount);

        return $this->formatMetrics($usableTotal, $allocatedCount, $coolingCount, $effectiveOccupied, $capped);
    }

    /**
     * @return array{IpAddress, IpAddress}|null
     */
    private function parsePoolBounds(IpPool $pool): ?array
    {
        try {
            $first = IpAddress::fromString((string) $pool->first_usable);
            $last = IpAddress::fromString((string) $pool->last_usable);
        } catch (InvalidIpAddressException) {
            return null;
        }

        if ($first->family() !== $last->family() || $first->compare($last) > 0) {
            return null;
        }

        return [$first, $last];
    }

    /**
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    private function emptyMetrics(): array
    {
        return [
            'total' => 0,
            'allocated' => 0,
            'cooling' => 0,
            'free' => 0,
            'percent' => 0.0,
            'has_free' => false,
            'capped' => false,
        ];
    }

    /**
     * @param  list<IpAddress>  $effectiveExcluded
     * @return array{int, int, int}
     */
    private function fetchSinglePoolCounts(IpPool $pool, array $effectiveExcluded): array
    {
        $excludedIps = array_map(
            static fn (IpAddress $addr): string => $addr->toString(),
            $effectiveExcluded,
        );

        $allocatedQuery = DB::table('ip_allocations')
            ->where('pool_id', $pool->id)
            ->where('status', IpAllocationStatus::Allocated->value);
        [$allocatedCount, $allocatedOverlap] = $this->aggregatePoolAllocationCounts($allocatedQuery, $excludedIps);

        $cooldownLimit = now()->subSeconds($pool->cooldown_seconds);
        $coolingQuery = DB::table('ip_allocations')
            ->where('pool_id', $pool->id)
            ->where('status', IpAllocationStatus::Cooling->value)
            ->whereNotNull('released_at')
            ->where('released_at', '>', $cooldownLimit);
        [$coolingCount, $coolingOverlap] = $this->aggregatePoolAllocationCounts($coolingQuery, $excludedIps);

        return [$allocatedCount, $coolingCount, $allocatedOverlap + $coolingOverlap];
    }

    /**
     * @param  list<string>  $excludedIps
     * @return array{int, int}
     */
    private function aggregatePoolAllocationCounts(QueryBuilder $query, array $excludedIps): array
    {
        $row = $this->fetchAggregateRow($query, $excludedIps);
        $total = $row !== null && is_numeric($row->total_count) ? (int) $row->total_count : 0;
        $overlap = $row !== null && is_numeric($row->overlap_count) ? (int) $row->overlap_count : 0;

        return [$total, $overlap];
    }

    /**
     * @param  list<string>  $excludedIps
     */
    private function fetchAggregateRow(QueryBuilder $query, array $excludedIps): ?stdClass
    {
        if ($excludedIps !== []) {
            $placeholders = implode(',', array_fill(0, count($excludedIps), '?'));

            return $query
                ->selectRaw("COUNT(*) as total_count, SUM(CASE WHEN ip_string IN ({$placeholders}) THEN 1 ELSE 0 END) as overlap_count", $excludedIps)
                ->first();
        }

        return $query
            ->selectRaw('COUNT(*) as total_count, 0 as overlap_count')
            ->first();
    }

    /**
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    private function formatMetrics(
        int $usableTotal,
        int $allocatedCount,
        int $coolingCount,
        int $effectiveOccupied,
        bool $capped,
    ): array {
        if ($capped) {
            return [
                'total' => $usableTotal,
                'allocated' => $allocatedCount,
                'cooling' => $coolingCount,
                'free' => NetworkConstants::JS_SAFE_MAX_INT,
                'percent' => round(((float) $effectiveOccupied / (float) $usableTotal) * 100.0, 1),
                'has_free' => true,
                'capped' => true,
            ];
        }

        $freeCount = max(0, $usableTotal - $effectiveOccupied);
        $percent = $usableTotal > 0 ? round(((float) $effectiveOccupied / (float) $usableTotal) * 100.0, 1) : 0.0;

        return [
            'total' => $usableTotal,
            'allocated' => $allocatedCount,
            'cooling' => $coolingCount,
            'free' => $freeCount,
            'percent' => $percent,
            'has_free' => $freeCount > 0,
            'capped' => false,
        ];
    }
}
