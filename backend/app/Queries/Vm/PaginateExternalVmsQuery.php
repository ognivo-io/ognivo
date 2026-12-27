<?php

declare(strict_types=1);

namespace App\Queries\Vm;

use App\DTO\Vm\ExternalVmFilterDTO;
use App\Models\VirtualMachine;
use App\States\Vm\Deleted;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only query paginating virtual machines and loading standard external API relations.
 */
final readonly class PaginateExternalVmsQuery
{
    /** @var list<string> */
    private const array DETAIL_RELATIONS = [
        'host',
        'primaryAllocation.pool',
        'ipv4Allocation.pool',
        'ipv6Allocation.pool',
        'user:id,name,email',
        'image',
        'locks',
    ];

    /**
     * @return LengthAwarePaginator<int, VirtualMachine>
     */
    public function handle(ExternalVmFilterDTO $filter): LengthAwarePaginator
    {
        return VirtualMachine::with(self::DETAIL_RELATIONS)
            ->where('status', '!=', Deleted::$name)
            ->when(
                $filter->userId !== null,
                static fn (Builder $query): Builder => $query->where('user_id', $filter->userId),
            )
            ->when(
                $filter->status !== null,
                static fn (Builder $query): Builder => $query->where('status', $filter->status),
            )
            ->orderByDesc('id')
            ->paginate($filter->perPage);
    }

    public function loadDetail(VirtualMachine $virtualMachine): VirtualMachine
    {
        $virtualMachine->loadMissing(self::DETAIL_RELATIONS);

        return $virtualMachine;
    }
}
