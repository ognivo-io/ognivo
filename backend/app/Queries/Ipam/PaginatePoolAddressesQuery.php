<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\DTO\Network\IpAllocationFilterDTO;
use App\Exceptions\FreeListingNotSupportedForIpv6Exception;
use App\Models\IpPool;

/**
 * Read-only query paginating addresses within an IPv4 or IPv6 pool.
 */
final readonly class PaginatePoolAddressesQuery
{
    public function __construct(
        private GetPoolUtilizationQuery $utilizationQuery,
        private PaginateIpv4PoolAddressesQuery $ipv4Query,
        private PaginateIpv6PoolAddressesQuery $ipv6Query,
    ) {}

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
    public function handle(IpPool $pool, IpAllocationFilterDTO $filter): array
    {
        $pool->loadMissing('host');
        $this->utilizationQuery->attachToPools([$pool]);

        $page = max(1, $filter->page);
        $perPage = max(1, min(100, $filter->perPage));
        $normalizedSearch = $filter->search !== null ? trim($filter->search) : '';

        if ($pool->ip_version === 6) {
            return $this->ipv6Query->paginate($pool, $filter->state, $normalizedSearch, $page, $perPage);
        }

        return $this->ipv4Query->paginate($pool, $filter->state, $normalizedSearch, $page, $perPage);
    }
}
