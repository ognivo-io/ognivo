<?php

declare(strict_types=1);

namespace App\Queries\Host;

use App\DTO\Host\HostFilterDTO;
use App\Models\Host;
use App\Services\HostNodeService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read-only query paginating admin host nodes with precomputed usage and IP family availability.
 */
final readonly class PaginateAdminHostsQuery
{
    public function __construct(
        private HostNodeService $hostNodeService,
        private EnrichHostsForResourceQuery $enricher,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Host>
     */
    public function handle(HostFilterDTO $filter): LengthAwarePaginator
    {
        $paginator = $this->hostNodeService->paginateAll($filter->perPage, $filter->toFilterArray());

        /** @var list<Host> $hosts */
        $hosts = $paginator->items();
        $this->enricher->handle($hosts);

        return $paginator;
    }
}
