<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\Enums\IpAllocationStatus;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Services\Network\CidrHelper;
use Carbon\CarbonInterface;

/**
 * Read-only query paginating IPv4 pool addresses without materializing full subnet ranges.
 */
final readonly class PaginateIpv4PoolAddressesQuery
{
    /**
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
    public function paginate(
        IpPool $pool,
        string $state,
        string $normalizedSearch,
        int $page,
        int $perPage,
    ): array {
        $firstLong = CidrHelper::ipToUnsigned($pool->first_usable);
        $lastLong = CidrHelper::ipToUnsigned($pool->last_usable);

        if ($firstLong === null || $lastLong === null || $lastLong < $firstLong) {
            return [
                'data' => [],
                'meta' => $this->buildMeta(0, $page, $perPage, 0),
            ];
        }

        $nonFreeMap = $this->buildNonFreeMap($pool, $firstLong, $lastLong);
        $offset = ($page - 1) * $perPage;

        if ($normalizedSearch === '') {
            return $this->paginateWithoutSearch($nonFreeMap, $firstLong, $lastLong, $state, $offset, $page, $perPage);
        }

        if ($state === 'allocated' || $state === 'cooling' || $state === 'excluded') {
            $filtered = array_values(array_filter(
                $nonFreeMap,
                static fn (array $entry): bool => $entry['state'] === $state && str_starts_with($entry['ip'], $normalizedSearch),
            ));
            $items = array_slice($filtered, $offset, $perPage);

            return [
                'data' => $items,
                'meta' => $this->buildMeta(count($filtered), $page, $perPage, count($items)),
            ];
        }

        return $this->paginatePrefixSearch($nonFreeMap, $firstLong, $lastLong, $state, $normalizedSearch, $offset, $page, $perPage);
    }

    /**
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
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null},
     * }
     */
    private function paginateWithoutSearch(
        array $nonFreeMap,
        int $firstLong,
        int $lastLong,
        string $state,
        int $offset,
        int $page,
        int $perPage,
    ): array {
        if ($state === 'all') {
            $total = ($lastLong - $firstLong) + 1;
            $items = $this->sliceAll($firstLong, $lastLong, $nonFreeMap, $offset, $perPage);

            return [
                'data' => $items,
                'meta' => $this->buildMeta($total, $page, $perPage, count($items)),
            ];
        }

        if ($state === 'free') {
            $nonFreeLongs = array_keys($nonFreeMap);
            $total = max(0, (($lastLong - $firstLong) + 1) - count($nonFreeLongs));
            $items = $this->sliceFree($firstLong, $lastLong, $nonFreeLongs, $total, $offset, $perPage);

            return [
                'data' => $items,
                'meta' => $this->buildMeta($total, $page, $perPage, count($items)),
            ];
        }

        $filtered = array_values(array_filter(
            $nonFreeMap,
            static fn (array $entry): bool => $entry['state'] === $state,
        ));
        $items = array_slice($filtered, $offset, $perPage);

        return [
            'data' => $items,
            'meta' => $this->buildMeta(count($filtered), $page, $perPage, count($items)),
        ];
    }

    /**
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
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null},
     * }
     */
    private function paginatePrefixSearch(
        array $nonFreeMap,
        int $firstLong,
        int $lastLong,
        string $state,
        string $normalizedSearch,
        int $offset,
        int $page,
        int $perPage,
    ): array {
        [$scanFirst, $scanLast] = $this->narrowPrefixSearchRange($normalizedSearch, $firstLong, $lastLong);
        $total = 0;
        $items = [];

        if ($scanFirst <= $scanLast) {
            [$items, $total] = $this->collectPrefixMatches(
                $nonFreeMap,
                $scanFirst,
                $scanLast,
                $state,
                $normalizedSearch,
                $offset,
                $perPage,
            );
        }

        return [
            'data' => $items,
            'meta' => $this->buildMeta($total, $page, $perPage, count($items)),
        ];
    }

    /**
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
     * @return array{0: list<array{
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
     * }>, 1: int}
     */
    private function collectPrefixMatches(
        array $nonFreeMap,
        int $scanFirst,
        int $scanLast,
        string $state,
        string $normalizedSearch,
        int $offset,
        int $perPage,
    ): array {
        $total = 0;
        $items = [];

        for ($ipLong = $scanFirst; $ipLong <= $scanLast; $ipLong++) {
            if ($state === 'free' && isset($nonFreeMap[$ipLong])) {
                continue;
            }

            $ip = long2ip($ipLong);
            if (! str_starts_with($ip, $normalizedSearch)) {
                continue;
            }

            if ($total >= $offset && count($items) < $perPage) {
                $items[] = $nonFreeMap[$ipLong] ?? $this->makeEntry($ip, 'free', false, 0, null);
            }
            $total++;
        }

        return [$items, $total];
    }

    /**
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
    private function buildNonFreeMap(IpPool $pool, int $firstLong, int $lastLong): array
    {
        $now = now();
        $gatewayLong = ($pool->gateway !== null && $pool->gateway !== '')
            ? CidrHelper::ipToUnsigned($pool->gateway)
            : null;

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
            $this->appendAllocationEntry($nonFreeMap, $pool, $allocation, $ipString, $firstLong, $lastLong, $gatewayLong, $now);
        }

        foreach ($pool->effectiveExcludedLongs() as $excludedLong) {
            if ($excludedLong < $firstLong || $excludedLong > $lastLong || isset($nonFreeMap[$excludedLong])) {
                continue;
            }

            $isGateway = $gatewayLong !== null && $excludedLong === $gatewayLong;
            $nonFreeMap[$excludedLong] = $this->makeEntry(long2ip($excludedLong), 'excluded', $isGateway, 0, null);
        }

        ksort($nonFreeMap, SORT_NUMERIC);

        return $nonFreeMap;
    }

    /**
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
     */
    private function appendAllocationEntry(
        array &$nonFreeMap,
        IpPool $pool,
        IpAllocation $allocation,
        string $ipString,
        int $firstLong,
        int $lastLong,
        ?int $gatewayLong,
        CarbonInterface $now,
    ): void {
        $ipLong = CidrHelper::ipToUnsigned($ipString);
        if ($ipLong === null || $ipLong < $firstLong || $ipLong > $lastLong) {
            return;
        }

        $isGateway = $gatewayLong !== null && $ipLong === $gatewayLong;

        if ($allocation->status === IpAllocationStatus::Allocated) {
            $nonFreeMap[$ipLong] = $this->makeEntry($ipString, 'allocated', $isGateway, 0, $this->formatAllocation($allocation));

            return;
        }

        if ($allocation->released_at === null) {
            return;
        }

        $coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds);
        if ($coolingUntil->greaterThan($now)) {
            $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));
            $nonFreeMap[$ipLong] = $this->makeEntry($ipString, 'cooling', $isGateway, $diff, $this->formatAllocation($allocation));
        }
    }

    /**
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
    private function sliceAll(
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
            $items[] = $nonFreeMap[$ipLong] ?? $this->makeEntry(long2ip($ipLong), 'free', false, 0, null);
        }

        return $items;
    }

    /**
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
    private function sliceFree(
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

        $nonFreeCount = count($nonFreeLongs);
        [$cursor, $nonFreeIdx] = $this->advanceFreeCursor($firstLong, $lastLong, $nonFreeLongs, $nonFreeCount, $offset);

        $items = [];
        $needed = min($perPage, $totalFree - $offset);

        while ($cursor <= $lastLong && count($items) < $needed) {
            if ($nonFreeIdx < $nonFreeCount && $nonFreeLongs[$nonFreeIdx] < $cursor) {
                $nonFreeIdx++;

                continue;
            }
            if ($nonFreeIdx < $nonFreeCount && $nonFreeLongs[$nonFreeIdx] === $cursor) {
                $cursor++;
                $nonFreeIdx++;

                continue;
            }

            $runEnd = $nonFreeIdx < $nonFreeCount ? min($lastLong, $nonFreeLongs[$nonFreeIdx] - 1) : $lastLong;
            $take = min($needed - count($items), ($runEnd - $cursor) + 1);
            for ($i = 0; $i < $take; $i++) {
                $items[] = $this->makeEntry(long2ip($cursor + $i), 'free', false, 0, null);
            }
            $cursor += $take;
        }

        return $items;
    }

    /**
     * @param  list<int>  $nonFreeLongs
     * @return array{0: int, 1: int}
     */
    private function advanceFreeCursor(
        int $firstLong,
        int $lastLong,
        array $nonFreeLongs,
        int $nonFreeCount,
        int $skip,
    ): array {
        $cursor = $firstLong;
        $nonFreeIdx = 0;

        while ($cursor <= $lastLong && $skip > 0) {
            if ($nonFreeIdx >= $nonFreeCount) {
                return [$cursor + $skip, $nonFreeIdx];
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
                return [$cursor + $skip, $nonFreeIdx];
            }

            $skip -= $gapSize;
            $cursor = $blocked + 1;
            $nonFreeIdx++;
        }

        return [$cursor, $nonFreeIdx];
    }

    /**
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
        $base = $this->computeSegmentBase($completeSegments);
        if ($base === null) {
            return [1, 0];
        }

        $lastSegment = end($parts);
        if ($lastSegment !== '' && ! $this->isValidSearchSegment($lastSegment)) {
            return [1, 0];
        }

        $remainingBits = 32 - (count($completeSegments) * 8);
        $suffixMask = $remainingBits === 32 ? 0xFFFFFFFF : ((1 << $remainingBits) - 1);

        return [max($firstLong, $base), min($lastLong, $base | $suffixMask)];
    }

    /**
     * @param  list<string>  $completeSegments
     */
    private function computeSegmentBase(array $completeSegments): ?int
    {
        $base = 0;
        foreach ($completeSegments as $index => $segment) {
            if (! $this->isValidSearchSegment($segment)) {
                return null;
            }

            $base |= ((int) $segment << (24 - ($index * 8)));
        }

        return $base;
    }

    private function isValidSearchSegment(string $segment): bool
    {
        if ($segment === '' || ! ctype_digit($segment)) {
            return false;
        }

        if (strlen($segment) > 1 && $segment[0] === '0') {
            return false;
        }

        return (int) $segment <= 255;
    }

    /**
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
    private function formatAllocation(IpAllocation $allocation): array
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
    private function makeEntry(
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
     * @return array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null}
     */
    private function buildMeta(int $total, int $page, int $perPage, int $countOnPage): array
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
}
