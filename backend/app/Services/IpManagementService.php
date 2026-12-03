<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Network\CreateIpPoolDTO;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Exceptions\FreeListingNotSupportedForIpv6Exception;
use App\Exceptions\IpPoolExhaustedException;
use App\Exceptions\PoolAllocationConflictException;
use App\Exceptions\PoolHasActiveAllocationsException;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Network\CidrHelper;
use App\Services\Network\IpPoolConfigValidator;
use App\Support\Cast;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service managing ranged IPAM allocations, routed pool capacity, and cooldown releases.
 */
final class IpManagementService
{
    public function __construct(
        private ?AuditLogger $auditLogger = null,
    ) {
        $this->auditLogger ??= app(AuditLogger::class);
    }

    private function logger(): AuditLogger
    {
        return $this->auditLogger ??= app(AuditLogger::class);
    }

    /**
     * Atomically allocate the lowest available IP address in the given pool for a virtual machine.
     *
     * @throws IpPoolExhaustedException
     */
    public function allocateIp(IpPool $pool, VirtualMachine $vm, User $user, ?string $mac = null): IpAllocation
    {
        return DB::transaction(function () use ($pool, $vm, $user, $mac): IpAllocation {
            // 1. Acquire pessimistic lock on the pool row to serialize concurrent allocations
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $pool->id)->lockForUpdate()->firstOrFail();

            if (! $lockedPool->active) {
                throw new IpPoolExhaustedException('The selected IP pool is disabled.');
            }

            // 2. Validate pool boundaries and resolve effective exclusions as packed-byte IpAddress objects
            try {
                $cidr = Cidr::fromString((string) $lockedPool->cidr);
                $first = IpAddress::fromString((string) $lockedPool->first_usable);
                $last = IpAddress::fromString((string) $lockedPool->last_usable);
            } catch (InvalidCidrException|InvalidIpAddressException) {
                throw new IpPoolExhaustedException('Invalid IP pool boundary configuration.');
            }

            if ($first->family() !== $cidr->family() || $last->family() !== $cidr->family() || $first->compare($last) > 0) {
                throw new IpPoolExhaustedException('Invalid IP pool boundary configuration.');
            }

            $excluded = $lockedPool->effectiveExcludedAddresses();
            $excludedCount = count($excluded);
            $excludedIdx = 0;
            $cooldownLimit = now()->subSeconds($lockedPool->cooldown_seconds);

            $advanceExcluded = static function (?IpAddress $cursor) use ($excluded, $excludedCount, &$excludedIdx, $last): ?IpAddress {
                while ($cursor !== null && $cursor->compare($last) <= 0 && $excludedIdx < $excludedCount) {
                    $cmp = $excluded[$excludedIdx]->compare($cursor);
                    if ($cmp < 0) {
                        $excludedIdx++;

                        continue;
                    }
                    if ($cmp === 0) {
                        $cursor = $cursor->next();
                        $excludedIdx++;

                        continue;
                    }

                    break;
                }

                return $cursor;
            };

            // 3. Query occupied IP addresses ordered by binary packed bytes using a streaming cursor
            $occupiedRows = DB::table('ip_allocations')
                ->where('pool_id', $lockedPool->id)
                ->where(function (QueryBuilder $query) use ($cooldownLimit): void {
                    $query->where('status', IpAllocationStatus::Allocated->value)
                        ->orWhere(function (QueryBuilder $sub) use ($cooldownLimit): void {
                            $sub->where('status', IpAllocationStatus::Cooling->value)
                                ->whereNotNull('released_at')
                                ->where('released_at', '>', $cooldownLimit);
                        });
                })
                ->select('address')
                ->orderBy('address', 'asc')
                ->cursor();

            // 4. Two-way sorted merge across occupied and excluded sequences: O(occupied + excluded)
            $cursor = $advanceExcluded($first);

            foreach ($occupiedRows as $row) {
                if ($cursor === null || $cursor->compare($last) > 0) {
                    break;
                }

                if (! is_string($row->address)) {
                    continue;
                }

                try {
                    $occAddr = IpAddress::fromPacked($row->address);
                } catch (InvalidIpAddressException) {
                    continue;
                }

                if ($occAddr->family() !== $first->family()) {
                    continue;
                }

                $cmp = $occAddr->compare($cursor);
                if ($cmp < 0) {
                    continue;
                }

                if ($cmp > 0) {
                    // $cursor < $occAddr and $cursor is already outside $excluded and <= $last
                    break;
                }

                // $occAddr === $cursor: advance past this occupied IP and any contiguous exclusions
                $cursor = $advanceExcluded($cursor->next());
            }

            if ($cursor === null || $cursor->compare($last) > 0) {
                throw new IpPoolExhaustedException(sprintf('No available IP addresses in pool "%s" for host #%d.', $lockedPool->name, $lockedPool->host_id));
            }

            $candidateIp = $cursor->toString();
            $resolvedMac = ($mac !== null && $mac !== '') ? $mac : $this->generateMacAddress();

            // 5. Update existing cooling allocation or create new allocation atomically
            /** @var IpAllocation $allocation */
            $allocation = IpAllocation::updateOrCreate(
                [
                    'pool_id' => $lockedPool->id,
                    'address' => $cursor->packed(),
                ],
                [
                    'ip_string' => $candidateIp,
                    'ip_version' => $lockedPool->ip_version,
                    'virtual_machine_id' => $vm->id,
                    'user_id' => $user->id,
                    'mac_address' => $resolvedMac,
                    'status' => IpAllocationStatus::Allocated,
                    'allocated_at' => now(),
                    'released_at' => null,
                ]
            );

            // 6. Synchronize assigned address and status onto the matching VM family columns only
            if ($lockedPool->ip_version === 6) {
                $vm->ipv6_address = $candidateIp;
                $vm->ipv6_network_status = NetworkStatus::Assigned;
            } else {
                $vm->ipv4_address = $candidateIp;
                $vm->network_status = NetworkStatus::Assigned;
            }
            $vm->save();

            $this->logger()->record(new AuditEntry(
                action: AuditAction::IpAllocated,
                outcome: AuditOutcome::Success,
                subject: $allocation,
                tenantUserId: $user->id,
                visibility: 'tenant',
                context: [
                    'ip' => $candidateIp,
                    'family' => $lockedPool->ip_version,
                    'virtual_machine_id' => $vm->id,
                    'pool_id' => $lockedPool->id,
                ],
            ));

            return $allocation;
        });
    }

    /**
     * Release an IP allocation assigned to a virtual machine and transition it to cooling state.
     */
    public function releaseIp(VirtualMachine $vm): void
    {
        DB::transaction(function () use ($vm): void {
            $allocations = IpAllocation::where('virtual_machine_id', $vm->id)
                ->where('status', IpAllocationStatus::Allocated->value)
                ->get();

            foreach ($allocations as $alloc) {
                $this->logger()->record(new AuditEntry(
                    action: AuditAction::IpReleased,
                    outcome: AuditOutcome::Success,
                    subject: $alloc,
                    tenantUserId: $alloc->user_id,
                    visibility: 'tenant',
                    context: [
                        'ip' => $alloc->ip_string,
                        'pool_id' => $alloc->pool_id,
                    ],
                ));
            }

            IpAllocation::where('virtual_machine_id', $vm->id)
                ->where('status', IpAllocationStatus::Allocated->value)
                ->update([
                    'virtual_machine_id' => null,
                    'status' => IpAllocationStatus::Cooling->value,
                    'released_at' => now(),
                ]);

            $vm->ipv4_address = null;
            $vm->ipv6_address = null;
            $vm->network_status = NetworkStatus::Unassigned;
            $vm->ipv6_network_status = NetworkStatus::Unassigned;
            $vm->save();
        });
    }

    /**
     * Generate a Locally Administered Unicast MAC address (OUI prefix 02:54).
     */
    public function generateMacAddress(): string
    {
        return sprintf(
            '02:54:%02x:%02x:%02x:%02x',
            random_int(0, 255),
            random_int(0, 255),
            random_int(0, 255),
            random_int(0, 255)
        );
    }

    /**
     * Aggregate total and excluded-overlap counts for a filtered ip_allocations query.
     *
     * @param  list<string>  $excludedIps
     * @return array{int, int} [totalCount, overlapCount]
     */
    private function aggregatePoolAllocationCounts(QueryBuilder $query, array $excludedIps): array
    {
        if ($excludedIps !== []) {
            $placeholders = implode(',', array_fill(0, count($excludedIps), '?'));
            $row = $query
                ->selectRaw("COUNT(*) as total_count, SUM(CASE WHEN ip_string IN ({$placeholders}) THEN 1 ELSE 0 END) as overlap_count", $excludedIps)
                ->first();
        } else {
            $row = $query
                ->selectRaw('COUNT(*) as total_count, 0 as overlap_count')
                ->first();
        }

        $total = $row !== null && is_numeric($row->total_count) ? (int) $row->total_count : 0;
        $overlap = $row !== null && is_numeric($row->overlap_count) ? (int) $row->overlap_count : 0;

        return [$total, $overlap];
    }

    /**
     * Compute capacity and live utilization metrics for a pool given its counts.
     *
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    private function computeUtilizationMetrics(
        IpPool $pool,
        ?int $allocatedCount = null,
        ?int $coolingCount = null,
        ?int $overlapCount = null,
    ): array {
        try {
            $first = IpAddress::fromString((string) $pool->first_usable);
            $last = IpAddress::fromString((string) $pool->last_usable);
        } catch (InvalidIpAddressException) {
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

        if ($first->family() !== $last->family() || $first->compare($last) > 0) {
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
            $excludedIps = array_map(
                static fn (IpAddress $addr): string => $addr->toString(),
                $effectiveExcluded,
            );

            // Query 1: allocated count and overlap with effective exclusions
            $allocatedQuery = DB::table('ip_allocations')
                ->where('pool_id', $pool->id)
                ->where('status', IpAllocationStatus::Allocated->value);
            [$allocatedCount, $allocatedOverlap] = $this->aggregatePoolAllocationCounts($allocatedQuery, $excludedIps);

            // Query 2: active cooling count and overlap with effective exclusions
            $cooldownLimit = now()->subSeconds($pool->cooldown_seconds);
            $coolingQuery = DB::table('ip_allocations')
                ->where('pool_id', $pool->id)
                ->where('status', IpAllocationStatus::Cooling->value)
                ->whereNotNull('released_at')
                ->where('released_at', '>', $cooldownLimit);
            [$coolingCount, $coolingOverlap] = $this->aggregatePoolAllocationCounts($coolingQuery, $excludedIps);

            $overlapCount = $allocatedOverlap + $coolingOverlap;
        }

        // free = usable - |excluded ∪ occupied|, counting any overlap once
        $effectiveOccupied = max(0, ($allocatedCount + $coolingCount) - $overlapCount);

        if ($capped) {
            $freeCount = NetworkConstants::JS_SAFE_MAX_INT;
            $hasFree = true;
            $percent = round(((float) $effectiveOccupied / (float) $usableTotal) * 100.0, 1);
        } else {
            $freeCount = max(0, $usableTotal - $effectiveOccupied);
            $hasFree = $freeCount > 0;
            $percent = $usableTotal > 0 ? round(((float) $effectiveOccupied / (float) $usableTotal) * 100.0, 1) : 0.0;
        }

        return [
            'total' => $usableTotal,
            'allocated' => $allocatedCount,
            'cooling' => $coolingCount,
            'free' => $freeCount,
            'percent' => $percent,
            'has_free' => $hasFree,
            'capped' => $capped,
        ];
    }

    /**
     * Calculate live capacity and utilization metrics for an IP pool.
     *
     * @return array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}
     */
    public function getPoolUtilization(IpPool $pool): array
    {
        return $this->computeUtilizationMetrics($pool);
    }

    /**
     * Build the filtered query for IP allocations.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, pool_id?: int|null, status?: string|null, search?: string|null, ip_version?: int|null}  $filters
     * @return Builder<IpAllocation>
     */
    private function buildAllocationsQuery(User $user, array $filters = []): Builder
    {
        /** @var Builder<IpAllocation> $query */
        $query = IpAllocation::with(['pool.host', 'virtualMachine.host', 'user:id,name,email']);

        if (! $user->hasRole('admin')) {
            $query->where('user_id', $user->id);
        } else {
            if (isset($filters['user_id'])) {
                $query->where('user_id', $filters['user_id']);
            }
        }

        if (isset($filters['host_id'])) {
            $hostId = $filters['host_id'];
            $query->whereIn('pool_id', IpPool::query()->where('host_id', $hostId)->select('id'));
        }

        if (isset($filters['pool_id'])) {
            $query->where('pool_id', $filters['pool_id']);
        }

        if (isset($filters['ip_version'])) {
            $ipVersion = Cast::intOrNull($filters['ip_version']);
            if ($ipVersion === 4 || $ipVersion === 6) {
                $query->where('ip_allocations.ip_version', $ipVersion);
            }
        }

        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        $rawSearch = $filters['search'] ?? null;
        $search = is_string($rawSearch) ? trim($rawSearch) : '';

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

            if (preg_match('/^\d{1,3}(\.\d{1,3}){0,3}\.?$/', $search) === 1) {
                $this->applyEscapedLike($query, 'ip_string', "{$escaped}%");
            } elseif (str_contains($search, ':') && preg_match('/^[0-9a-fA-F:]+$/', $search) === 1) {
                $lowerPrefix = strtolower($escaped).'%';
                $exactCanonicalIpv6 = null;
                try {
                    $parsed = IpAddress::fromString($search);
                    if ($parsed->family() === 6) {
                        $exactCanonicalIpv6 = $parsed->toString();
                    }
                } catch (InvalidIpAddressException) {
                    $exactCanonicalIpv6 = null;
                }

                $query->where(function (Builder $q) use ($exactCanonicalIpv6, $lowerPrefix): void {
                    if ($exactCanonicalIpv6 !== null) {
                        $q->where('ip_string', $exactCanonicalIpv6);
                    } else {
                        $this->applyEscapedLike($q, 'ip_string', $lowerPrefix);
                    }

                    $this->applyEscapedLike($q, 'mac_address', $lowerPrefix, true);
                });
            } else {
                $contains = "%{$escaped}%";
                $query->where(function (Builder $q) use ($contains): void {
                    $q->whereHas('virtualMachine', function (Builder $sub) use ($contains): void {
                        $this->applyEscapedLike($sub, 'name', $contains);
                    })
                        ->orWhereHas('pool', function (Builder $sub) use ($contains): void {
                            $this->applyEscapedLike($sub, 'name', $contains);
                        })
                        ->orWhereHas('user', function (Builder $uq) use ($contains): void {
                            $this->applyEscapedLike($uq, 'name', $contains);
                            $this->applyEscapedLike($uq, 'email', $contains, true);
                        });
                });
            }
        }

        return $query->orderBy('pool_id')->orderBy('address');
    }

    /**
     * Apply a LIKE filter with wildcard escaping compatible with both MySQL and SQLite.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     */
    private function applyEscapedLike(Builder $query, string $column, string $pattern, bool $booleanOr = false): void
    {
        $connection = $query->getConnection();
        $isSqlite = $connection instanceof Connection && $connection->getDriverName() === 'sqlite';

        if ($isSqlite) {
            $sql = "{$column} LIKE ? ESCAPE '\\'";
            if ($booleanOr) {
                $query->orWhereRaw($sql, [$pattern]);
            } else {
                $query->whereRaw($sql, [$pattern]);
            }

            return;
        }

        if ($booleanOr) {
            $query->getQuery()->orWhere($column, 'like', $pattern);
        } else {
            $query->getQuery()->where($column, 'like', $pattern);
        }
    }

    /**
     * Prune IP allocations whose cooling quarantine period has expired.
     */
    public function pruneExpiredCoolingAllocations(?int $poolId = null): int
    {
        $poolsQuery = DB::table('ip_pools')->select(['id', 'cooldown_seconds']);

        if ($poolId !== null) {
            $poolsQuery->where('id', $poolId);
        }

        $pools = $poolsQuery->get();
        $now = now();
        $deletedTotal = 0;

        foreach ($pools as $pool) {
            $cooldownSeconds = is_numeric($pool->cooldown_seconds) ? max(0, (int) $pool->cooldown_seconds) : 0;
            $cutoff = $now->copy()->subSeconds($cooldownSeconds);

            $deleted = DB::table('ip_allocations')
                ->where('pool_id', is_numeric($pool->id) ? (int) $pool->id : 0)
                ->where('status', IpAllocationStatus::Cooling->value)
                ->whereNotNull('released_at')
                ->where('released_at', '<=', $cutoff)
                ->delete();

            $deletedTotal += $deleted;
        }

        return $deletedTotal;
    }

    /**
     * List all IP allocations accessible by the specified user.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, pool_id?: int|null, ip_version?: int|null, status?: string|null, search?: string|null}  $filters
     * @return Collection<int, IpAllocation>
     */
    public function listForUser(User $user, array $filters = []): Collection
    {
        return $this->buildAllocationsQuery($user, $filters)->get();
    }

    /**
     * Paginate IP allocations accessible by the specified user.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, pool_id?: int|null, ip_version?: int|null, status?: string|null, search?: string|null}  $filters
     * @return LengthAwarePaginator<int, IpAllocation>
     */
    public function paginateForUser(User $user, array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        return $this->buildAllocationsQuery($user, $filters)->paginate($perPage);
    }

    /**
     * Pre-compute live utilization metrics for a collection of pools in batch queries (avoiding N+1).
     *
     * @param  iterable<IpPool>  $pools
     */
    public function attachUtilizationToPools(iterable $pools): void
    {
        $poolList = is_array($pools) ? $pools : iterator_to_array($pools);
        if (empty($poolList)) {
            return;
        }

        $poolIds = array_values(array_unique(array_filter(array_map(static fn (IpPool $p): int => $p->id, $poolList))));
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
            $excludedMap = [];
            foreach ($pool->effectiveExcludedAddresses() as $addr) {
                $canonical = $addr->toString();
                $excludedMap[$canonical] = true;
                $allExcludedIps[] = $canonical;
            }
            $excludedIpsByPool[$pool->id] = $excludedMap;
        }
        $allExcludedIps = array_values(array_unique($allExcludedIps));

        /** @var array<int, int> $allocatedCounts */
        $allocatedCounts = [];
        /** @var array<int, int> $allocatedOverlaps */
        $allocatedOverlaps = [];

        $allocatedQuery = DB::table('ip_allocations')
            ->whereIn('pool_id', $poolIds)
            ->where('status', IpAllocationStatus::Allocated->value);

        if ($allExcludedIps !== []) {
            $placeholders = implode(',', array_fill(0, count($allExcludedIps), '?'));
            $allocatedData = $allocatedQuery
                ->selectRaw("pool_id, COUNT(*) as total_allocated, SUM(CASE WHEN ip_string IN ({$placeholders}) THEN 1 ELSE 0 END) as overlap_allocated", $allExcludedIps)
                ->groupBy('pool_id')
                ->get();
        } else {
            $allocatedData = $allocatedQuery
                ->selectRaw('pool_id, COUNT(*) as total_allocated, 0 as overlap_allocated')
                ->groupBy('pool_id')
                ->get();
        }

        foreach ($allocatedData as $row) {
            $pid = is_numeric($row->pool_id) ? (int) $row->pool_id : 0;
            $allocatedCounts[$pid] = is_numeric($row->total_allocated) ? (int) $row->total_allocated : 0;
            $allocatedOverlaps[$pid] = is_numeric($row->overlap_allocated) ? (int) $row->overlap_allocated : 0;
        }

        /** @var array<int, int> $coolingCounts */
        $coolingCounts = [];
        /** @var array<int, int> $coolingOverlaps */
        $coolingOverlaps = [];
        $coolingRows = DB::table('ip_allocations')
            ->whereIn('pool_id', $poolIds)
            ->where('status', IpAllocationStatus::Cooling->value)
            ->whereNotNull('released_at')
            ->get(['pool_id', 'ip_string', 'released_at']);

        $now = now();
        foreach ($coolingRows as $row) {
            $pid = is_numeric($row->pool_id) ? (int) $row->pool_id : 0;
            if (! is_string($row->released_at) || $row->released_at === '' || ! array_key_exists($pid, $poolCooldowns)) {
                continue;
            }
            $cooldownSeconds = $poolCooldowns[$pid];
            $releasedAt = Carbon::parse($row->released_at);
            if ($releasedAt->copy()->addSeconds($cooldownSeconds)->greaterThan($now)) {
                $coolingCounts[$pid] = ($coolingCounts[$pid] ?? 0) + 1;

                if (is_string($row->ip_string) && $row->ip_string !== '') {
                    try {
                        $canonicalIp = IpAddress::fromString($row->ip_string)->toString();
                        if (isset($excludedIpsByPool[$pid][$canonicalIp])) {
                            $coolingOverlaps[$pid] = ($coolingOverlaps[$pid] ?? 0) + 1;
                        }
                    } catch (InvalidIpAddressException) {
                        // Ignore malformed ip_string rows when matching exclusions.
                    }
                }
            }
        }

        foreach ($poolList as $pool) {
            $allocated = $allocatedCounts[$pool->id] ?? 0;
            $cooling = $coolingCounts[$pool->id] ?? 0;
            $allocatedOverlap = $allocatedOverlaps[$pool->id] ?? 0;
            $coolingOverlap = $coolingOverlaps[$pool->id] ?? 0;
            $totalOverlap = $allocatedOverlap + $coolingOverlap;

            $pool->utilization = $this->computeUtilizationMetrics(
                pool: $pool,
                allocatedCount: $allocated,
                coolingCount: $cooling,
                overlapCount: $totalOverlap,
            );
        }
    }

    /**
     * Paginate pools with live utilization metrics.
     *
     * @param  array{host_id?: int|null}  $filters
     * @return LengthAwarePaginator<int, IpPool>
     */
    public function paginatePoolsWithStats(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        $query = IpPool::with(['host']);

        if (isset($filters['host_id'])) {
            $query->where('host_id', $filters['host_id']);
        }

        $paginator = $query->paginate($perPage);
        $this->attachUtilizationToPools($paginator->items());

        return $paginator;
    }

    /**
     * Paginate addresses within an IP pool including free, allocated, cooling, and excluded entries.
     *
     * @return array{
     *     data: list<array{
     *         ip: string,
     *         state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
     *         is_gateway: bool,
     *         cooldown_remaining_seconds: int,
     *         allocation: array{
     *             id: int,
     *             mac_address: string|null,
     *             status: string,
     *             allocated_at: string|null,
     *             released_at: string|null,
     *             virtual_machine: array{id: int, name: string, status: string}|null,
     *             user: array{id: int, name: string, email: string}|null,
     *         }|null,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     * }
     *
     * @throws FreeListingNotSupportedForIpv6Exception
     */
    public function paginatePoolAddresses(
        IpPool $pool,
        string $state = 'all',
        ?string $search = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        $pool->loadMissing('host');
        $this->attachUtilizationToPools([$pool]);

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $normalizedSearch = $search !== null ? trim($search) : '';

        if ($pool->ip_version === 6) {
            return $this->paginateIpv6PoolAddresses($pool, $state, $normalizedSearch, $page, $perPage);
        }

        $firstLong = CidrHelper::ipToUnsigned($pool->first_usable);
        $lastLong = CidrHelper::ipToUnsigned($pool->last_usable);

        if ($firstLong === null || $lastLong === null || $lastLong < $firstLong) {
            return [
                'data' => [],
                'meta' => $this->buildPoolAddressPaginationMeta(0, $page, $perPage, 0),
            ];
        }

        $nonFreeMap = $this->buildNonFreePoolAddressMap($pool, $firstLong, $lastLong);
        $offset = ($page - 1) * $perPage;

        if ($normalizedSearch === '') {
            if ($state === 'all') {
                $total = ($lastLong - $firstLong) + 1;
                $items = $this->sliceAllPoolAddresses($firstLong, $lastLong, $nonFreeMap, $offset, $perPage);
            } elseif ($state === 'free') {
                $nonFreeLongs = array_keys($nonFreeMap);
                $total = max(0, (($lastLong - $firstLong) + 1) - count($nonFreeLongs));
                $items = $this->sliceFreePoolAddresses($firstLong, $lastLong, $nonFreeLongs, $total, $offset, $perPage);
            } else {
                $filtered = array_values(array_filter(
                    $nonFreeMap,
                    static fn (array $entry): bool => $entry['state'] === $state,
                ));
                $total = count($filtered);
                $items = array_slice($filtered, $offset, $perPage);
            }

            return [
                'data' => $items,
                'meta' => $this->buildPoolAddressPaginationMeta($total, $page, $perPage, count($items)),
            ];
        }

        if ($state === 'allocated' || $state === 'cooling' || $state === 'excluded') {
            $filtered = array_values(array_filter(
                $nonFreeMap,
                static fn (array $entry): bool => $entry['state'] === $state && str_starts_with($entry['ip'], $normalizedSearch),
            ));
            $total = count($filtered);
            $items = array_slice($filtered, $offset, $perPage);

            return [
                'data' => $items,
                'meta' => $this->buildPoolAddressPaginationMeta($total, $page, $perPage, count($items)),
            ];
        }

        [$scanFirst, $scanLast] = $this->narrowPrefixSearchRange($normalizedSearch, $firstLong, $lastLong);
        $total = 0;
        $items = [];

        if ($scanFirst <= $scanLast) {
            for ($ipLong = $scanFirst; $ipLong <= $scanLast; $ipLong++) {
                if ($state === 'free' && isset($nonFreeMap[$ipLong])) {
                    continue;
                }

                $ip = long2ip($ipLong);
                if (! str_starts_with($ip, $normalizedSearch)) {
                    continue;
                }

                if ($total >= $offset && count($items) < $perPage) {
                    $items[] = $nonFreeMap[$ipLong] ?? $this->makePoolAddressEntry($ip, 'free', false, 0, null);
                }
                $total++;
            }
        }

        return [
            'data' => $items,
            'meta' => $this->buildPoolAddressPaginationMeta($total, $page, $perPage, count($items)),
        ];
    }

    /**
     * Build a sorted map of all non-free (allocated, actively cooling, or excluded) addresses in the pool range.
     *
     * @return array<int, array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }>
     */
    private function buildNonFreePoolAddressMap(IpPool $pool, int $firstLong, int $lastLong): array
    {
        $now = now();
        $gatewayLong = ($pool->gateway !== null && $pool->gateway !== '')
            ? CidrHelper::ipToUnsigned($pool->gateway)
            : null;

        $effectiveExcludedSet = $pool->effectiveExcludedLongs();

        $allocations = $pool->allocations()
            ->with(['virtualMachine:id,name,status', 'user:id,name,email'])
            ->get();

        /** @var array<string, IpAllocation> $allocationsByIp */
        $allocationsByIp = [];
        foreach ($allocations as $allocation) {
            $allocationsByIp[$allocation->ip_string] = $allocation;
        }

        $nonFreeMap = [];

        foreach ($allocationsByIp as $ipString => $allocation) {
            $ipLong = CidrHelper::ipToUnsigned($ipString);
            if ($ipLong === null || $ipLong < $firstLong || $ipLong > $lastLong) {
                continue;
            }

            $isGateway = $gatewayLong !== null && $ipLong === $gatewayLong;

            if ($allocation->status === IpAllocationStatus::Allocated) {
                $nonFreeMap[$ipLong] = $this->makePoolAddressEntry(
                    $ipString,
                    'allocated',
                    $isGateway,
                    0,
                    $this->formatPoolAllocation($allocation),
                );
            } elseif ($allocation->released_at !== null) {
                $coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds);
                if ($coolingUntil->greaterThan($now)) {
                    $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));
                    $nonFreeMap[$ipLong] = $this->makePoolAddressEntry(
                        $ipString,
                        'cooling',
                        $isGateway,
                        $diff,
                        $this->formatPoolAllocation($allocation),
                    );
                }
            }
        }

        foreach ($effectiveExcludedSet as $excludedLong) {
            if ($excludedLong < $firstLong || $excludedLong > $lastLong || isset($nonFreeMap[$excludedLong])) {
                continue;
            }

            $isGateway = $gatewayLong !== null && $excludedLong === $gatewayLong;
            $nonFreeMap[$excludedLong] = $this->makePoolAddressEntry(
                long2ip($excludedLong),
                'excluded',
                $isGateway,
                0,
                null,
            );
        }

        ksort($nonFreeMap, SORT_NUMERIC);

        return $nonFreeMap;
    }

    /**
     * Slice a page of addresses across the full pool usable range without materializing all IPs.
     *
     * @param  array<int, array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }>  $nonFreeMap
     * @return list<array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }>
     */
    private function sliceAllPoolAddresses(
        int $firstLong,
        int $lastLong,
        array $nonFreeMap,
        int $offset,
        int $perPage,
    ): array {
        $total = ($lastLong - $firstLong) + 1;
        if ($offset >= $total) {
            return [];
        }

        $startLong = $firstLong + $offset;
        $endLong = min($lastLong, $startLong + $perPage - 1);
        $items = [];

        for ($ipLong = $startLong; $ipLong <= $endLong; $ipLong++) {
            $items[] = $nonFreeMap[$ipLong] ?? $this->makePoolAddressEntry(long2ip($ipLong), 'free', false, 0, null);
        }

        return $items;
    }

    /**
     * Slice a page of free addresses using gap-jumping over sorted non-free unsigned IPs.
     *
     * @param  list<int>  $nonFreeLongs
     * @return list<array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }>
     */
    private function sliceFreePoolAddresses(
        int $firstLong,
        int $lastLong,
        array $nonFreeLongs,
        int $totalFree,
        int $offset,
        int $perPage,
    ): array {
        if ($offset >= $totalFree) {
            return [];
        }

        $items = [];
        $cursor = $firstLong;
        $skip = $offset;
        $needed = min($perPage, $totalFree - $offset);
        $nonFreeIdx = 0;
        $nonFreeCount = count($nonFreeLongs);

        while ($cursor <= $lastLong && $skip > 0) {
            if ($nonFreeIdx >= $nonFreeCount) {
                $cursor += $skip;
                $skip = 0;
                break;
            }

            $blocked = $nonFreeLongs[$nonFreeIdx];
            if ($blocked < $cursor) {
                $nonFreeIdx++;

                continue;
            }
            if ($blocked === $cursor) {
                $cursor++;
                $nonFreeIdx++;

                continue;
            }

            $gapSize = $blocked - $cursor;
            if ($skip < $gapSize) {
                $cursor += $skip;
                $skip = 0;
                break;
            }

            $skip -= $gapSize;
            $cursor = $blocked + 1;
            $nonFreeIdx++;
        }

        while ($cursor <= $lastLong && count($items) < $needed) {
            if ($nonFreeIdx < $nonFreeCount) {
                $blocked = $nonFreeLongs[$nonFreeIdx];
                if ($blocked < $cursor) {
                    $nonFreeIdx++;

                    continue;
                }
                if ($blocked === $cursor) {
                    $cursor++;
                    $nonFreeIdx++;

                    continue;
                }
                $runEnd = min($lastLong, $blocked - 1);
            } else {
                $runEnd = $lastLong;
            }

            $take = min($needed - count($items), ($runEnd - $cursor) + 1);
            for ($i = 0; $i < $take; $i++) {
                $items[] = $this->makePoolAddressEntry(long2ip($cursor + $i), 'free', false, 0, null);
            }
            $cursor += $take;
        }

        return $items;
    }

    /**
     * Narrow a usable unsigned IP range using complete leading IPv4 octets from a prefix search.
     *
     * @return array{0: int, 1: int}
     */
    private function narrowPrefixSearchRange(string $search, int $firstLong, int $lastLong): array
    {
        if (preg_match('/^[0-9.]+$/', $search) !== 1) {
            return [1, 0];
        }

        $parts = explode('.', $search);
        if (count($parts) > 4) {
            return [1, 0];
        }

        $completeSegments = array_slice($parts, 0, -1);
        $completeCount = count($completeSegments);
        $base = 0;

        foreach ($completeSegments as $index => $segment) {
            if ($segment === '' || ! ctype_digit($segment) || (strlen($segment) > 1 && $segment[0] === '0')) {
                return [1, 0];
            }

            $octet = (int) $segment;
            if ($octet > 255) {
                return [1, 0];
            }

            $base |= ($octet << (24 - ($index * 8)));
        }

        $lastSegment = end($parts);
        if ($lastSegment !== '') {
            if (! ctype_digit($lastSegment) || (strlen($lastSegment) > 1 && $lastSegment[0] === '0') || (int) $lastSegment > 255) {
                return [1, 0];
            }
        }

        $remainingBits = 32 - ($completeCount * 8);
        $suffixMask = $remainingBits === 32 ? 0xFFFFFFFF : ((1 << $remainingBits) - 1);

        return [max($firstLong, $base), min($lastLong, $base | $suffixMask)];
    }

    /**
     * Format an IpAllocation record for the pool addresses endpoint.
     *
     * @return array{
     *     id: int,
     *     mac_address: string|null,
     *     status: string,
     *     allocated_at: string|null,
     *     released_at: string|null,
     *     virtual_machine: array{id: int, name: string, status: string}|null,
     *     user: array{id: int, name: string, email: string}|null,
     * }
     */
    private function formatPoolAllocation(IpAllocation $allocation): array
    {
        return [
            'id' => $allocation->id,
            'mac_address' => $allocation->mac_address,
            'status' => $allocation->status->value,
            'allocated_at' => $allocation->allocated_at->toISOString(),
            'released_at' => $allocation->released_at?->toISOString(),
            'virtual_machine' => $allocation->virtualMachine !== null ? [
                'id' => $allocation->virtualMachine->id,
                'name' => $allocation->virtualMachine->name,
                'status' => (string) $allocation->virtualMachine->status,
            ] : null,
            'user' => [
                'id' => $allocation->user->id,
                'name' => $allocation->user->name,
                'email' => $allocation->user->email,
            ],
        ];
    }

    /**
     * Paginate non-free entries or perform exact address lookup for an IPv6 pool without range enumeration.
     *
     * @return array{
     *     data: list<array{
     *         ip: string,
     *         state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
     *         is_gateway: bool,
     *         cooldown_remaining_seconds: int,
     *         allocation: array{
     *             id: int,
     *             mac_address: string|null,
     *             status: string,
     *             allocated_at: string|null,
     *             released_at: string|null,
     *             virtual_machine: array{id: int, name: string, status: string}|null,
     *             user: array{id: int, name: string, email: string}|null,
     *         }|null,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     * }
     *
     * @throws FreeListingNotSupportedForIpv6Exception
     */
    private function paginateIpv6PoolAddresses(
        IpPool $pool,
        string $state,
        string $normalizedSearch,
        int $page,
        int $perPage,
    ): array {
        if ($state === 'free') {
            throw new FreeListingNotSupportedForIpv6Exception;
        }

        try {
            $cidr = Cidr::fromString((string) $pool->cidr);
            $first = IpAddress::fromString((string) $pool->first_usable);
            $last = IpAddress::fromString((string) $pool->last_usable);
        } catch (InvalidCidrException|InvalidIpAddressException) {
            return [
                'data' => [],
                'meta' => $this->buildPoolAddressPaginationMeta(0, $page, $perPage, 0),
            ];
        }

        if ($cidr->family() !== 6 || $first->family() !== 6 || $last->family() !== 6 || $first->compare($last) > 0) {
            return [
                'data' => [],
                'meta' => $this->buildPoolAddressPaginationMeta(0, $page, $perPage, 0),
            ];
        }

        $gatewayAddr = null;
        if (is_string($pool->gateway) && trim($pool->gateway) !== '') {
            try {
                $parsedGateway = IpAddress::fromString($pool->gateway);
                if ($parsedGateway->family() === 6) {
                    $gatewayAddr = $parsedGateway;
                }
            } catch (InvalidIpAddressException) {
                $gatewayAddr = null;
            }
        }

        if ($normalizedSearch !== '') {
            try {
                $parsedSearch = IpAddress::fromString($normalizedSearch);
                if ($parsedSearch->family() === 6) {
                    return $this->lookupIpv6ExactAddress($pool, $cidr, $first, $last, $gatewayAddr, $parsedSearch, $state, $page, $perPage);
                }
            } catch (InvalidIpAddressException) {
                // Non-exact search falls through to filtering non-free entries.
            }
        }

        $entries = $this->buildIpv6NonFreePoolAddressEntries($pool, $first, $last, $gatewayAddr);

        if ($state !== 'all') {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => $entry['state'] === $state,
            ));
        }

        if ($normalizedSearch !== '') {
            $needle = strtolower($normalizedSearch);
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $this->matchesIpv6NonFreeSearch($entry, $needle),
            ));
        }

        $offset = ($page - 1) * $perPage;
        $total = count($entries);
        $items = array_slice($entries, $offset, $perPage);

        return [
            'data' => $items,
            'meta' => $this->buildPoolAddressPaginationMeta($total, $page, $perPage, count($items)),
        ];
    }

    /**
     * Evaluate the live state of a single exact IPv6 address inside (or outside) a pool without range enumeration.
     *
     * @return array{
     *     data: list<array{
     *         ip: string,
     *         state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
     *         is_gateway: bool,
     *         cooldown_remaining_seconds: int,
     *         allocation: array{
     *             id: int,
     *             mac_address: string|null,
     *             status: string,
     *             allocated_at: string|null,
     *             released_at: string|null,
     *             virtual_machine: array{id: int, name: string, status: string}|null,
     *             user: array{id: int, name: string, email: string}|null,
     *         }|null,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     * }
     */
    private function lookupIpv6ExactAddress(
        IpPool $pool,
        Cidr $cidr,
        IpAddress $first,
        IpAddress $last,
        ?IpAddress $gatewayAddr,
        IpAddress $target,
        string $state,
        int $page,
        int $perPage,
    ): array {
        $canonicalIp = $target->toString();
        $isGateway = $gatewayAddr !== null && $target->equals($gatewayAddr);
        $inRange = $cidr->contains($target) && $target->compare($first) >= 0 && $target->compare($last) <= 0;

        if (! $inRange) {
            $entry = $this->makePoolAddressEntry($canonicalIp, 'out_of_range', $isGateway, 0, null);
        } else {
            $now = now();
            /** @var IpAllocation|null $allocation */
            $allocation = $pool->allocations()
                ->with(['virtualMachine:id,name,status', 'user:id,name,email'])
                ->where('address', $target->packed())
                ->first();

            if ($allocation !== null && $allocation->status === IpAllocationStatus::Allocated) {
                $entry = $this->makePoolAddressEntry(
                    $canonicalIp,
                    'allocated',
                    $isGateway,
                    0,
                    $this->formatPoolAllocation($allocation),
                );
            } elseif (
                $allocation !== null
                && $allocation->released_at !== null
                && ($coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds))->greaterThan($now)
            ) {
                $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));
                $entry = $this->makePoolAddressEntry(
                    $canonicalIp,
                    'cooling',
                    $isGateway,
                    $diff,
                    $this->formatPoolAllocation($allocation),
                );
            } else {
                $isExcluded = false;
                foreach ($pool->effectiveExcludedAddresses() as $excludedAddr) {
                    if ($excludedAddr->equals($target)) {
                        $isExcluded = true;
                        break;
                    }
                }

                $entry = $this->makePoolAddressEntry(
                    $canonicalIp,
                    $isExcluded ? 'excluded' : 'free',
                    $isGateway,
                    0,
                    null,
                );
            }
        }

        $matches = ($state === 'all' || $entry['state'] === $state) ? [$entry] : [];
        $offset = ($page - 1) * $perPage;
        $total = count($matches);
        $items = array_slice($matches, $offset, $perPage);

        return [
            'data' => $items,
            'meta' => $this->buildPoolAddressPaginationMeta($total, $page, $perPage, count($items)),
        ];
    }

    /**
     * Build a list of non-free (allocated, actively cooling, or excluded) IPv6 entries sorted by packed bytes.
     *
     * @return list<array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }>
     */
    private function buildIpv6NonFreePoolAddressEntries(
        IpPool $pool,
        IpAddress $first,
        IpAddress $last,
        ?IpAddress $gatewayAddr,
    ): array {
        $now = now();
        $allocations = $pool->allocations()
            ->with(['virtualMachine:id,name,status', 'user:id,name,email'])
            ->get();

        /** @var array<string, array{
         *     ip: string,
         *     state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
         *     is_gateway: bool,
         *     cooldown_remaining_seconds: int,
         *     allocation: array{
         *         id: int,
         *         mac_address: string|null,
         *         status: string,
         *         allocated_at: string|null,
         *         released_at: string|null,
         *         virtual_machine: array{id: int, name: string, status: string}|null,
         *         user: array{id: int, name: string, email: string}|null,
         *     }|null,
         * }> $entriesByPacked
         */
        $entriesByPacked = [];

        foreach ($allocations as $allocation) {
            try {
                $addr = $allocation->address !== ''
                    ? IpAddress::fromPacked($allocation->address)
                    : IpAddress::fromString($allocation->ip_string);
            } catch (InvalidIpAddressException) {
                continue;
            }

            if ($addr->family() !== 6 || $addr->compare($first) < 0 || $addr->compare($last) > 0) {
                continue;
            }

            $packed = $addr->packed();
            $canonicalIp = $addr->toString();
            $isGateway = $gatewayAddr !== null && $addr->equals($gatewayAddr);

            if ($allocation->status === IpAllocationStatus::Allocated) {
                $entriesByPacked[$packed] = $this->makePoolAddressEntry(
                    $canonicalIp,
                    'allocated',
                    $isGateway,
                    0,
                    $this->formatPoolAllocation($allocation),
                );
            } elseif ($allocation->released_at !== null) {
                $coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds);
                if ($coolingUntil->greaterThan($now)) {
                    $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));
                    $entriesByPacked[$packed] = $this->makePoolAddressEntry(
                        $canonicalIp,
                        'cooling',
                        $isGateway,
                        $diff,
                        $this->formatPoolAllocation($allocation),
                    );
                }
            }
        }

        foreach ($pool->effectiveExcludedAddresses() as $excludedAddr) {
            if ($excludedAddr->family() !== 6 || $excludedAddr->compare($first) < 0 || $excludedAddr->compare($last) > 0) {
                continue;
            }

            $packed = $excludedAddr->packed();
            if (isset($entriesByPacked[$packed])) {
                continue;
            }

            $isGateway = $gatewayAddr !== null && $excludedAddr->equals($gatewayAddr);
            $entriesByPacked[$packed] = $this->makePoolAddressEntry(
                $excludedAddr->toString(),
                'excluded',
                $isGateway,
                0,
                null,
            );
        }

        ksort($entriesByPacked, SORT_STRING);

        return array_values($entriesByPacked);
    }

    /**
     * Match a non-free IPv6 pool entry against a lowercase search query (IP prefix or VM/user metadata).
     *
     * @param  array{
     *     ip: string,
     *     state: 'free'|'allocated'|'cooling'|'excluded'|'out_of_range',
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }  $entry
     */
    private function matchesIpv6NonFreeSearch(array $entry, string $needle): bool
    {
        if (str_starts_with(strtolower($entry['ip']), $needle)) {
            return true;
        }

        $allocation = $entry['allocation'];
        if ($allocation === null) {
            return false;
        }

        $vm = $allocation['virtual_machine'];
        if ($vm !== null && str_contains(strtolower($vm['name']), $needle)) {
            return true;
        }

        $user = $allocation['user'];

        return $user !== null
            && (str_contains(strtolower($user['name']), $needle) || str_contains(strtolower($user['email']), $needle));
    }

    /**
     * Build a single pool address item entry.
     *
     * @template TState of 'free'|'allocated'|'cooling'|'excluded'|'out_of_range'
     *
     * @param  TState  $state
     * @param  array{
     *     id: int,
     *     mac_address: string|null,
     *     status: string,
     *     allocated_at: string|null,
     *     released_at: string|null,
     *     virtual_machine: array{id: int, name: string, status: string}|null,
     *     user: array{id: int, name: string, email: string}|null,
     * }|null  $allocation
     * @return array{
     *     ip: string,
     *     state: TState,
     *     is_gateway: bool,
     *     cooldown_remaining_seconds: int,
     *     allocation: array{
     *         id: int,
     *         mac_address: string|null,
     *         status: string,
     *         allocated_at: string|null,
     *         released_at: string|null,
     *         virtual_machine: array{id: int, name: string, status: string}|null,
     *         user: array{id: int, name: string, email: string}|null,
     *     }|null,
     * }
     */
    private function makePoolAddressEntry(
        string $ip,
        string $state,
        bool $isGateway,
        int $cooldownRemainingSeconds,
        ?array $allocation,
    ): array {
        return [
            'ip' => $ip,
            'state' => $state,
            'is_gateway' => $isGateway,
            'cooldown_remaining_seconds' => $cooldownRemainingSeconds,
            'allocation' => $allocation,
        ];
    }

    /**
     * Build pagination metadata matching standard Laravel paginator responses.
     *
     * @return array{
     *     current_page: int,
     *     last_page: int,
     *     per_page: int,
     *     total: int,
     *     from: int|null,
     *     to: int|null,
     * }
     */
    private function buildPoolAddressPaginationMeta(int $total, int $page, int $perPage, int $countOnPage): array
    {
        $offset = ($page - 1) * $perPage;

        return [
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
            'total' => $total,
            'from' => $countOnPage > 0 ? $offset + 1 : null,
            'to' => $countOnPage > 0 ? $offset + $countOnPage : null,
        ];
    }

    /**
     * Emergency admin release of an IP allocation.
     */
    public function emergencyReleaseAllocation(IpAllocation $allocation, bool $forceDelete = false): void
    {
        DB::transaction(function () use ($allocation, $forceDelete): void {
            if ($allocation->virtual_machine_id !== null) {
                $vmUpdates = $allocation->ip_version === 6
                    ? [
                        'ipv6_address' => null,
                        'ipv6_network_status' => NetworkStatus::Unassigned->value,
                    ]
                    : [
                        'ipv4_address' => null,
                        'network_status' => NetworkStatus::Unassigned->value,
                    ];

                VirtualMachine::where('id', $allocation->virtual_machine_id)->update($vmUpdates);
            }

            $this->logger()->record(new AuditEntry(
                action: AuditAction::IpReleased,
                outcome: AuditOutcome::Success,
                subject: $allocation,
                tenantUserId: $allocation->user_id,
                visibility: 'tenant',
                context: [
                    'ip' => $allocation->ip_string,
                    'pool_id' => $allocation->pool_id,
                ],
            ));

            if ($forceDelete || $allocation->status === IpAllocationStatus::Cooling) {
                $allocation->delete();
            } else {
                $allocation->update([
                    'virtual_machine_id' => null,
                    'status' => IpAllocationStatus::Cooling,
                    'released_at' => now(),
                ]);
            }
        });
    }

    /**
     * Check if a candidate CIDR overlaps with existing pools according to isolation rules.
     * Rule: Must not overlap any pool of the same family on the same host; for public pools, must not overlap any public pool of the same family on any host.
     *
     * @throws InvalidCidrException
     */
    public function checkPoolOverlap(string $cidr, int $hostId, bool $isPublic, ?int $ignorePoolId = null): ?IpPool
    {
        $parsedCidr = Cidr::fromString($cidr);

        $existingPools = IpPool::query()
            ->where('ip_version', $parsedCidr->family())
            ->when($ignorePoolId !== null, fn (Builder $q) => $q->where('id', '!=', $ignorePoolId))
            ->where(function (Builder $q) use ($hostId, $isPublic): void {
                $q->where('host_id', $hostId);
                if ($isPublic) {
                    $q->orWhere('is_public', true);
                }
            })
            ->get();

        foreach ($existingPools as $existingPool) {
            if ($isPublic && ! $existingPool->is_public && $existingPool->host_id !== $hostId) {
                continue;
            }

            if ($parsedCidr->overlaps(Cidr::fromString((string) $existingPool->cidr))) {
                return $existingPool;
            }
        }

        return null;
    }

    /**
     * Create a new IP subnet pool (routed, bridged, macvlan, or manual).
     */
    public function createPool(CreateIpPoolDTO $dto): IpPool
    {
        return DB::transaction(function () use ($dto): IpPool {
            Host::where('id', $dto->hostId)->lockForUpdate()->first();

            $configErrors = IpPoolConfigValidator::validate(
                $dto->networkMode,
                $dto->cidr,
                $dto->gateway,
                $dto->excludedIps ?? [],
                $dto->firstUsable,
                $dto->lastUsable,
                $dto->ipVersion,
            );
            if ($configErrors !== []) {
                throw ValidationException::withMessages($configErrors);
            }

            $parsedCidr = Cidr::fromString($dto->cidr);
            $canonicalCidr = $parsedCidr->toString();

            if ($conflictingPool = $this->checkPoolOverlap($canonicalCidr, $dto->hostId, $dto->isPublic)) {
                throw ValidationException::withMessages([
                    'cidr' => [sprintf(
                        "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                        $canonicalCidr,
                        $conflictingPool->name,
                        $conflictingPool->id,
                        $conflictingPool->cidr
                    )],
                ]);
            }

            $defaultRange = $parsedCidr->defaultUsableRange();
            $firstUsable = ($dto->firstUsable !== null && trim($dto->firstUsable) !== '')
                ? IpAddress::fromString($dto->firstUsable)->toString()
                : $defaultRange['first']->toString();
            $lastUsable = ($dto->lastUsable !== null && trim($dto->lastUsable) !== '')
                ? IpAddress::fromString($dto->lastUsable)->toString()
                : $defaultRange['last']->toString();

            $gateway = ($dto->gateway !== null && trim($dto->gateway) !== '')
                ? IpAddress::fromString($dto->gateway)->toString()
                : null;

            $excluded = [];
            foreach ($dto->excludedIps ?? [] as $entry) {
                if (trim($entry) !== '') {
                    $excluded[] = IpAddress::fromString($entry)->toString();
                }
            }
            $excluded = array_values(array_unique($excluded));

            $dnsServers = ($dto->dnsServers !== null && $dto->dnsServers !== [])
                ? array_map(
                    static function (string $dns): string {
                        $trimmed = trim($dns);

                        try {
                            return IpAddress::fromString($trimmed)->toString();
                        } catch (InvalidIpAddressException) {
                            return $trimmed;
                        }
                    },
                    $dto->dnsServers
                )
                : NetworkConstants::defaultDnsServersForFamily($dto->ipVersion);

            /** @var IpPool $pool */
            $pool = IpPool::create([
                'name' => $dto->name,
                'host_id' => $dto->hostId,
                'ip_version' => $dto->ipVersion,
                'cidr' => $canonicalCidr,
                'first_usable' => $firstUsable,
                'last_usable' => $lastUsable,
                'network_mode' => $dto->networkMode,
                'parent_interface' => $dto->parentInterface,
                'gateway' => $gateway,
                'dns_servers' => $dnsServers,
                'excluded_ips' => $excluded,
                'cooldown_seconds' => $dto->cooldownSeconds,
                'is_public' => $dto->isPublic,
                'active' => $dto->active,
                'description' => $dto->description,
                'subnet' => $canonicalCidr,
            ]);

            $this->logger()->record(new AuditEntry(
                action: AuditAction::IpPoolCreated,
                outcome: AuditOutcome::Success,
                subject: $pool,
                tenantUserId: null,
                visibility: 'admin',
                context: [
                    'name' => $pool->name,
                    'cidr' => $pool->cidr,
                    'host_id' => $pool->host_id,
                    'ip_version' => $pool->ip_version,
                ],
            ));

            return $pool->fresh(['host']) ?? $pool;
        });
    }

    /**
     * Update an existing IP pool.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws PoolAllocationConflictException
     */
    public function updatePool(IpPool $pool, array $data): IpPool
    {
        return DB::transaction(function () use ($pool, $data): IpPool {
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $pool->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('ip_version', $data) && $data['ip_version'] !== null && $data['ip_version'] !== '') {
                $requestedVersion = is_numeric($data['ip_version']) ? (int) $data['ip_version'] : null;
                if ($requestedVersion !== $lockedPool->ip_version) {
                    $translated = __('messages.ip.ip_version_immutable');

                    throw ValidationException::withMessages([
                        'ip_version' => [is_string($translated) ? $translated : 'IP version cannot be changed after the pool is created.'],
                    ]);
                }
            }

            $cooldownLimit = now()->subSeconds($lockedPool->cooldown_seconds);
            $activeOrCoolingQuery = $lockedPool->allocations()
                ->where(function (Builder $query) use ($cooldownLimit): void {
                    $query->where('status', IpAllocationStatus::Allocated->value)
                        ->orWhere(function (Builder $sub) use ($cooldownLimit): void {
                            $sub->where('status', IpAllocationStatus::Cooling->value)
                                ->where('released_at', '>', $cooldownLimit);
                        });
                });

            $hasAllocations = (clone $activeOrCoolingQuery)->count() > 0;

            $rawGateway = array_key_exists('gateway', $data)
                ? (is_string($data['gateway']) && trim($data['gateway']) !== '' ? trim($data['gateway']) : null)
                : $lockedPool->gateway;

            if ($hasAllocations) {
                if (isset($data['cidr']) && is_string($data['cidr'])) {
                    try {
                        $incomingCidr = Cidr::fromString($data['cidr'])->toString();
                    } catch (InvalidCidrException) {
                        $incomingCidr = $data['cidr'];
                    }
                    if ($incomingCidr !== $lockedPool->cidr) {
                        throw ValidationException::withMessages(['cidr' => ['CIDR cannot be modified when allocations exist in the pool.']]);
                    }
                }
                if (isset($data['host_id']) && is_numeric($data['host_id']) && (int) $data['host_id'] !== $lockedPool->host_id) {
                    throw ValidationException::withMessages(['host_id' => ['Host node cannot be modified when allocations exist in the pool.']]);
                }
                if (isset($data['network_mode']) && $data['network_mode'] !== $lockedPool->network_mode) {
                    throw ValidationException::withMessages(['network_mode' => ['Network mode cannot be modified when allocations exist in the pool.']]);
                }
                $normalizedIncomingGateway = $rawGateway;
                if ($normalizedIncomingGateway !== null) {
                    try {
                        $normalizedIncomingGateway = IpAddress::fromString($normalizedIncomingGateway)->toString();
                    } catch (InvalidIpAddressException) {
                        // Keep raw string for mismatch comparison
                    }
                }
                if (array_key_exists('gateway', $data) && $normalizedIncomingGateway !== $lockedPool->gateway && ($lockedPool->network_mode === 'bridged' || $lockedPool->network_mode === 'macvlan')) {
                    throw ValidationException::withMessages(['gateway' => ['Gateway cannot be modified when allocations exist in bridged or macvlan pools.']]);
                }
            }

            $effectiveCidrRaw = isset($data['cidr']) && is_string($data['cidr']) && trim($data['cidr']) !== ''
                ? trim($data['cidr'])
                : $lockedPool->cidr;
            $effectiveHostId = isset($data['host_id']) && is_numeric($data['host_id'])
                ? (int) $data['host_id']
                : $lockedPool->host_id;
            $effectiveIsPublic = isset($data['is_public']) ? (bool) $data['is_public'] : $lockedPool->is_public;
            $effectiveMode = isset($data['network_mode']) && is_string($data['network_mode']) && $data['network_mode'] !== ''
                ? $data['network_mode']
                : $lockedPool->network_mode;

            $excludedRaw = array_key_exists('excluded_ips', $data)
                ? (is_array($data['excluded_ips'])
                    ? array_values(array_unique(array_filter(array_map(
                        static fn (mixed $ip): ?string => is_string($ip) ? trim($ip) : null,
                        $data['excluded_ips']
                    ), static fn (?string $ip): bool => $ip !== null && $ip !== '')))
                    : [])
                : ($lockedPool->excluded_ips ?? []);

            try {
                $cidrChanged = Cidr::fromString($effectiveCidrRaw)->toString() !== $lockedPool->cidr;
            } catch (InvalidCidrException) {
                $cidrChanged = $effectiveCidrRaw !== $lockedPool->cidr;
            }

            $calculatedRange = null;
            if ($cidrChanged) {
                try {
                    $parsedNewCidr = Cidr::fromString($effectiveCidrRaw);
                    if ($parsedNewCidr->family() === $lockedPool->ip_version) {
                        $usable = $parsedNewCidr->defaultUsableRange();
                        $calculatedRange = [
                            'first' => $usable['first']->toString(),
                            'last' => $usable['last']->toString(),
                        ];
                    }
                } catch (InvalidCidrException) {
                    // Reported below by IpPoolConfigValidator::validate().
                }
            }

            $firstUsableRaw = isset($data['first_usable']) && is_string($data['first_usable']) && trim($data['first_usable']) !== ''
                ? trim($data['first_usable'])
                : ($calculatedRange !== null ? $calculatedRange['first'] : $lockedPool->first_usable);
            $lastUsableRaw = isset($data['last_usable']) && is_string($data['last_usable']) && trim($data['last_usable']) !== ''
                ? trim($data['last_usable'])
                : ($calculatedRange !== null ? $calculatedRange['last'] : $lockedPool->last_usable);

            $configErrors = IpPoolConfigValidator::validate(
                $effectiveMode,
                $effectiveCidrRaw,
                $rawGateway,
                $excludedRaw,
                $firstUsableRaw,
                $lastUsableRaw,
                $lockedPool->ip_version,
            );
            if ($configErrors !== []) {
                throw ValidationException::withMessages($configErrors);
            }

            $effectiveCidr = Cidr::fromString($effectiveCidrRaw)->toString();
            $firstUsable = IpAddress::fromString($firstUsableRaw)->toString();
            $lastUsable = IpAddress::fromString($lastUsableRaw)->toString();
            $gateway = $rawGateway !== null ? IpAddress::fromString($rawGateway)->toString() : null;
            $excluded = array_values(array_unique(array_map(
                static fn (string $ip): string => IpAddress::fromString($ip)->toString(),
                $excludedRaw,
            )));

            if ($conflictingPool = $this->checkPoolOverlap($effectiveCidr, $effectiveHostId, $effectiveIsPublic, $lockedPool->id)) {
                throw ValidationException::withMessages([
                    'cidr' => [sprintf(
                        "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                        $effectiveCidr,
                        $conflictingPool->name,
                        $conflictingPool->id,
                        $conflictingPool->cidr
                    )],
                ]);
            }

            $firstAddr = IpAddress::fromString($firstUsable);
            $lastAddr = IpAddress::fromString($lastUsable);
            $allocations = (clone $activeOrCoolingQuery)->get(['ip_string']);

            foreach ($allocations as $alloc) {
                try {
                    $allocAddr = IpAddress::fromString($alloc->ip_string);
                } catch (InvalidIpAddressException) {
                    continue;
                }

                if ($allocAddr->family() === $firstAddr->family() && ($allocAddr->compare($firstAddr) < 0 || $allocAddr->compare($lastAddr) > 0)) {
                    throw ValidationException::withMessages([
                        'first_usable' => [sprintf(
                            'Cannot adjust IP range: existing allocation %s falls outside the new range (%s - %s).',
                            $alloc->ip_string,
                            $firstUsable,
                            $lastUsable
                        )],
                    ]);
                }
            }

            if (array_key_exists('gateway', $data) || array_key_exists('excluded_ips', $data)) {
                $activeAllocations = $lockedPool->allocations()
                    ->where('status', IpAllocationStatus::Allocated->value)
                    ->get(['id', 'ip_string']);

                foreach ($activeAllocations as $alloc) {
                    try {
                        $allocIp = IpAddress::fromString($alloc->ip_string)->toString();
                    } catch (InvalidIpAddressException) {
                        $allocIp = $alloc->ip_string;
                    }

                    if ($gateway !== null && $gateway === $allocIp) {
                        throw new PoolAllocationConflictException($alloc->id, $allocIp, 'gateway');
                    }

                    if (in_array($allocIp, $excluded, true)) {
                        throw new PoolAllocationConflictException($alloc->id, $allocIp, 'excluded_ips');
                    }
                }
            }

            $fieldsToUpdate = [
                'name' => isset($data['name']) && is_string($data['name']) ? $data['name'] : $lockedPool->name,
                'description' => array_key_exists('description', $data) ? (is_string($data['description']) ? $data['description'] : null) : $lockedPool->description,
                'dns_servers' => isset($data['dns_servers']) && is_array($data['dns_servers']) ? $data['dns_servers'] : $lockedPool->dns_servers,
                'cooldown_seconds' => isset($data['cooldown_seconds']) && is_numeric($data['cooldown_seconds']) ? (int) $data['cooldown_seconds'] : $lockedPool->cooldown_seconds,
                'active' => array_key_exists('active', $data) && $data['active'] !== null ? (bool) $data['active'] : $lockedPool->active,
                'is_public' => $effectiveIsPublic,
                'gateway' => $gateway,
                'first_usable' => $firstUsable,
                'last_usable' => $lastUsable,
            ];

            if (array_key_exists('excluded_ips', $data)) {
                $fieldsToUpdate['excluded_ips'] = $excluded;
            }

            if (! $hasAllocations) {
                if (isset($data['cidr'])) {
                    $fieldsToUpdate['cidr'] = $effectiveCidr;
                    $fieldsToUpdate['subnet'] = $effectiveCidr;
                }
                if (isset($data['host_id']) && is_numeric($data['host_id'])) {
                    $fieldsToUpdate['host_id'] = (int) $data['host_id'];
                }
                if (isset($data['network_mode']) && is_string($data['network_mode'])) {
                    $fieldsToUpdate['network_mode'] = $data['network_mode'];
                }
            }

            if (array_key_exists('parent_interface', $data)) {
                $fieldsToUpdate['parent_interface'] = is_string($data['parent_interface']) ? $data['parent_interface'] : '';
            }

            $lockedPool->update($fieldsToUpdate);

            return $lockedPool->fresh(['host']) ?? $lockedPool;
        });
    }

    /**
     * Run preflight checks on an IP pool.
     *
     * @return array{ok: bool, checks: list<array{name: string, ok: bool, hint: string, advisory: bool}>}
     */
    public function preflightPool(IpPool $pool): array
    {
        $pool->loadMissing('host');
        $ipVersion = $pool->ip_version === 6 ? 6 : 4;
        /** @var list<array{name: string, ok: bool, hint: string, advisory: bool}> $checks */
        $checks = [];

        // 1. Host reachable via HypervisorGateway
        $hostReachable = false;
        /** @var array<string, array{type: string|null, managed: bool}> $networks */
        $networks = [];
        try {
            $gateway = app(HypervisorGateway::class);
            $client = $gateway->client($pool->host);
            $res = $client->withQueryParameters(['recursion' => 1])->get('/1.0/networks');

            if ($res->successful()) {
                $hostReachable = true;
                $metadata = $res->json('metadata') ?? [];
                if (is_array($metadata)) {
                    foreach ($metadata as $item) {
                        if (is_string($item)) {
                            $name = basename($item);
                            if ($name !== '') {
                                $networks[$name] = ['type' => null, 'managed' => false];
                            }
                        } elseif (is_array($item) && isset($item['name']) && is_string($item['name'])) {
                            $name = $item['name'];
                            if ($name !== '') {
                                $rawType = isset($item['type']) && is_string($item['type']) ? trim($item['type']) : '';
                                $type = ($rawType !== '' && $rawType !== 'unknown') ? $rawType : null;
                                $managed = isset($item['managed']) && (bool) $item['managed'];
                                $networks[$name] = ['type' => $type, 'managed' => $managed];
                            }
                        }
                    }
                }
                $checks[] = [
                    'name' => 'Host reachable',
                    'ok' => true,
                    'hint' => sprintf("Hypervisor host '%s' responded successfully via Incus API.", $pool->host->name),
                    'advisory' => false,
                ];
            } else {
                $checks[] = [
                    'name' => 'Host reachable',
                    'ok' => false,
                    'hint' => sprintf('Host returned HTTP status %d: %s', $res->status(), $res->body()),
                    'advisory' => false,
                ];
            }
        } catch (\Throwable $e) {
            $checks[] = [
                'name' => 'Host reachable',
                'ok' => false,
                'hint' => sprintf("Failed to connect to host '%s': %s", $pool->host->name, $e->getMessage()),
                'advisory' => false,
            ];
        }

        $networkNames = array_keys($networks);
        $networkMode = $pool->network_mode !== '' ? $pool->network_mode : 'routed';
        $isManual = ($networkMode === 'manual');
        $parentInterface = trim($pool->parent_interface);

        // 2. Parent interface existence on host
        if ($isManual) {
            $checks[] = [
                'name' => 'Parent interface exists',
                'ok' => true,
                'hint' => 'Parent interface is not used in manual network mode.',
                'advisory' => false,
            ];
        } elseif ($parentInterface === '') {
            $checks[] = [
                'name' => 'Parent interface exists',
                'ok' => false,
                'hint' => sprintf("Parent interface is required for '%s' network mode and is currently empty.", $networkMode),
                'advisory' => false,
            ];
        } elseif (! $hostReachable) {
            $checks[] = [
                'name' => 'Parent interface exists',
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface '%s' because host is unreachable.", $parentInterface),
                'advisory' => false,
            ];
        } else {
            if (array_key_exists($parentInterface, $networks)) {
                $checks[] = [
                    'name' => 'Parent interface exists',
                    'ok' => true,
                    'hint' => sprintf("Parent interface '%s' confirmed on host '%s'.", $parentInterface, $pool->host->name),
                    'advisory' => false,
                ];
            } else {
                $checks[] = [
                    'name' => 'Parent interface exists',
                    'ok' => false,
                    'hint' => sprintf("Parent interface '%s' not found on host '%s'. Available networks: %s.", $parentInterface, $pool->host->name, implode(', ', $networkNames) ?: 'none'),
                    'advisory' => false,
                ];
            }
        }

        // 3. Parent interface type compatibility with network mode
        $checks[] = $this->evaluateParentInterfaceTypeCheck(
            $networkMode,
            $parentInterface,
            $hostReachable,
            $networks[$parentInterface] ?? null,
        );

        // 4. Pool range and configuration validation via shared family-aware IpPoolConfigValidator
        $cidrPrefix = null;
        try {
            $cidrPrefix = Cidr::fromString((string) $pool->cidr)->prefix();
        } catch (InvalidCidrException) {
            // Leave null; validator below reports CIDR error.
        }

        $requiresGateway = in_array($networkMode, ['bridged', 'macvlan'], true)
            || ($ipVersion === 4 && $networkMode === 'manual' && $cidrPrefix !== null && $cidrPrefix <= 30);

        $validationErrors = in_array($networkMode, ['routed', 'bridged', 'macvlan', 'manual'], true)
            ? IpPoolConfigValidator::validate(
                $networkMode,
                (string) $pool->cidr,
                $pool->gateway,
                is_array($pool->excluded_ips) ? $pool->excluded_ips : [],
                $pool->first_usable,
                $pool->last_usable,
                $ipVersion,
            )
            : [];

        $rangeHints = [];
        foreach (['cidr', 'first_usable', 'last_usable', 'excluded_ips'] as $field) {
            if (isset($validationErrors[$field])) {
                foreach ($validationErrors[$field] as $msg) {
                    $rangeHints[] = $msg;
                }
            }
        }

        if ($rangeHints === []) {
            $checks[] = [
                'name' => 'Pool range consistent',
                'ok' => true,
                'hint' => 'Usable IP range is consistent with CIDR block.',
                'advisory' => false,
            ];
        } else {
            $checks[] = [
                'name' => 'Pool range consistent',
                'ok' => false,
                'hint' => implode(' ', $rangeHints),
                'advisory' => false,
            ];
        }

        // 5. Gateway configured
        $gatewayIp = $pool->gateway !== null ? trim($pool->gateway) : '';
        $gatewayErrors = $validationErrors['gateway'] ?? [];
        if ($requiresGateway || $gatewayIp !== '' || $gatewayErrors !== []) {
            if ($gatewayErrors !== []) {
                $checks[] = [
                    'name' => 'Gateway configured',
                    'ok' => false,
                    'hint' => implode(' ', $gatewayErrors),
                    'advisory' => false,
                ];
            } else {
                $checks[] = [
                    'name' => 'Gateway configured',
                    'ok' => true,
                    'hint' => $this->formatValidGatewayHint($gatewayIp, (string) $pool->cidr, $ipVersion),
                    'advisory' => false,
                ];
            }
        }

        // 6. Kernel routing / family-specific readiness checks
        if ($ipVersion === 6) {
            foreach ($this->buildIpv6AdvisoryChecks($networkMode, $parentInterface) as $advisoryCheck) {
                $checks[] = $advisoryCheck;
            }
        } else {
            $checks[] = [
                'name' => 'Host sysctl & proxy ARP',
                'ok' => true,
                'hint' => 'Host sysctl (net.ipv4.ip_forward=1, proxy_arp) cannot be verified remotely via Incus API. The operator must ensure IP forwarding and proxy ARP are configured on the hypervisor host.',
                'advisory' => false,
            ];
        }

        // Advisory checks never cause overall_ok / ok to become false.
        $overallOk = true;
        foreach ($checks as $check) {
            if (! $check['advisory'] && ! $check['ok']) {
                $overallOk = false;
                break;
            }
        }

        $auditChecks = array_map(static fn (array $c): array => [
            'name' => $c['name'],
            'ok' => (bool) $c['ok'],
            'advisory' => (bool) $c['advisory'],
        ], $checks);

        $this->logger()->record(new AuditEntry(
            action: AuditAction::IpPoolPreflightRun,
            outcome: AuditOutcome::Success,
            subject: $pool,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'ok' => $overallOk,
                'checks' => $auditChecks,
            ],
        ));

        return [
            'ok' => $overallOk,
            'checks' => $checks,
        ];
    }

    /**
     * Format a human-readable hint for a valid configured gateway across IPv4 and IPv6.
     */
    private function formatValidGatewayHint(string $gatewayIp, string $cidr, int $ipVersion): string
    {
        if ($ipVersion === 6 && $gatewayIp !== '') {
            try {
                if (IpAddress::fromString($gatewayIp)->isLinkLocal()) {
                    return sprintf("Link-local gateway IP '%s' is configured for CIDR %s.", $gatewayIp, $cidr);
                }
            } catch (InvalidIpAddressException) {
                // Fall back to standard hint below.
            }
        }

        return sprintf("Gateway IP '%s' is configured and within CIDR %s.", $gatewayIp, $cidr);
    }

    /**
     * Build IPv6 advisory preflight checks (advisory: true never flips overall preflight ok to false).
     *
     * @return list<array{name: string, ok: bool, hint: string, advisory: bool}>
     */
    private function buildIpv6AdvisoryChecks(string $networkMode, string $parentInterface): array
    {
        if ($networkMode === 'routed') {
            $iface = $parentInterface !== '' ? $parentInterface : '<parent>';

            return [
                [
                    'name' => 'Host IPv6 sysctls & proxy NDP',
                    'ok' => false,
                    'hint' => sprintf(
                        'Ognivo cannot read host sysctls via the Incus API and cannot verify host IPv6 readiness. Ensure on the hypervisor host: net.ipv6.conf.all.forwarding=1, net.ipv6.conf.%s.forwarding=1, net.ipv6.conf.all.proxy_ndp=1, net.ipv6.conf.%s.proxy_ndp=1.',
                        $iface,
                        $iface,
                    ),
                    'advisory' => true,
                ],
            ];
        }

        if ($networkMode === 'bridged') {
            // UNVERIFIED (Spike S1): bridged IPv6 anti-spoofing filtering semantics pending Spike S1.
            return [
                [
                    'name' => 'Upstream IPv6 & Neighbor Discovery',
                    'ok' => false,
                    'hint' => 'Ognivo cannot verify upstream L2 IPv6 readiness via the Incus API. Ensure the upstream network carries IPv6 and Neighbor Discovery. Anti-spoofing (security.ipv6_filtering / security.mac_filtering) is unverified pending Spike S1 and is not applied to bridged NICs.',
                    'advisory' => true,
                ],
            ];
        }

        if ($networkMode === 'macvlan') {
            return [
                [
                    'name' => 'Upstream IPv6 & Neighbor Discovery',
                    'ok' => false,
                    'hint' => 'Ognivo cannot verify upstream L2 IPv6 readiness via the Incus API. Ensure the upstream network carries IPv6 and Neighbor Discovery. Macvlan does not support Incus security.* filtering; L2 tenant isolation (port security / VLAN design) is the operator\'s responsibility.',
                    'advisory' => true,
                ],
            ];
        }

        return [];
    }

    /**
     * Evaluate whether the discovered host interface type matches the pool's network mode.
     *
     * @param  array{type: string|null, managed: bool}|null  $interfaceInfo
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function evaluateParentInterfaceTypeCheck(
        string $networkMode,
        string $parentInterface,
        bool $hostReachable,
        ?array $interfaceInfo,
    ): array {
        $checkName = 'Parent interface type matches mode';

        if ($networkMode === 'manual') {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => 'Parent interface type check is not applicable in manual network mode.',
                'advisory' => false,
            ];
        }

        if ($parentInterface === '') {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface type because parent_interface is empty for '%s' network mode.", $networkMode),
                'advisory' => false,
            ];
        }

        if (! $hostReachable) {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface '%s' type because host is unreachable.", $parentInterface),
                'advisory' => false,
            ];
        }

        if ($interfaceInfo === null) {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify interface type because parent interface '%s' was not found on the host.", $parentInterface),
                'advisory' => false,
            ];
        }

        $type = $interfaceInfo['type'];
        if ($type === null) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Interface type for '%s' could not be verified from hypervisor response; ensure it matches '%s' mode.", $parentInterface, $networkMode),
                'advisory' => false,
            ];
        }

        if ($networkMode === 'bridged') {
            if ($type === 'bridge') {
                $bridgeKind = $interfaceInfo['managed'] ? 'an Incus managed bridge' : 'a Linux bridge';

                return [
                    'name' => $checkName,
                    'ok' => true,
                    'hint' => sprintf("Parent interface '%s' is %s (type 'bridge'), compatible with 'bridged' mode.", $parentInterface, $bridgeKind),
                    'advisory' => false,
                ];
            }

            $recommendation = in_array($type, ['physical', 'bond', 'vlan'], true)
                ? sprintf("Use 'macvlan' or 'routed' mode for '%s' interfaces, or select a 'bridge' interface.", $type)
                : "Select a 'bridge' interface for 'bridged' mode.";

            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Parent interface '%s' has type '%s', which is incompatible with 'bridged' mode (requires 'bridge'). %s", $parentInterface, $type, $recommendation),
                'advisory' => false,
            ];
        }

        if ($networkMode === 'macvlan') {
            if (in_array($type, ['physical', 'bond', 'vlan'], true)) {
                return [
                    'name' => $checkName,
                    'ok' => true,
                    'hint' => sprintf("Parent interface '%s' has type '%s', compatible with 'macvlan' mode.", $parentInterface, $type),
                    'advisory' => false,
                ];
            }

            $recommendation = $type === 'bridge'
                ? "Use 'bridged' or 'routed' mode for 'bridge' interfaces, or select a 'physical', 'bond', or 'vlan' interface."
                : "Select a 'physical', 'bond', or 'vlan' interface for 'macvlan' mode.";

            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Parent interface '%s' has type '%s', which is incompatible with 'macvlan' mode (requires 'physical', 'bond', or 'vlan'). %s", $parentInterface, $type, $recommendation),
                'advisory' => false,
            ];
        }

        if (in_array($type, ['physical', 'bond', 'vlan', 'bridge'], true)) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Parent interface '%s' has type '%s', which is supported in 'routed' mode.", $parentInterface, $type),
                'advisory' => false,
            ];
        }

        return [
            'name' => $checkName,
            'ok' => true,
            'hint' => sprintf("Parent interface '%s' reports type '%s'. Routed mode typically uses 'physical', 'bond', 'vlan', or 'bridge' interfaces; verify host routing.", $parentInterface, $type),
            'advisory' => false,
        ];
    }

    /**
     * Delete an IP pool ensuring no active assignments exist.
     *
     * @throws PoolHasActiveAllocationsException
     */
    public function deletePool(IpPool $ipPool): void
    {
        DB::transaction(function () use ($ipPool): void {
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $ipPool->id)->lockForUpdate()->firstOrFail();

            $activeCount = $lockedPool->allocations()->where('status', IpAllocationStatus::Allocated->value)->count();

            if ($activeCount > 0) {
                throw new PoolHasActiveAllocationsException;
            }

            $this->logger()->record(new AuditEntry(
                action: AuditAction::IpPoolDeleted,
                outcome: AuditOutcome::Success,
                subject: $lockedPool,
                tenantUserId: null,
                visibility: 'admin',
                context: [
                    'name' => $lockedPool->name,
                    'cidr' => $lockedPool->cidr,
                    'host_id' => $lockedPool->host_id,
                ],
            ));

            $lockedPool->allocations()->delete();
            $lockedPool->delete();
        });
    }
}
