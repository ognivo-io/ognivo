<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\Enums\IpAllocationStatus;
use App\Exceptions\FreeListingNotSupportedForIpv6Exception;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Carbon\CarbonInterface;

/**
 * Read-only query paginating non-free IPv6 pool entries or looking up exact IPv6 addresses.
 */
final readonly class PaginateIpv6PoolAddressesQuery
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
     *
     * @throws FreeListingNotSupportedForIpv6Exception
     */
    public function paginate(
        IpPool $pool,
        string $state,
        string $normalizedSearch,
        int $page,
        int $perPage,
    ): array {
        if ($state === 'free') {
            throw new FreeListingNotSupportedForIpv6Exception;
        }

        $bounds = $this->parseIpv6Bounds($pool);
        if ($bounds === null) {
            return [
                'data' => [],
                'meta' => $this->buildMeta(0, $page, $perPage, 0),
            ];
        }

        [$cidr, $first, $last] = $bounds;
        $gatewayAddr = $this->parseGateway($pool->gateway);

        $exactTarget = $this->tryParseIpv6Search($normalizedSearch);
        if ($exactTarget !== null) {
            return $this->lookupExactAddress($pool, $cidr, $first, $last, $gatewayAddr, $exactTarget, $state, $page, $perPage);
        }

        $entries = $this->buildNonFreeEntries($pool, $first, $last, $gatewayAddr);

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
                fn (array $entry): bool => $this->matchesSearch($entry, $needle),
            ));
        }

        $offset = ($page - 1) * $perPage;
        $items = array_slice($entries, $offset, $perPage);

        return [
            'data' => $items,
            'meta' => $this->buildMeta(count($entries), $page, $perPage, count($items)),
        ];
    }

    /**
     * @return array{Cidr, IpAddress, IpAddress}|null
     */
    private function parseIpv6Bounds(IpPool $pool): ?array
    {
        try {
            $cidr = Cidr::fromString((string) $pool->cidr);
            $first = IpAddress::fromString((string) $pool->first_usable);
            $last = IpAddress::fromString((string) $pool->last_usable);
        } catch (InvalidCidrException|InvalidIpAddressException) {
            return null;
        }

        if ($cidr->family() !== 6 || $first->family() !== 6 || $last->family() !== 6 || $first->compare($last) > 0) {
            return null;
        }

        return [$cidr, $first, $last];
    }

    private function parseGateway(?string $gateway): ?IpAddress
    {
        if (! is_string($gateway) || trim($gateway) === '') {
            return null;
        }

        try {
            $parsed = IpAddress::fromString($gateway);

            return $parsed->family() === 6 ? $parsed : null;
        } catch (InvalidIpAddressException) {
            return null;
        }
    }

    private function tryParseIpv6Search(string $normalizedSearch): ?IpAddress
    {
        if ($normalizedSearch === '') {
            return null;
        }

        try {
            $parsed = IpAddress::fromString($normalizedSearch);

            return $parsed->family() === 6 ? $parsed : null;
        } catch (InvalidIpAddressException) {
            return null;
        }
    }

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
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null},
     * }
     */
    private function lookupExactAddress(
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
        $entry = $this->resolveExactEntry($pool, $cidr, $first, $last, $gatewayAddr, $target);
        $matches = ($state === 'all' || $entry['state'] === $state) ? [$entry] : [];
        $offset = ($page - 1) * $perPage;
        $items = array_slice($matches, $offset, $perPage);

        return [
            'data' => $items,
            'meta' => $this->buildMeta(count($matches), $page, $perPage, count($items)),
        ];
    }

    /**
     * @return array{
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
     * }
     */
    private function resolveExactEntry(
        IpPool $pool,
        Cidr $cidr,
        IpAddress $first,
        IpAddress $last,
        ?IpAddress $gatewayAddr,
        IpAddress $target,
    ): array {
        $canonicalIp = $target->toString();
        $isGateway = $gatewayAddr !== null && $target->equals($gatewayAddr);
        $inRange = $cidr->contains($target) && $target->compare($first) >= 0 && $target->compare($last) <= 0;

        if (! $inRange) {
            return $this->makeEntry($canonicalIp, 'out_of_range', $isGateway, 0, null);
        }

        $now = now();
        /** @var IpAllocation|null $allocation */
        $allocation = $pool->allocations()
            ->with(['virtualMachine:id,name,status', 'user:id,name,email'])
            ->where('address', $target->packed())
            ->first();

        if ($allocation !== null && $allocation->status === IpAllocationStatus::Allocated) {
            return $this->makeEntry($canonicalIp, 'allocated', $isGateway, 0, $this->formatAllocation($allocation));
        }

        if ($allocation !== null && $allocation->released_at !== null) {
            $coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds);
            if ($coolingUntil->greaterThan($now)) {
                $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));

                return $this->makeEntry($canonicalIp, 'cooling', $isGateway, $diff, $this->formatAllocation($allocation));
            }
        }

        $isExcluded = $this->isTargetExcluded($pool, $target);

        return $this->makeEntry($canonicalIp, $isExcluded ? 'excluded' : 'free', $isGateway, 0, null);
    }

    private function isTargetExcluded(IpPool $pool, IpAddress $target): bool
    {
        foreach ($pool->effectiveExcludedAddresses() as $excludedAddr) {
            if ($excludedAddr->equals($target)) {
                return true;
            }
        }

        return false;
    }

    /**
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
    private function buildNonFreeEntries(
        IpPool $pool,
        IpAddress $first,
        IpAddress $last,
        ?IpAddress $gatewayAddr,
    ): array {
        $now = now();
        $allocations = $pool->allocations()
            ->with(['virtualMachine:id,name,status', 'user:id,name,email'])
            ->get();

        $entriesByPacked = [];
        foreach ($allocations as $allocation) {
            $this->appendIpv6AllocationEntry($entriesByPacked, $pool, $allocation, $first, $last, $gatewayAddr, $now);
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
            $entriesByPacked[$packed] = $this->makeEntry($excludedAddr->toString(), 'excluded', $isGateway, 0, null);
        }

        ksort($entriesByPacked, SORT_STRING);

        return array_values($entriesByPacked);
    }

    /**
     * @param  array<string, array{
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
     * }>  $entriesByPacked
     */
    private function appendIpv6AllocationEntry(
        array &$entriesByPacked,
        IpPool $pool,
        IpAllocation $allocation,
        IpAddress $first,
        IpAddress $last,
        ?IpAddress $gatewayAddr,
        CarbonInterface $now,
    ): void {
        try {
            $addr = $allocation->address !== ''
                ? IpAddress::fromPacked($allocation->address)
                : IpAddress::fromString($allocation->ip_string);
        } catch (InvalidIpAddressException) {
            return;
        }

        if ($addr->family() !== 6 || $addr->compare($first) < 0 || $addr->compare($last) > 0) {
            return;
        }

        $packed = $addr->packed();
        $canonicalIp = $addr->toString();
        $isGateway = $gatewayAddr !== null && $addr->equals($gatewayAddr);

        if ($allocation->status === IpAllocationStatus::Allocated) {
            $entriesByPacked[$packed] = $this->makeEntry($canonicalIp, 'allocated', $isGateway, 0, $this->formatAllocation($allocation));

            return;
        }

        if ($allocation->released_at === null) {
            return;
        }

        $coolingUntil = $allocation->released_at->copy()->addSeconds($pool->cooldown_seconds);
        if ($coolingUntil->greaterThan($now)) {
            $diff = max(1, (int) ceil($now->diffInSeconds($coolingUntil, false)));
            $entriesByPacked[$packed] = $this->makeEntry($canonicalIp, 'cooling', $isGateway, $diff, $this->formatAllocation($allocation));
        }
    }

    /**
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
    private function matchesSearch(array $entry, string $needle): bool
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
