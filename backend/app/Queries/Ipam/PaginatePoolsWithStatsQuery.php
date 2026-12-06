<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\DTO\Network\IpPoolFilterDTO;
use App\Models\IpPool;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only query paginating IP pools with pre-computed utilization metrics.
 */
final readonly class PaginatePoolsWithStatsQuery
{
    public function __construct(
        private GetPoolUtilizationQuery $utilizationQuery,
    ) {}

    /**
     * @return LengthAwarePaginator<int, IpPool>
     */
    public function handle(IpPoolFilterDTO $filter): LengthAwarePaginator
    {
        $query = IpPool::with(['host'])
            ->when(
                $filter->hostId !== null,
                /** @param Builder<IpPool> $q */
                static fn (Builder $q): Builder => $q->where('host_id', $filter->hostId),
            );

        $paginator = $query->paginate($filter->perPage);
        $this->utilizationQuery->attachToPools($paginator->items());

        return $paginator;
    }
}
